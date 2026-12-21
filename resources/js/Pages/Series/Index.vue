<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FormField from '@/Components/FormField.vue';
import EmptyState from '@/Components/EmptyState.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import { workflowError, workflowRequest } from '@/Composables/useWorkflow';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { postLabel } from '@/lib/postLabel';
import { dateIn } from '@/lib/format';
import { computed, ref, watch } from 'vue';

import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();

/**
 * Series recurrentes (T-19): diaria, semanal con días elegidos o mensual, con fin por fecha o por número de veces. Cada ocurrencia es una
 * publicación normal que aparece en el calendario; editarla la saca de la serie y cancelar la serie borra las futuras pendientes.
 */
const props = defineProps({ series: { type: Array, default: () => [] }, brands: { type: Array, default: () => [] } });

const DAYS = [[1, 'Lun'], [2, 'Mar'], [3, 'Mié'], [4, 'Jue'], [5, 'Vie'], [6, 'Sáb'], [7, 'Dom']];
const page = usePage();
const todayOf = (brandId) => dateIn(props.brands.find((b) => b.id === brandId)?.timezone);

const blank = (brandId) => ({
    brand_id: brandId,
    text: '',
    frequency: 'semanal',
    weekdays: [],
    time_local: '10:00',
    starts_on: todayOf(brandId), // hoy en la marca, no en UTC
    end_mode: 'count',
    ends_on: '',
    max_occurrences: 4,
    requires_approval: false,
    targets: {}, // account_id -> content_type seleccionado
});
const activeBrand = page.props.shell?.currentBrand?.id;
const form = ref(blank((props.brands.find((b) => b.id === activeBrand) ?? props.brands[0])?.id ?? null));
// Las cuentas son de cada marca. El primer día solo cambia si seguía siendo el «hoy» de la marca anterior.
watch(() => form.value.brand_id, (brandId, previous) => {
    form.value.targets = {};
    if (form.value.starts_on === todayOf(previous)) form.value.starts_on = todayOf(brandId);
});
const brand = computed(() => props.brands.find((b) => b.id === form.value.brand_id));
const message = ref('');
const error = ref('');
const errors = ref({});
const editErrors = ref({});
const busy = ref(false);
const editing = ref(null);
let editVersion = 0;
const edit = ref({ text: '', time_local: '', requires_approval: false });

const toggleAccount = (account, on) => {
    const next = { ...form.value.targets };
    if (on) next[account.id] = account.content_types[0]?.value;
    else delete next[account.id];
    form.value.targets = next;
};
const toggleDay = (d) => {
    const set = new Set(form.value.weekdays);
    set.has(d) ? set.delete(d) : set.add(d);
    form.value.weekdays = [...set].sort();
};
const done = (text) => {
    message.value = text;
    error.value = '';
    router.reload({ preserveScroll: true, only: ['series'] });
};

function validationErrors(result) {
    const fields = Object.create(null);
    if (result.status !== 422) return fields;
    for (const [path, messages] of Object.entries(result.data?.errors ?? {})) {
        const field = path.split('.')[0];
        fields[field] = [fields[field], ...[messages].flat()].filter(Boolean).join('\n');
    }
    return fields;
}

const create = async () => {
    if (busy.value) return;
    busy.value = true;
    errors.value = {};
    error.value = '';
    const f = form.value;
    const body = {
        brand_id: f.brand_id, frequency: f.frequency, time_local: f.time_local, starts_on: f.starts_on, text: f.text, media: [],
        weekdays: f.frequency === 'semanal' ? f.weekdays : null,
        ends_on: f.end_mode === 'date' ? f.ends_on || null : null,
        max_occurrences: f.end_mode === 'count' ? Number(f.max_occurrences) || null : null,
        requires_approval: f.requires_approval,
        targets: Object.entries(f.targets).map(([id, type]) => ({ account_id: id, content_type: type })),
    };
    const result = await workflowRequest('POST', route('workflow.series.store'), body);
    busy.value = false;
    if (result.ok) {
        form.value = blank(f.brand_id);
        done(`Serie creada con ${result.data.series.generated} publicaciones programadas.`);
    } else {
        errors.value = validationErrors(result);
        error.value = result.status === 422
            ? errors.value.series || errors.value.media || result.data?.message || workflowError(result)
            : workflowError(result);
    }
};
const cancel = async (s) => {
    if (busy.value || !(await ask({
        message: '¿Cancelar la serie? Se borrarán las publicaciones futuras pendientes.',
        confirmLabel: 'Cancelar serie',
        cancelLabel: 'Mantener serie',
    }))) return;
    if (busy.value) return;
    busy.value = true;
    const result = await workflowRequest('DELETE', route('workflow.series.cancel', s.id));
    busy.value = false;
    result.ok ? done('Serie cancelada.') : (error.value = workflowError(result));
};
const recover = async (s) => {
    if (busy.value) return;
    busy.value = true;
    const result = await workflowRequest('POST', route('workflow.series.recover', s.id));
    busy.value = false;
    result.ok ? done(`Se han recuperado ${result.data.recovered} fechas perdidas: saldrán en unos minutos.`) : (error.value = workflowError(result));
};
const startEdit = (s) => {
    editVersion++;
    editing.value = s.id;
    editErrors.value = {};
    edit.value = { text: s.text ?? '', time_local: s.time_local, requires_approval: !!s.requires_approval };
};
const closeEdit = () => {
    editVersion++;
    editing.value = null;
    editErrors.value = {};
};
const saveEdit = async (s) => {
    if (busy.value || editing.value !== s.id) return;
    const version = editVersion;
    busy.value = true;
    editErrors.value = {};
    error.value = '';
    const result = await workflowRequest('PATCH', route('workflow.series.update', s.id), { text: edit.value.text, time_local: edit.value.time_local, requires_approval: edit.value.requires_approval });
    busy.value = false;
    const sameEdit = version === editVersion;
    if (result.ok) {
        if (sameEdit) closeEdit();
        done('Serie actualizada: las ocurrencias futuras sin editar han cambiado.');
    } else {
        const fields = validationErrors(result);
        if (sameEdit) editErrors.value = fields;
        error.value = result.status === 422
            ? fields.series || fields.targets || fields.media || result.data?.message || workflowError(result)
            : workflowError(result);
    }
};
const freq = (s) => ({ diaria: 'Cada día', mensual: 'Cada mes', semanal: `Cada semana (${(s.weekdays ?? []).map((d) => DAYS.find((x) => x[0] === d)?.[1]).join(', ')})` })[s.frequency];
const ends = (s) => (s.ends_on ? `hasta el ${s.ends_on}` : s.max_occurrences ? `${s.max_occurrences} veces` : 'sin fin');
</script>

<template>
    <Head title="Series" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-foreground-strong">Series recurrentes</h1>
        </template>

        <div class="max-w-4xl space-y-6">
            <p
                v-if="message"
                class="rounded-lg border border-success-border bg-success-soft p-3 text-sm text-success-ink"
                role="status"
                data-testid="series-message"
                >{{ message }}</p
            >
            <p
                v-if="error"
                class="rounded-lg border border-danger-border bg-danger-soft p-3 text-sm text-danger-ink"
                role="alert"
                data-testid="series-error"
                >{{ error }}</p
            >

            <section v-if="brands.length" class="card p-4" aria-labelledby="new-series">
                <h2 id="new-series" class="text-base font-semibold text-foreground-strong">Nueva serie</h2>
                <form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="create">
                    <div>
                        <FormField
                            id="s-brand"
                            :error="errors.brand_id"
                            error-class="whitespace-pre-line"
                            v-slot="{ control }"
                        >
                            <label for="s-brand" class="block text-sm font-medium text-foreground">Marca</label>
                            <select v-bind="control" v-model="form.brand_id" class="field w-full">
                                <option v-for="b in brands" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </select>
                        </FormField>
                    </div>
                    <div>
                        <FormField
                            id="s-freq"
                            :error="errors.frequency"
                            error-class="whitespace-pre-line"
                            v-slot="{ control }"
                        >
                            <label for="s-freq" class="block text-sm font-medium text-foreground">Frecuencia</label>
                            <select
                                v-bind="control"
                                v-model="form.frequency"
                                class="field w-full"
                                data-testid="series-frequency"
                            >
                                <option value="diaria">Diaria</option>
                                <option value="semanal">Semanal</option>
                                <option value="mensual">Mensual</option>
                            </select>
                        </FormField>
                    </div>
                    <div v-if="form.frequency === 'semanal'" class="sm:col-span-2"
                        ><FormField :error="errors.weekdays" error-class="whitespace-pre-line" v-slot="{ group }">
                            <fieldset v-bind="group">
                                <legend class="text-sm font-medium text-foreground">Días de la semana</legend>
                                <div class="mt-1 flex flex-wrap gap-3">
                                    <label v-for="d in DAYS" :key="d[0]" class="inline-flex items-center gap-1 text-sm">
                                        <input
                                            type="checkbox"
                                            class="h-4 w-4 rounded border-control-border text-accent"
                                            :checked="form.weekdays.includes(d[0])"
                                            :data-testid="`weekday-${d[0]}`"
                                            @change="toggleDay(d[0])"
                                        />{{ d[1] }}
                                    </label>
                                </div>
                            </fieldset>
                        </FormField></div
                    >
                    <div>
                        <FormField
                            id="s-time"
                            :error="errors.time_local"
                            error-class="whitespace-pre-line"
                            v-slot="{ control }"
                        >
                            <label for="s-time" class="block text-sm font-medium text-foreground"
                                >Hora (zona de la marca{{ brand ? `: ${brand.timezone}` : '' }})</label
                            >
                            <input
                                v-bind="control"
                                v-model="form.time_local"
                                type="time"
                                class="field w-full"
                                required
                                data-testid="series-time"
                            />
                        </FormField>
                    </div>
                    <div>
                        <FormField
                            id="s-start"
                            :error="errors.starts_on"
                            error-class="whitespace-pre-line"
                            v-slot="{ control }"
                        >
                            <label for="s-start" class="block text-sm font-medium text-foreground">Primer día</label>
                            <input
                                v-bind="control"
                                v-model="form.starts_on"
                                type="date"
                                class="field w-full"
                                required
                                data-testid="series-start"
                            />
                        </FormField>
                    </div>
                    <fieldset class="sm:col-span-2">
                        <legend class="text-sm font-medium text-foreground">Fin</legend>
                        <div class="mt-1 flex flex-wrap items-center gap-4 text-sm">
                            <label class="inline-flex items-center gap-1"
                                ><input v-model="form.end_mode" type="radio" value="count" />Tras</label
                            >
                            <FormField
                                id="s-count"
                                :error="errors.max_occurrences"
                                error-class="whitespace-pre-line"
                                v-slot="{ control }"
                            >
                                <label class="sr-only" for="s-count">Número de veces</label>
                                <input
                                    v-bind="control"
                                    v-model="form.max_occurrences"
                                    type="number"
                                    min="1"
                                    max="366"
                                    class="field w-24"
                                    :disabled="form.end_mode !== 'count'"
                                    data-testid="series-count"
                                />
                            </FormField>
                            <span>veces</span>
                            <label class="inline-flex items-center gap-1"
                                ><input v-model="form.end_mode" type="radio" value="date" />El día</label
                            >
                            <FormField
                                id="s-end"
                                :error="errors.ends_on"
                                error-class="whitespace-pre-line"
                                v-slot="{ control }"
                            >
                                <label class="sr-only" for="s-end">Fecha de fin</label>
                                <input
                                    v-bind="control"
                                    v-model="form.ends_on"
                                    type="date"
                                    class="field w-auto"
                                    :disabled="form.end_mode !== 'date'"
                                />
                            </FormField>
                            <label class="inline-flex items-center gap-1"
                                ><input v-model="form.end_mode" type="radio" value="none" />Sin fin</label
                            >
                        </div>
                    </fieldset>
                    <div class="sm:col-span-2"
                        ><FormField :error="errors.targets" error-class="whitespace-pre-line" v-slot="{ group }">
                            <fieldset v-bind="group">
                                <legend class="text-sm font-medium text-foreground">Cuentas de destino</legend>
                                <p v-if="!brand?.accounts.length" class="text-xs text-foreground-muted"
                                    >Esta marca no tiene cuentas conectadas.</p
                                >
                                <div
                                    v-for="a in brand?.accounts ?? []"
                                    :key="a.id"
                                    class="mt-1 flex flex-wrap items-center gap-2 text-sm"
                                >
                                    <label class="inline-flex items-center gap-1">
                                        <input
                                            type="checkbox"
                                            class="h-4 w-4 rounded border-control-border text-accent"
                                            :checked="a.id in form.targets"
                                            :data-testid="`series-account-${a.id}`"
                                            @change="toggleAccount(a, $event.target.checked)"
                                        />
                                        {{ a.network_label }} · {{ a.name }}
                                    </label>
                                    <template v-if="a.id in form.targets">
                                        <label class="sr-only" :for="`s-type-${a.id}`"
                                            >Tipo de contenido de {{ a.name }}</label
                                        >
                                        <select
                                            :id="`s-type-${a.id}`"
                                            v-model="form.targets[a.id]"
                                            class="field w-auto py-1"
                                        >
                                            <option
                                                v-for="t in a.content_types"
                                                :key="t.value"
                                                :value="t.value"
                                                >{{ t.label }}</option
                                            >
                                        </select>
                                    </template>
                                </div>
                            </fieldset>
                        </FormField></div
                    >
                    <div class="sm:col-span-2">
                        <FormField
                            id="s-text"
                            :error="errors.text"
                            error-class="whitespace-pre-line"
                            v-slot="{ control }"
                        >
                            <label for="s-text" class="block text-sm font-medium text-foreground">Texto</label>
                            <textarea
                                v-bind="control"
                                v-model="form.text"
                                rows="3"
                                class="field w-full"
                                data-testid="series-text"
                            ></textarea>
                        </FormField>
                    </div>
                    <div class="sm:col-span-2">
                        <FormField
                            :error="errors.requires_approval"
                            error-class="whitespace-pre-line"
                            v-slot="{ control }"
                        >
                            <label class="inline-flex items-center gap-2 text-sm text-foreground">
                                <input
                                    v-bind="control"
                                    v-model="form.requires_approval"
                                    type="checkbox"
                                    class="h-4 w-4 rounded border-control-border text-accent"
                                    data-testid="series-requires-approval"
                                />
                                Cada publicación necesita aprobación antes de salir
                            </label>
                        </FormField>
                    </div>
                    <div class="sm:col-span-2">
                        <button
                            type="submit"
                            class="btn btn-primary"
                            :disabled="busy || Object.keys(form.targets).length === 0"
                            data-testid="series-create"
                            >Crear serie</button
                        >
                    </div>
                </form>
            </section>
            <EmptyState
                v-else
                title="Necesitas una marca"
                description="Crea una marca y conecta una cuenta para programar series."
            >
                <Link :href="route('brands.index')" class="btn-primary">Ir a marcas</Link>
            </EmptyState>

            <section aria-labelledby="my-series">
                <h2 id="my-series" class="mb-2 text-base font-semibold text-foreground-strong">Tus series</h2>
                <p v-if="series.length === 0" class="card p-4 text-sm text-foreground-muted"
                    >Todavía no tienes series.</p
                >
                <ul class="space-y-3">
                    <li v-for="s in series" :key="s.id" class="card p-4" :data-testid="`series-${s.id}`">
                        <div class="flex flex-wrap items-center gap-2">
                            <StatusBadge :status="s.status" :label="s.status === 'activa' ? 'Activa' : 'Cancelada'" />
                            <span class="text-sm font-medium text-foreground-strong"
                                >{{ freq(s) }} a las {{ s.time_local }}</span
                            >
                            <span class="text-xs text-foreground-muted"
                                >desde {{ s.starts_on }} · {{ ends(s) }} · {{ s.generated }} generadas<template
                                    v-if="s.requires_approval"
                                >
                                    · con aprobación</template
                                ></span
                            >
                        </div>
                        <p
                            v-if="s.last_error"
                            class="mt-2 rounded-lg border border-danger-border bg-danger-soft p-2 text-sm text-danger-ink"
                            role="alert"
                            :data-testid="`series-last-error-${s.id}`"
                        >
                            No se han podido generar publicaciones: {{ s.last_error }} Las fechas que pasen mientras
                            tanto no se recuperan solas; al corregirlo, la serie sigue desde la próxima fecha.
                        </p>
                        <div
                            v-if="s.status === 'activa' && s.recoverable > 0"
                            class="mt-2 rounded-lg border border-warning-border bg-warning-soft p-2 text-sm text-warning-ink"
                            :data-testid="`series-recover-${s.id}`"
                        >
                            <p
                                >Hay {{ s.recoverable }}
                                {{ s.recoverable === 1 ? 'fecha reciente que no se generó' : 'fechas recientes que no se generaron'
                                }}. Solo se recuperan las de los últimos días; las más antiguas no se reconstruyen.</p
                            >
                            <button
                                type="button"
                                class="btn btn-secondary mt-1 px-3 py-1 text-sm"
                                :disabled="busy"
                                data-testid="series-recover"
                                @click="recover(s)"
                                >Recuperar fechas perdidas</button
                            >
                        </div>
                        <p class="mt-1 line-clamp-2 text-sm text-foreground">{{ s.text || '(sin texto)' }}</p>
                        <ul class="mt-2 flex flex-wrap gap-1.5">
                            <li
                                v-for="o in s.occurrences.slice(0, 12)"
                                :key="o.date"
                                class="rounded border border-border bg-canvas px-1.5 py-0.5 text-xs"
                            >
                                <Link
                                    v-if="o.post_id && o.status !== 'eliminada'"
                                    :href="route('posts.edit', o.post_id)"
                                    class="link"
                                    >{{ o.date }}</Link><span v-else>{{ o.date }}</span>
                                <span v-if="o.edited" class="text-warning-ink"> · editada</span>
                            </li>
                        </ul>
                        <div v-if="s.status === 'activa'" class="mt-3 flex flex-wrap gap-2">
                            <button type="button" class="btn btn-secondary px-3 py-1 text-sm" @click="startEdit(s)"
                                >Editar serie</button
                            >
                            <button
                                type="button"
                                class="btn btn-secondary px-3 py-1 text-sm"
                                data-testid="series-cancel"
                                :aria-label="`Cancelar la serie ${postLabel(s.text)}`"
                                @click="cancel(s)"
                                >Cancelar serie</button
                            >
                        </div>
                        <form v-if="editing === s.id" class="mt-3 space-y-2" @submit.prevent="saveEdit(s)">
                            <FormField
                                :id="`e-text-${s.id}`"
                                :error="editErrors.text"
                                error-class="whitespace-pre-line"
                                v-slot="{ control }"
                            >
                                <label :for="`e-text-${s.id}`" class="block text-sm font-medium text-foreground"
                                    >Texto de las próximas ocurrencias</label
                                >
                                <textarea v-bind="control" v-model="edit.text" rows="3" class="field w-full"></textarea>
                            </FormField>
                            <FormField
                                :id="`e-time-${s.id}`"
                                :error="editErrors.time_local"
                                error-class="whitespace-pre-line"
                                v-slot="{ control }"
                            >
                                <label :for="`e-time-${s.id}`" class="block text-sm font-medium text-foreground"
                                    >Hora</label
                                >
                                <input
                                    v-bind="control"
                                    v-model="edit.time_local"
                                    type="time"
                                    class="field w-auto"
                                    required
                                />
                            </FormField>
                            <FormField
                                :error="editErrors.requires_approval"
                                error-class="whitespace-pre-line"
                                v-slot="{ control }"
                            >
                                <label class="inline-flex items-center gap-2 text-sm text-foreground">
                                    <input
                                        v-bind="control"
                                        v-model="edit.requires_approval"
                                        type="checkbox"
                                        class="h-4 w-4 rounded border-control-border text-accent"
                                        :data-testid="`series-edit-approval-${s.id}`"
                                    />
                                    Cada publicación necesita aprobación antes de salir
                                </label>
                            </FormField>
                            <p class="text-xs text-foreground-muted"
                                >Las ocurrencias que hayas editado a mano no cambian su texto u hora. Al activar la
                                aprobación, las próximas publicaciones pendientes de salir pasan a pendientes de
                                aprobar; al desactivarla, las pendientes se programan.</p
                            >
                            <div class="flex gap-2">
                                <button type="submit" class="btn btn-primary px-3 py-1 text-sm" :disabled="busy"
                                    >Guardar</button
                                >
                                <button type="button" class="btn btn-secondary px-3 py-1 text-sm" @click="closeEdit"
                                    >Cerrar</button
                                >
                            </div>
                        </form>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
