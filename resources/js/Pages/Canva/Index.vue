<script setup>
import { computed, onMounted, ref, shallowRef } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import ResourceField from '@/Components/ResourceField.vue';
import UnsavedGuard from '@/Components/UnsavedGuard.vue';
import PdfAsset from '@/Components/PdfAsset.vue';
import InfoNote from '@/Components/InfoNote.vue';
import { providePickerUploads } from '@/Composables/useResourceUploads';
import { usePolling } from '@/Composables/usePolling';
import { studioRequest } from '@/Studio/api';

import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();
const { uploading } = providePickerUploads();

const props = defineProps({ brand: Object, canva: Object, focus: { type: String, default: null } });

const STATUS = { queued: 'En cola', processing: 'Canva está trabajando…', importing: 'Guardando en Recursos…', ready: 'Listo', failed: 'Con error' };
const JOB_KIND = { export: 'Exportar', upload: 'Enviar a Canva', autofill: 'Rellenar plantilla' };
const EXPORT_FORMATS = [
    { value: 'png', label: 'PNG (imagen)' },
    { value: 'jpg', label: 'JPG (imagen)' },
    { value: 'mp4', label: 'MP4 (vídeo)' },
    { value: 'pdf', label: 'PDF (documento: se guarda en Recursos, no se publica en redes)' },
];

const connected = computed(() => props.canva.connected);
const features = computed(() => Object.fromEntries((props.canva.features ?? []).map(f => [f.key, f])));
const designs = ref([]);
const continuation = ref(null);
const query = ref('');
const loading = ref(false);
const loaded = ref(false);
const error = ref('');
const notice = ref('');
const jobs = ref([...(props.canva.jobs ?? [])]);
const documents = ref([...(props.canva.documents?.media ?? [])]);
const documentsCursor = ref(props.canva.documents?.has_more ? props.canva.documents.next_cursor : null);
const designLinks = ref({});
const templates = ref([]);
const templatesContinuation = ref(null);
const templateQuery = ref('');
const templatesLoaded = ref(false);
const templatesLoading = ref(false);
const template = ref(null);
const fields = ref([]);
const fieldValues = ref({});
const autofillTitle = ref('');
const createFormat = ref(props.canva.formats?.[0]?.key ?? 'square');
const createTitle = ref('');
const created = ref(null);
const exportFormat = ref({});
const transparent = ref({});
const sending = shallowRef(null);
const busy = ref(false);

const formatOf = id => exportFormat.value[id] ?? 'png';
const hasPdf = computed(() => documents.value.length > 0 || jobs.value.some(j => j.media?.some(m => m.kind === 'pdf')));
const textFields = computed(() => fields.value.filter(f => f.supported));
const otherFields = computed(() => fields.value.filter(f => !f.supported));
const active = computed(() => jobs.value.some(j => ['queued', 'processing', 'importing'].includes(j.status)));
const fail = e => { error.value = e?.message || 'No se pudo completar la operación.'; };

async function loadDesigns(more = false) {
    if (loading.value) return;
    loading.value = true; error.value = '';
    try {
        const params = new URLSearchParams();
        if (query.value.trim()) params.set('query', query.value.trim());
        if (more && continuation.value) params.set('continuation', continuation.value);
        const data = await studioRequest('GET', `${route('canva.designs.index', props.brand.id)}${params.size ? `?${params}` : ''}`);
        designs.value = more ? [...designs.value, ...data.items] : data.items;
        continuation.value = data.continuation;
        loaded.value = true;
    } catch (e) { fail(e); } finally { loading.value = false; }
}

async function createDesign() {
    busy.value = true; error.value = ''; created.value = null;
    try {
        const data = await studioRequest('POST', route('canva.designs.store', props.brand.id), { format: createFormat.value, title: createTitle.value.trim() || undefined });
        created.value = data.design;
    } catch (e) { fail(e); } finally { busy.value = false; }
}

function track(job) {
    const i = jobs.value.findIndex(j => j.id === job.id);
    if (i >= 0) jobs.value[i] = job; else jobs.value.unshift(job);
    if (job.status === 'ready') { linkDesign(job); if (job.media?.some(m => m.kind === 'pdf')) loadDocuments(); }
}

/** Enlace fresco «Abrir en Canva» del diseño que ha creado Autofill (los de Canva son temporales). */
async function linkDesign(job) {
    if (job.kind !== 'autofill' || !job.design_id || designLinks.value[job.id]) return;
    try { designLinks.value[job.id] = (await studioRequest('GET', route('canva.designs.show', [props.brand.id, job.design_id]))).design.open_url; } catch { /* sin enlace: el diseño sigue en Canva */ }
}

async function loadDocuments() {
    try {
        const page = (await studioRequest('GET', route('canva.status', props.brand.id))).documents;
        documents.value = page?.media ?? [];
        documentsCursor.value = page?.has_more ? page.next_cursor : null;
    } catch { /* se recarga con la página */ }
}

// Siguiente página de los PDF guardados: el mismo contrato de cursor que el resto de listados (`has_more`, `next_cursor`).
async function moreDocuments() {
    if (!documentsCursor.value) return;
    try {
        const page = await studioRequest('GET', route('media.index', { kind: 'pdf', cursor: documentsCursor.value }));
        documents.value = [...documents.value, ...(page.media ?? [])];
        documentsCursor.value = page.has_more ? page.next_cursor : null;
    } catch (e) { fail(e); }
}

async function removeDocument(doc) {
    if (!(await ask({ message: `¿Eliminar «${doc.name}» de Recursos?`, confirmLabel: 'Eliminar documento' }))) return;
    error.value = '';
    try { await studioRequest('DELETE', route('media.destroy', doc.id)); documents.value = documents.value.filter(d => d.id !== doc.id); } catch (e) { fail(e); }
}

async function loadTemplates(more = false) {
    if (templatesLoading.value) return;
    templatesLoading.value = true; error.value = '';
    try {
        const params = new URLSearchParams();
        if (templateQuery.value.trim()) params.set('query', templateQuery.value.trim());
        if (more && templatesContinuation.value) params.set('continuation', templatesContinuation.value);
        const data = await studioRequest('GET', `${route('canva.templates.index', props.brand.id)}${params.size ? `?${params}` : ''}`);
        templates.value = more ? [...templates.value, ...data.items] : data.items;
        templatesContinuation.value = data.continuation;
        templatesLoaded.value = true;
    } catch (e) { fail(e); } finally { templatesLoading.value = false; }
}

async function pickTemplate(t) {
    template.value = t; fields.value = []; fieldValues.value = {}; error.value = '';
    try {
        const data = await studioRequest('GET', route('canva.templates.dataset', [props.brand.id, t.id]));
        // Si entretanto se ha elegido otra plantilla, esta respuesta ya no corresponde.
        if (template.value === t) fields.value = data.fields;
    } catch (e) { if (template.value === t) fail(e); }
}

async function startAutofill() {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const data = await studioRequest('POST', route('canva.autofills.store', props.brand.id), { brand_template_id: template.value.id, fields: fieldValues.value, title: autofillTitle.value.trim() || undefined });
        track(data.job);
        restartPolling();
        notice.value = `Rellenando «${template.value.title}» en Canva.`;
    } catch (e) { fail(e); } finally { busy.value = false; }
}

async function startExport(design) {
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const format = formatOf(design.id);
        const data = await studioRequest('POST', route('canva.exports.store', props.brand.id), {
            design_id: design.id, format, title: design.title, transparent: format === 'png' && !!transparent.value[design.id] || undefined,
        });
        track(data.job);
        restartPolling();
        notice.value = `Exportación de «${design.title}» en marcha.`;
    } catch (e) { fail(e); } finally { busy.value = false; }
}

async function sendToCanva() {
    if (!sending.value) return;
    busy.value = true; error.value = ''; notice.value = '';
    try {
        const data = await studioRequest('POST', route('canva.uploads.store', props.brand.id), { media_id: sending.value.id });
        track(data.job);
        restartPolling();
        notice.value = 'Recurso enviándose a Canva.';
    } catch (e) { fail(e); } finally { busy.value = false; }
}

async function refreshJobs(signal) {
    for (const job of jobs.value.filter(j => ['queued', 'processing', 'importing'].includes(j.status))) {
        if (signal.aborted) return;
        try {
            const data = await studioRequest('GET', route('canva.jobs.show', [props.brand.id, job.id]), undefined, { signal });
            if (!signal.aborted) track(data.job);
        } catch {
            // Volver a consultar el trabajo en el próximo ciclo.
        }
    }
}

const { exhausted: pollingExhausted, restart: restartPolling } = usePolling(
    () => connected.value && active.value,
    refreshJobs,
    { initialDelay: 3000, maxDelay: 15000, maxAttempts: 30 },
);

const connect = () => router.post(route('canva.connect', props.brand.id));
const disconnect = async () => {
    const target = route('canva.disconnect', props.brand.id);
    if (await ask({ message: '¿Desconectar Canva de esta marca? Se borrarán las credenciales guardadas.', confirmLabel: 'Desconectar Canva' })) router.delete(target);
};

onMounted(() => {
    if (connected.value) {
        loadDesigns();
        if (features.value.brand_templates?.available) loadTemplates();
        jobs.value.forEach(linkDesign);
    }
});
</script>

<template>
    <Head :title="`Canva · ${brand.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-bold text-foreground-strong">Canva · {{ brand.name }}</h1>
                <Link :href="route('brands.connections.index', brand.id)" class="link text-sm"
                    >Conexiones de la marca</Link
                >
            </div>
        </template>

        <div class="max-w-4xl space-y-5">
            <section v-if="!canva.configured" class="card space-y-2 p-6" data-testid="canva-unconfigured">
                <h2 class="font-semibold text-foreground-strong">Canva: no configurada</h2>
                <p class="text-sm text-foreground-secondary"
                    >Esta instalación no tiene las credenciales de la app de Canva, así que la integración no está
                    disponible. Quien administre el servidor puede activarla registrando la app en Canva Developers y
                    definiendo <code>CANVA_CLIENT_ID</code> y <code>CANVA_CLIENT_SECRET</code>.</p
                >
            </section>

            <section v-else-if="!connected" class="card space-y-3 p-6" data-testid="canva-disconnected">
                <h2
                    class="font-semibold text-foreground-strong"
                    >{{ canva.status === 'expired' ? 'La conexión con Canva ha caducado' : 'Conecta tu cuenta de Canva' }}</h2
                >
                <p class="text-sm text-foreground-secondary"
                    >Autoriza a esta marca a ver tus diseños de Canva, exportarlos a Recursos y enviarle recursos. Nunca
                    compra nada ni publica por ti: todo lo que importas queda en Recursos para que decidas qué hacer.</p
                >
                <PrimaryButton
                    type="button"
                    @click="connect"
                    >{{ canva.status === 'expired' ? 'Reconectar con Canva' : 'Conectar con Canva' }}</PrimaryButton
                >
            </section>

            <template v-else>
                <section
                    class="card flex flex-wrap items-center justify-between gap-3 p-6"
                    data-testid="canva-connected"
                >
                    <div>
                        <h2 class="font-semibold text-foreground-strong">Canva conectado</h2>
                        <p class="text-sm text-foreground-secondary"
                            >Cuenta: {{ canva.name ?? 'sin nombre visible' }}</p
                        >
                    </div>
                    <SecondaryButton type="button" @click="disconnect">Desconectar</SecondaryButton>
                </section>

                <p
                    v-if="focus"
                    class="rounded-lg border border-accent-border bg-accent-soft p-3 text-sm text-accent-strong"
                    role="status"
                    data-testid="canva-returned"
                    >Has vuelto de Canva. Tu diseño aparece resaltado más abajo: ya puedes exportarlo a Recursos.</p
                >
                <p
                    v-if="error"
                    class="rounded-lg border border-danger-border bg-danger-soft p-3 text-sm text-danger-ink"
                    role="alert"
                    data-testid="canva-error"
                    >{{ error }}</p
                >
                <p
                    v-if="notice"
                    class="rounded-lg border border-success-border bg-success-soft p-3 text-sm text-success-ink"
                    role="status"
                    data-testid="canva-notice"
                    >{{ notice }}</p
                >

                <section class="card space-y-2 p-6" aria-labelledby="canva-plan">
                    <h2 id="canva-plan" class="font-semibold text-foreground-strong">Qué permite tu plan de Canva</h2>
                    <p v-if="!canva.capabilities_known" class="text-xs text-warning-ink"
                        >No se han podido consultar las capacidades de tu plan; las funciones que las necesitan aparecen
                        desactivadas.</p
                    >
                    <ul class="divide-y divide-border-subtle text-sm">
                        <li
                            v-for="f in canva.features"
                            :key="f.key"
                            class="flex flex-wrap items-baseline justify-between gap-2 py-2"
                            :data-testid="`canva-feature-${f.key}`"
                            :data-available="f.available"
                        >
                            <span
                                :class="f.available ? 'text-foreground-strong' : 'text-foreground-subtle'"
                                >{{ f.label }}</span
                            >
                            <span v-if="f.available" class="text-xs font-medium text-success-ink">Disponible</span>
                            <span v-else class="max-w-md text-xs text-foreground-muted"
                                >No disponible: {{ f.reason }}</span
                            >
                        </li>
                    </ul>
                </section>

                <section class="card space-y-3 p-6" aria-labelledby="canva-create">
                    <h2 id="canva-create" class="font-semibold text-foreground-strong">Crear en Canva</h2>
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="createDesign">
                        <label class="text-sm font-medium text-foreground-strong"
                            >Formato
                            <select
                                v-model="createFormat"
                                data-testid="canva-create-format"
                                class="field mt-1 block"
                                :disabled="!features.create?.available"
                            >
                                <option v-for="f in canva.formats" :key="f.key" :value="f.key"
                                    >{{ f.label }} · {{ f.width }}×{{ f.height }}</option
                                >
                            </select>
                        </label>
                        <label class="min-w-0 flex-1 basis-48 text-sm font-medium text-foreground-strong"
                            >Título (opcional)
                            <input
                                v-model="createTitle"
                                class="field mt-1 w-full"
                                maxlength="255"
                                :disabled="!features.create?.available"
                            />
                        </label>
                        <PrimaryButton type="submit" :disabled="busy || !features.create?.available"
                            >Crear en Canva</PrimaryButton
                        >
                    </form>
                    <p
                        v-if="!features.create?.available"
                        class="text-xs text-foreground-muted"
                        >{{ features.create?.reason }}</p
                    >
                    <p v-if="created" class="text-sm text-foreground" data-testid="canva-created">
                        Diseño creado: «{{ created.title }}».
                        <a
                            v-if="created.open_url"
                            :href="created.open_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="link font-medium"
                            >Abrir en Canva (pestaña nueva)</a
                        >
                    </p>
                </section>

                <section class="card space-y-3 p-6" aria-labelledby="canva-designs">
                    <h2 id="canva-designs" class="font-semibold text-foreground-strong">Tus diseños de Canva</h2>
                    <form class="flex flex-wrap items-end gap-2" role="search" @submit.prevent="loadDesigns()">
                        <label class="min-w-0 flex-1 basis-56 text-sm font-medium text-foreground-strong"
                            >Buscar
                            <input
                                v-model="query"
                                type="search"
                                class="field mt-1 w-full"
                                maxlength="255"
                                placeholder="Nombre del diseño"
                            />
                        </label>
                        <SecondaryButton type="submit" :disabled="loading">Buscar</SecondaryButton>
                    </form>
                    <p v-if="loading" class="text-sm text-foreground-muted" role="status">Cargando diseños…</p>
                    <p
                        v-else-if="loaded && !designs.length"
                        class="text-sm text-foreground-muted"
                        data-testid="canva-no-designs"
                        >No hay diseños que coincidan.</p
                    >
                    <ul class="space-y-3">
                        <li
                            v-for="d in designs"
                            :key="d.id"
                            class="rounded-lg border p-3 text-sm"
                            :class="d.id === focus ? 'border-accent-fill bg-accent-soft' : 'border-border'"
                            :aria-current="d.id === focus ? 'true' : undefined"
                            :data-testid="`canva-design-${d.id}`"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="break-words font-medium text-foreground-strong">{{ d.title }}</p>
                                    <a
                                        v-if="d.open_url"
                                        :href="d.open_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="link text-xs"
                                        >Abrir en Canva (pestaña nueva)</a
                                    >
                                </div>
                                <form class="flex flex-wrap items-end gap-2" @submit.prevent="startExport(d)">
                                    <label class="text-xs font-medium text-foreground-secondary"
                                        >Formato de {{ d.title }}
                                        <select
                                            class="field mt-1 block"
                                            :value="formatOf(d.id)"
                                            :disabled="!features.export?.available"
                                            @change="exportFormat[d.id] = $event.target.value"
                                        >
                                            <option
                                                v-for="f in EXPORT_FORMATS"
                                                :key="f.value"
                                                :value="f.value"
                                                >{{ f.label }}</option
                                            >
                                        </select>
                                    </label>
                                    <label
                                        v-if="formatOf(d.id) === 'png'"
                                        class="flex items-center gap-1 text-xs text-foreground-secondary"
                                    >
                                        <input
                                            v-model="transparent[d.id]"
                                            type="checkbox"
                                            :disabled="!features.transparent_png?.available"
                                            :aria-label="`Fondo transparente de ${d.title}`"
                                        />
                                        Fondo transparente
                                        <span v-if="!features.transparent_png?.available" class="text-foreground-subtle"
                                            >(no disponible en tu plan)</span
                                        >
                                    </label>
                                    <SecondaryButton type="submit" :disabled="busy || !features.export?.available"
                                        >Exportar a Recursos</SecondaryButton
                                    >
                                </form>
                            </div>
                        </li>
                    </ul>
                    <SecondaryButton v-if="continuation" type="button" :disabled="loading" @click="loadDesigns(true)"
                        >Cargar más</SecondaryButton
                    >
                </section>

                <section
                    v-if="features.brand_templates?.available"
                    class="card space-y-3 p-6"
                    aria-labelledby="canva-templates"
                    data-testid="canva-templates"
                >
                    <h2 id="canva-templates" class="font-semibold text-foreground-strong"
                        >Plantillas de marca (Autofill)</h2
                    >
                    <p class="text-xs text-foreground-muted"
                        >Elige una plantilla de tu marca en Canva y rellena sus campos de texto: Canva crea un diseño
                        nuevo que puedes abrir y exportar.</p
                    >
                    <form class="flex flex-wrap items-end gap-2" role="search" @submit.prevent="loadTemplates()">
                        <label class="min-w-0 flex-1 basis-56 text-sm font-medium text-foreground-strong"
                            >Buscar plantilla
                            <input
                                v-model="templateQuery"
                                type="search"
                                class="field mt-1 w-full"
                                maxlength="255"
                                placeholder="Nombre de la plantilla"
                            />
                        </label>
                        <SecondaryButton type="submit" :disabled="templatesLoading">Buscar plantillas</SecondaryButton>
                    </form>
                    <p
                        v-if="templatesLoaded && !templates.length"
                        class="text-sm text-foreground-muted"
                        data-testid="canva-no-templates"
                        >No hay plantillas de marca que coincidan.</p
                    >
                    <ul class="space-y-2">
                        <li
                            v-for="t in templates"
                            :key="t.id"
                            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 text-sm"
                            :class="template?.id === t.id ? 'border-accent-fill bg-accent-soft' : 'border-border'"
                            :data-testid="`canva-template-${t.id}`"
                        >
                            <span class="min-w-0 break-words font-medium text-foreground-strong">{{ t.title }}</span>
                            <SecondaryButton
                                type="button"
                                :disabled="!features.autofill?.available"
                                :aria-label="`Rellenar ${t.title}`"
                                @click="pickTemplate(t)"
                                >Rellenar</SecondaryButton
                            >
                        </li>
                    </ul>
                    <SecondaryButton
                        v-if="templatesContinuation"
                        type="button"
                        :disabled="templatesLoading"
                        @click="loadTemplates(true)"
                        >Cargar más plantillas</SecondaryButton
                    >
                    <p
                        v-if="!features.autofill?.available"
                        class="text-xs text-foreground-muted"
                        data-testid="canva-autofill-unavailable"
                        >Autofill no disponible: {{ features.autofill?.reason }}</p
                    >
                    <form
                        v-if="template && features.autofill?.available"
                        class="space-y-3 border-t border-border-subtle pt-3"
                        data-testid="canva-autofill-form"
                        @submit.prevent="startAutofill"
                    >
                        <h3 class="text-sm font-semibold text-foreground-strong">Campos de «{{ template.title }}»</h3>
                        <p v-if="!textFields.length" class="text-xs text-foreground-muted"
                            >Esta plantilla no tiene campos de texto que rellenar desde aquí.</p
                        >
                        <label
                            v-for="f in textFields"
                            :key="f.name"
                            class="block text-sm font-medium text-foreground-strong"
                            >{{ f.name }}
                            <input v-model="fieldValues[f.name]" class="field mt-1 w-full" maxlength="2000" />
                        </label>
                        <p
                            v-if="otherFields.length"
                            class="text-xs text-foreground-muted"
                            data-testid="canva-autofill-skipped"
                            >Se conserva el valor de la plantilla en los campos que no son de texto:
                            {{ otherFields.map(f => `${f.name} (${f.type})`).join(', ') }}.</p
                        >
                        <label class="block text-sm font-medium text-foreground-strong"
                            >Título del diseño (opcional)
                            <input v-model="autofillTitle" class="field mt-1 w-full" maxlength="255" />
                        </label>
                        <PrimaryButton type="submit" :disabled="busy || !textFields.length"
                            >Crear diseño en Canva</PrimaryButton
                        >
                    </form>
                </section>

                <section class="card space-y-3 p-6" aria-labelledby="canva-send">
                    <h2 id="canva-send" class="font-semibold text-foreground-strong">Enviar a Canva</h2>
                    <p
                        v-if="!features.send?.available"
                        class="text-xs text-foreground-muted"
                        >{{ features.send?.reason }}</p
                    >
                    <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="sendToCanva">
                        <div class="min-w-0 flex-1 basis-56 text-sm">
                            <span class="block font-medium text-foreground-strong" aria-hidden="true"
                                >Archivo de Recursos</span
                            >
                            <ResourceField
                                class="mt-1"
                                label="Archivo de Recursos"
                                :brand-id="brand.id"
                                :asset="sending"
                                @select="sending = $event"
                            />
                        </div>
                        <SecondaryButton type="submit" :disabled="busy || !sending">Enviar a Canva</SecondaryButton>
                    </form>
                </section>

                <section class="card space-y-3 p-6" aria-labelledby="canva-jobs">
                    <h2 id="canva-jobs" class="font-semibold text-foreground-strong">Trabajos recientes</h2>
                    <div :class="pollingExhausted ? 'flex flex-wrap items-center gap-2' : 'sr-only'">
                        <p
                            role="status"
                            class="text-sm text-foreground-muted"
                            >{{ pollingExhausted ? 'Todavía hay trabajos pendientes.' : '' }}</p
                        >
                        <SecondaryButton v-if="pollingExhausted" type="button" @click="restartPolling"
                            >Volver a consultar</SecondaryButton
                        >
                    </div>
                    <p v-if="!jobs.length" class="text-sm text-foreground-muted"
                        >Todavía no has exportado ni enviado nada.</p
                    >
                    <ul class="space-y-2">
                        <li
                            v-for="j in jobs"
                            :key="j.id"
                            class="rounded-lg border border-border p-3 text-sm"
                            :data-testid="`canva-job-${j.id}`"
                            :data-status="j.status"
                        >
                            <p class="font-medium text-foreground-strong"
                                >{{ JOB_KIND[j.kind] ?? j.kind }}: {{ j.title || j.design_id }}
                                <span v-if="j.format" class="uppercase text-foreground-subtle">{{ j.format }}</span></p
                            >
                            <p
                                role="status"
                                :class="j.status === 'failed' ? 'text-danger' : 'text-foreground-secondary'"
                                >{{ STATUS[j.status] ?? j.status
                                }}<template v-if="j.status === 'failed' && j.error">: {{ j.error }}</template></p
                            >
                            <ul v-if="j.media?.length" class="mt-1 space-y-1">
                                <template v-for="m in j.media" :key="m.id">
                                    <li v-if="m.kind === 'pdf'" data-testid="canva-imported"
                                        ><PdfAsset :asset="m"
                                    /></li>
                                    <li v-else data-testid="canva-imported">
                                        {{ m.name }}
                                        <span class="text-foreground-subtle">({{ m.width }}×{{ m.height }})</span>
                                        <a
                                            v-if="m.origin?.url"
                                            :href="m.origin.url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="link ml-2 text-xs"
                                            data-testid="canva-origin"
                                            >Origen: Canva</a
                                        >
                                    </li>
                                </template>
                            </ul>
                            <p v-if="j.kind === 'autofill' && j.status === 'ready' && designLinks[j.id]" class="mt-1">
                                <a
                                    :href="designLinks[j.id]"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="link text-xs"
                                    data-testid="canva-autofill-open"
                                    >Abrir el diseño en Canva (pestaña nueva)</a
                                >
                            </p>
                            <p
                                v-if="j.canva_asset_id && j.status === 'ready'"
                                class="mt-1 text-xs text-foreground-muted"
                                >Ya está en tu biblioteca de Canva.</p
                            >
                        </li>
                    </ul>
                </section>

                <section
                    v-if="hasPdf"
                    class="card space-y-3 p-6"
                    aria-labelledby="canva-documents"
                    data-testid="canva-documents"
                >
                    <h2 id="canva-documents" class="font-semibold text-foreground-strong">Documentos PDF</h2>
                    <InfoNote title="Los PDF no se publican en redes"
                        >Los PDF se guardan para verlos y descargarlos; no se pueden adjuntar a una publicación. Para
                        publicar, exporta el diseño como PNG, JPG o MP4.</InfoNote
                    >
                    <ul class="space-y-3">
                        <li
                            v-for="d in documents"
                            :key="d.id"
                            class="rounded-lg border border-border p-3 text-sm"
                            :data-testid="`canva-document-${d.id}`"
                            ><PdfAsset :asset="d" removable @remove="removeDocument"
                        /></li>
                    </ul>
                    <button
                        v-if="documentsCursor"
                        type="button"
                        class="btn-secondary px-3"
                        data-testid="canva-documents-more"
                        @click="moreDocuments"
                        >Ver más PDF</button
                    >
                </section>
            </template>
        </div>
        <UnsavedGuard
            :transferring="uploading"
            transfer-warning="Hay archivos subiendo a Recursos. Si sales ahora, se cancelarán."
        />
    </AuthenticatedLayout>
</template>
