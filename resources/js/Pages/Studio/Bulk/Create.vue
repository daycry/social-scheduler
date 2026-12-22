<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, shallowRef, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import Icon from '@/Components/Icon.vue';
import UnsavedGuard from '@/Components/UnsavedGuard.vue';
import BulkDataStep from '@/Components/Studio/Bulk/BulkDataStep.vue';
import BulkMappingStep from '@/Components/Studio/Bulk/BulkMappingStep.vue';
import BulkPublicationStep from '@/Components/Studio/Bulk/BulkPublicationStep.vue';
import BulkReviewStep from '@/Components/Studio/Bulk/BulkReviewStep.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { providePickerUploads } from '@/Composables/useResourceUploads';
import { requestJson } from '@/lib/http';
import { createChartResources } from '@/Studio/chart-resources';
import {
    buildTable, createSummary, emptyPublication, keepEdits, mappingPayload, mergeMapping, parseCells, publicationErrors, publicationPayload,
    removeRow, requestFor, restoreDraft, setCells, stepOf, tableText, unsavedRows, validationIssues, withoutEdit,
} from '@/Studio/bulk';
import { bulkCreateProps } from './props';

const props = defineProps(bulkCreateProps);
const STEPS = ['Datos', 'Qué cambia', 'Publicaciones', 'Revisión'];
const storageKey = `studio-bulk:${props.design.id}`;
const { uploading } = providePickerUploads();
const ask = useConfirm();
const chartResources = createChartResources({ brandId: props.brand.id });

const restored = restoreDraft(sessionStorage.getItem(storageKey), props.slots, props.accounts);
const blank = () => ({ step: 0, text: '', mapping: null, publication: emptyPublication(), name: `${props.design.name} (lote)`.slice(0, 255), images: {}, edits: {}, watermark: null, request: null });
const draft = reactive({ ...blank(), ...restored });
const recovered = ref(restored !== null);
const preview = shallowRef(null);
const issues = ref([]);
const publicationMissing = ref({});
const error = ref('');
const busy = ref('');
const created = ref(false);
const heading = ref(null);
let checking = null;

const parsed = computed(() => {
    try {
        return { table: buildTable(parseCells(draft.text), props.limits), error: '' };
    } catch (failure) {
        return { table: null, error: failure.message };
    }
});
const table = computed(() => parsed.value.table);
const imageColumns = computed(() => props.slots.filter(({ kind }) => kind === 'image').map(({ key }) => draft.mapping?.slots[key]).filter(Boolean));
const dataError = ref('');
const dirty = computed(() => draft.text.trim() !== '' && !created.value);
const stepIssues = computed(() => issues.value.filter(({ field }) => stepOf(field) === draft.step));
const summary = computed(() => (preview.value ? createSummary(preview.value.summary, draft.publication.enabled) : null));
const canCreate = computed(() => !busy.value && !uploading.value && preview.value?.summary.ready > 0 && issues.value.length === 0);

// Una recarga recupera lo escrito y la clave de la petición, así que repetir «Crear» tras un corte no duplica el lote.
watch(
    draft,
    () => {
        try {
            if (dirty.value) sessionStorage.setItem(storageKey, JSON.stringify(draft));
            else sessionStorage.removeItem(storageKey);
        } catch (failure) {
            // Sin espacio en la pestaña se sigue trabajando igual; solo se pierde la recuperación tras recargar.
            console.warn('No se pudo guardar el lote en la pestaña.', failure);
        }
    },
    { deep: true },
);
watch(() => draft.text, () => (dataError.value = ''));
watch(() => draft.publication, () => (publicationMissing.value = {}), { deep: true });

const show = async (step) => {
    draft.step = step;
    await nextTick();
    heading.value?.focus();
    heading.value?.scrollIntoView({ block: 'nearest' });
};
const back = (step) => {
    checking?.abort();
    error.value = '';
    issues.value = [];
    void show(step);
};
const retype = (text) => {
    draft.text = text;
    draft.edits = {}; // las filas pueden ser ya otras
};
const body = (step, { columns, rows } = table.value, watermark = draft.watermark) => ({
    source: { columns, rows },
    name: draft.name,
    ...(watermark === null ? {} : { watermark }),
    ...(step >= 1 ? { mapping: mappingPayload(draft.mapping) } : {}),
    ...(step >= 2 && draft.publication.enabled ? { publication: publicationPayload(draft.publication) } : {}),
});

/** Sin respuesta del servidor, el navegador solo da un mensaje técnico en inglés. */
const reason = (failure) => (failure.status ? failure.message : 'No hay conexión con el servidor. Vuelve a intentarlo.');
/** Pide la revisión de unos datos sin tocar lo que hay en pantalla. Devuelve null si se canceló. */
const inspect = async (payload) => {
    checking?.abort();
    const request = new AbortController();
    checking = request;
    busy.value = 'check';
    try {
        const result = await requestJson('POST', route('studio.bulk.preview', props.design.id), { json: payload, signal: request.signal });
        return request.signal.aborted ? null : { result };
    } catch (failure) {
        return request.signal.aborted ? null : { failure };
    } finally {
        if (checking === request) busy.value = '';
    }
};
/** Comprueba en el servidor lo elegido hasta este paso, sin crear nada. Devuelve null si hay algo que corregir antes de seguir. */
const check = async (step) => {
    error.value = '';
    issues.value = [];
    const answer = await inspect(body(step));
    if (!answer) return null;
    if (answer.failure) {
        issues.value = validationIssues(answer.failure.data);
        if (!issues.value.length) error.value = reason(answer.failure);
        return null;
    }
    issues.value = answer.result.issues.filter(({ field }) => stepOf(field) <= step || step === 2);
    return answer.result;
};
const present = (result) => {
    preview.value = result;
    draft.edits = keepEdits(draft.edits, result.rows);
};
/** Lleva al primer paso con algo pendiente. Devuelve true si no hay nada que corregir antes de `step`. */
const settled = (step) => {
    const first = Math.min(...issues.value.map(({ field }) => stepOf(field)));
    if (first >= step) return true;
    if (first !== draft.step) void show(first);
    return false;
};

const next = async () => {
    if (busy.value) return;
    if (draft.step === 0) {
        dataError.value = parsed.value.error;
        if (!table.value) return;
        const result = await check(0);
        if (!result) return;
        draft.mapping = mergeMapping(props.slots, result.mapping, draft.mapping, result.columns);
        issues.value = [];
        await show(1);
    } else if (draft.step === 1) {
        const result = await check(1);
        if (result && settled(2)) await show(2);
    } else {
        publicationMissing.value = publicationErrors(draft.publication);
        if (Object.keys(publicationMissing.value).length) return;
        const result = await check(2);
        if (!result) {
            settled(3);
            return;
        }
        present(result);
        if (settled(3)) await show(3);
    }
};
const review = async () => {
    const result = await check(2);
    if (result) present(result);
    settled(3);
};
/** Aplica un cambio de la revisión solo si el servidor lo comprueba: si no, la pantalla sigue como estaba y el motivo queda a la vista. */
const change = async (position, changed, watermark = draft.watermark) => {
    error.value = '';
    const answer = await inspect(body(2, changed, watermark));
    if (!answer) return;
    if (answer.failure) {
        error.value = `No se ha aplicado el cambio. ${validationIssues(answer.failure.data)[0]?.message ?? reason(answer.failure)}`;
        return;
    }
    if (position !== null) {
        draft.edits = withoutEdit(draft.edits, position, changed.rows.length < table.value.rows.length);
        draft.text = tableText(changed);
    }
    draft.watermark = watermark;
    issues.value = answer.result.issues;
    present(answer.result);
    settled(3);
};
const fix = async (position) => {
    const changed = setCells(table.value, position, draft.edits[position]);
    if (changed.rows.length === 0) error.value = 'La fila no se puede quedar vacía: es la única del lote.';
    else await change(position, changed);
};
const edit = (position, column, text) => {
    draft.edits = { ...draft.edits, [position]: { ...draft.edits[position], [column]: text } };
};

const create = async () => {
    if (!canCreate.value) return;
    const unsaved = unsavedRows(draft.edits, table.value);
    if (unsaved.length) {
        const accepted = await ask({
            title: 'Hay correcciones sin guardar',
            message: `Lo que has escrito en ${unsaved.length === 1 ? 'la fila' : 'las filas'} ${unsaved.join(', ')} no se usará. Guárdalo antes de crear el lote o créalo sin esos cambios.`,
            confirmLabel: 'Crear sin esos cambios',
            cancelLabel: 'Volver a la revisión',
        });
        if (!accepted || !canCreate.value) return;
    }
    // Lo que se ha revisado, aunque el kit de la marca cambie entretanto.
    const payload = { ...body(2, table.value, preview.value.watermark.applied), revision: preview.value.design.revision };
    draft.request = requestFor(draft.request, payload, () => crypto.randomUUID());
    busy.value = 'create';
    error.value = '';
    try {
        const { run } = await requestJson('POST', route('studio.bulk.store', props.design.id), { json: { request_key: draft.request.key, ...payload } });
        created.value = true;
        sessionStorage.removeItem(storageKey);
        await nextTick(); // el aviso de salida ya no tiene nada que proteger
        router.visit(route('studio.bulk.show', run.id), { onFinish: () => (busy.value = '') });
    } catch (failure) {
        busy.value = '';
        if (failure.status === 409) {
            await review();
            if (!error.value) error.value = 'El diseño ha cambiado desde la última revisión. Mira cómo queda ahora y vuelve a pulsar «Crear».';
            return;
        }
        issues.value = validationIssues(failure.data);
        if (issues.value.length) settled(3);
        else error.value = failure.status ? failure.message : 'No sabemos si el lote llegó a crearse. Vuelve a pulsar «Crear»: si ya existe, lo abriremos sin repetirlo.';
    }
};
const restart = async () => {
    checking?.abort();
    Object.assign(draft, blank());
    recovered.value = false;
    issues.value = [];
    error.value = '';
    await show(0);
};

onMounted(() => {
    if (draft.step > 0 && (!table.value || !draft.mapping)) draft.step = 0;
    else if (draft.step === 3) void review();
});
// Salir de la página descarta lo que quedaba a medias, como avisa el diálogo. Una recarga no pasa por aquí.
onBeforeUnmount(() => {
    checking?.abort();
    chartResources.dispose();
    sessionStorage.removeItem(storageKey);
});
</script>

<template>
    <Head :title="`Crear en lote · ${design.name}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex min-w-0 items-center gap-3">
                <Link
                    :href="route('studio.designs.edit', design.id)"
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border text-foreground-subtle hover:bg-canvas"
                    aria-label="Volver al diseño"
                    ><Icon name="chevronLeft" class="h-4 w-4"
                /></Link>
                <div class="min-w-0">
                    <h1 class="text-xl font-bold text-foreground-strong">Crear en lote</h1>
                    <p class="truncate text-sm text-foreground-muted">Con el diseño «{{ design.name }}»</p>
                </div>
            </div>
        </template>

        <EmptyState
            v-if="!slots.length"
            title="Este diseño no tiene nada que cambiar"
            description="Un lote rellena textos, campos {{así}} e imágenes. Añade alguno al diseño o desbloquea los que tiene."
        >
            <template #icon><Icon name="grid" class="h-8 w-8" /></template>
            <Link :href="route('studio.designs.edit', design.id)" class="btn-primary">Abrir el diseño</Link>
        </EmptyState>

        <div v-else class="mx-auto max-w-4xl space-y-5">
            <nav aria-label="Pasos">
                <ol class="grid grid-cols-4 gap-2">
                    <li v-for="(label, index) in STEPS" :key="label">
                        <component
                            :is="index < draft.step ? 'button' : 'div'"
                            :type="index < draft.step ? 'button' : undefined"
                            :aria-current="index === draft.step ? 'step' : undefined"
                            :disabled="index < draft.step ? busy === 'create' : undefined"
                            class="w-full border-t-4 pt-2 text-left text-xs sm:text-sm"
                            :class="index === draft.step ? 'border-accent-fill font-semibold text-foreground-strong' : index < draft.step ? 'border-accent-border text-foreground-secondary hover:text-foreground-strong' : 'border-border text-foreground-subtle'"
                            v-on="index < draft.step ? { click: () => back(index) } : {}"
                        >
                            <span class="block text-[11px] font-normal text-foreground-subtle"
                                >Paso
                                {{ index + 1
                                }}<span v-if="index < draft.step" class="sr-only">, hecho</span></span
                            >
                            <span class="block wrap-break-word">{{ label }}</span>
                        </component>
                    </li>
                </ol>
            </nav>

            <FlashBanner
                :info="recovered ? 'Hemos recuperado lo que tenías antes de recargar la página.' : ''"
                :error="error"
            >
                <template #info>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="btn-secondary" @click="recovered = false">Seguir</button>
                        <button type="button" class="btn-secondary" @click="restart">Empezar de cero</button>
                    </div>
                </template>
            </FlashBanner>

            <section class="card space-y-5 p-4 sm:p-6" aria-labelledby="bulk-step-title">
                <h2
                    id="bulk-step-title"
                    ref="heading"
                    tabindex="-1"
                    class="text-lg font-semibold text-foreground-strong focus:outline-hidden"
                    >{{ ['Trae los datos', 'Elige qué cambia en cada diseño', 'Publicaciones (opcional)', 'Revisa antes de crear'][draft.step] }}</h2
                >

                <BulkDataStep
                    v-if="draft.step === 0"
                    :text="draft.text"
                    :table="table"
                    :error="dataError || stepIssues.map(({ message }) => message).join(' ')"
                    :slots="slots"
                    :limits="limits"
                    :images="draft.images"
                    :brand="brand"
                    @update:text="retype"
                />
                <BulkMappingStep
                    v-else-if="draft.step === 1"
                    v-model:mapping="draft.mapping"
                    :slots="slots"
                    :table="table"
                    :pages="design.pages"
                    :images="draft.images"
                    :name="draft.name"
                />
                <BulkPublicationStep
                    v-else-if="draft.step === 2"
                    v-model:publication="draft.publication"
                    :accounts="accounts"
                    :columns="table.columns"
                    :pages="design.pages"
                    :brand="brand"
                    :errors="publicationMissing"
                />
                <template v-else>
                    <BulkReviewStep
                        v-if="preview"
                        v-model:name="draft.name"
                        :preview="preview"
                        :table="table"
                        :edits="draft.edits"
                        :image-columns="imageColumns"
                        :images="draft.images"
                        :fonts="fonts"
                        :chart-resources="chartResources"
                        :brand="brand"
                        :with-drafts="draft.publication.enabled"
                        :busy="busy !== ''"
                        @edit="edit"
                        @fix="fix"
                        @remove="change($event, removeRow(table, $event))"
                        @watermark="change(null, table, $event)"
                        @picked="draft.images[$event.id] = $event.name"
                    />
                    <button v-else-if="!busy" type="button" class="btn-secondary" @click="review"
                        >Volver a comprobar</button
                    >
                </template>

                <ul
                    v-if="draft.step > 0 && stepIssues.length"
                    role="alert"
                    class="space-y-1 rounded-xl border border-danger-border bg-danger-soft px-4 py-3 text-sm text-danger-ink"
                    data-testid="bulk-issues"
                >
                    <li
                        v-for="issue in stepIssues"
                        :key="issue.message"
                        class="wrap-break-word"
                        >{{ issue.message }}</li
                    >
                </ul>

                <div class="space-y-3 border-t border-border-subtle pt-4">
                    <p
                        v-if="draft.step === 3 && summary?.left"
                        class="text-sm text-foreground-secondary"
                        data-testid="bulk-left"
                        >{{
                        summary.left
                        }}</p
                    >
                    <div class="flex flex-wrap items-center gap-3">
                        <button
                            v-if="draft.step > 0"
                            type="button"
                            class="btn-secondary"
                            :disabled="busy === 'create'"
                            @click="back(draft.step - 1)"
                            >Atrás</button
                        >
                        <button
                            v-if="draft.step < 3"
                            type="button"
                            class="btn-primary"
                            :disabled="busy !== ''"
                            data-testid="bulk-next"
                            @click="next"
                            >{{ draft.step === 2 && !draft.publication.enabled ? 'Continuar sin publicaciones' : 'Continuar' }}</button
                        >
                        <button
                            v-else-if="summary"
                            type="button"
                            class="btn-primary"
                            :disabled="!canCreate"
                            data-testid="bulk-create"
                            @click="create"
                            >{{ busy === 'create' ? 'Creando…' : summary.action }}</button
                        >
                        <p
                            role="status"
                            class="text-sm text-foreground-muted"
                            >{{ busy === 'check' ? 'Comprobando…' : '' }}</p
                        >
                    </div>
                </div>
            </section>
        </div>
        <UnsavedGuard :dirty="dirty" :transferring="uploading" place="en este lote" />
    </AuthenticatedLayout>
</template>
