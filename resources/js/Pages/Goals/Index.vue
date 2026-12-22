<script setup>
import { computed, ref, watch } from 'vue';
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import BrandSwitch from '@/Components/BrandSwitch.vue';
import EmptyState from '@/Components/EmptyState.vue';
import MetricsNotice from '@/Components/MetricsNotice.vue';
import Pagination from '@/Components/Pagination.vue';
import { createDateFormatter } from '@/lib/format';
import { useCrudForm } from '@/Composables/useCrudForm';
import { useNetworks } from '@/Composables/useNetworks';

/** @import { GoalInput, GoalView, GoalsPageProps } from '@/types/goals' */
const props = defineProps({
    brands: { type: /** @type {import('vue').PropType<GoalsPageProps['brands']>} */ (Array), required: true },
    brand: { type: /** @type {import('vue').PropType<GoalsPageProps['brand']>} */ (Object), default: null },
    goals: { type: /** @type {import('vue').PropType<GoalsPageProps['goals']>} */ (Array), required: true },
    accounts: { type: /** @type {import('vue').PropType<GoalsPageProps['accounts']>} */ (Array), required: true },
    kinds: { type: /** @type {import('vue').PropType<GoalsPageProps['kinds']>} */ (Object), required: true },
    metrics: { type: /** @type {import('vue').PropType<GoalsPageProps['metrics']>} */ (Object), required: true },
    limits: { type: /** @type {import('vue').PropType<GoalsPageProps['limits']>} */ (Object), required: true },
    pagination: { type: /** @type {import('vue').PropType<GoalsPageProps['pagination']>} */ (Object), required: true },
});
const catalog = useNetworks();
const navigating = ref(false);
const numbers = new Intl.NumberFormat('es-ES', { maximumFractionDigits: 4 });
const { form, editing, busy, firstField, reset, edit, submit, remove } = useCrudForm({
    /** @returns {GoalInput} */
    defaults: () => ({
        name: '',
        kind: 'milestone',
        metric: 'followers',
        threshold: 1000,
        social_account_id: null,
        enabled: true,
        mail_enabled: false,
    }),
    /** @param {GoalView} goal @returns {GoalInput} */
    values: ({ name, kind, metric, threshold, social_account_id, enabled, mail_enabled }) => ({
        name,
        kind,
        metric,
        threshold,
        social_account_id,
        enabled,
        mail_enabled,
    }),
    urls: {
        store: () => route('brands.goals.store', props.brand?.id ?? ''),
        update: (id) => route('goals.update', id),
        destroy: (id) => route('goals.destroy', id),
    },
    removal: (goal) => ({
        title: 'Eliminar objetivo',
        message: `¿Eliminar «${goal.name}»?`,
        confirmLabel: 'Eliminar objetivo',
    }),
    locked: navigating,
});
const integer = computed(
    () => form.kind === 'token_expiry' || (form.kind === 'milestone' && form.metric === 'followers'),
);
const minimum = computed(() => (integer.value ? props.limits.min_integer : props.limits.min_decimal));
const errors = computed(() => Object.entries(form.errors));
const unavailableAccount = computed(() => editing.value !== null && form.social_account_id !== null
    && !props.accounts.some((account) => account.id === form.social_account_id)
    ? props.goals.find((goal) => goal.id === editing.value) : null);
const zone = computed(() => props.brand?.timezone || 'UTC');
const dates = computed(() => createDateFormatter(zone.value, { dateStyle: 'medium', timeStyle: 'short' }));

/** @param {GoalView} goal */
function tokenObservation(goal) {
    if (goal.last_expires_at === null || goal.last_evaluated_at === null) return 'Caducidad no disponible.';
    const observed = Date.parse(goal.last_evaluated_at);
    const expiry = Date.parse(goal.last_expires_at);
    const label = goal.last_value !== null && goal.last_value < 0 ? 'Caducó el' : 'Caducidad conocida:';
    return Number.isFinite(observed) && Number.isFinite(expiry)
        ? `${label} ${dates.value(expiry)} (${zone.value}) · observada el ${dates.value(observed)}.`
        : 'Caducidad no disponible.';
}
const ruleHint = computed(() => {
    if (form.kind === 'drop') return 'Avisa si la reducción relativa supera este porcentaje respecto al día anterior; no son puntos porcentuales.';
    if (form.kind === 'token_expiry') return 'Avisa una vez por plazo conocido que requiera reconectar. El acceso que se renueva automáticamente no genera este aviso.';
    return 'Avisa una vez al alcanzar este hito para la métrica y cuenta elegidas.';
});

/** @param {string | null} id */
const accountNetwork = (id) => props.accounts.find((account) => account.id === id)?.network;
// Redes que un objetivo de «Toda la marca» no suma, y las que tienen un objetivo propio con una métrica calculada.
const apart = computed(() => catalog.names(props.accounts.map((account) => account.network).filter(catalog.standsAlone)));
const noticeNetworks = computed(() => [...new Set(props.goals.filter((goal) => goal.kind !== 'token_expiry')
    .map((goal) => accountNetwork(goal.social_account_id)).filter((network) => catalog.standsAlone(network)))]);

/** @param {GoalView} goal */
function ruleDescription(goal) {
    const threshold = numbers.format(goal.threshold);
    if (goal.kind === 'drop') return `Caída superior al ${threshold}% · ${goal.metric ? props.metrics[goal.metric] : 'Métrica no disponible'}`;
    if (goal.kind === 'token_expiry') return `Avisar dentro de ${threshold} días`;
    return `Hito de ${threshold} · ${goal.metric ? props.metrics[goal.metric] : ''}`;
}

watch(
    () => form.kind,
    (kind) => {
        form.metric = kind === 'token_expiry' ? null : (form.metric ?? 'followers');
    },
    { flush: 'sync' },
);
</script>

<template>
    <Head title="Objetivos y alertas" />
    <AuthenticatedLayout>
        <template #header><h1 class="text-xl font-semibold text-foreground-strong">Objetivos y alertas</h1></template>
        <div class="space-y-6">
            <BrandSwitch
                id="goals-brand"
                v-model:navigating="navigating"
                :brands="brands"
                :current="brand?.id"
                route-name="goals.index"
                empty-description="Los objetivos se configuran por marca."
                :dirty="form.isDirty"
                :disabled="busy"
            />
            <template v-if="brand">
                <p class="text-sm text-foreground-muted"
                    >Evaluación diaria con la última fecha cerrada en la marca ({{ brand.timezone || 'UTC' }}) y sus
                    redes. Sin datos suficientes no se genera una alerta.</p
                >
                <form class="grid gap-4 card p-4 sm:grid-cols-2" @submit.prevent="submit">
                    <h2
                        class="text-lg font-semibold text-foreground-strong sm:col-span-2"
                        >{{ editing === null ? 'Nuevo objetivo' : 'Editar objetivo' }}</h2
                    >
                    <div class="min-w-0 space-y-1 sm:col-span-2">
                        <label for="goal-name" class="block text-sm font-medium text-foreground"
                            >Nombre del objetivo</label
                        >
                        <input
                            id="goal-name"
                            ref="firstField"
                            v-model="form.name"
                            :aria-invalid="form.errors.name ? 'true' : undefined"
                            :aria-describedby="form.errors.name ? 'goal-error-name' : undefined"
                            class="field w-full"
                            maxlength="120"
                            required
                            :disabled="busy"
                        />
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label for="goal-kind" class="block text-sm font-medium text-foreground"
                            >Tipo de objetivo</label
                        >
                        <select
                            id="goal-kind"
                            v-model="form.kind"
                            :aria-invalid="form.errors.kind ? 'true' : undefined"
                            :aria-describedby="form.errors.kind ? 'goal-error-kind' : undefined"
                            class="field w-full"
                            required
                            :disabled="busy"
                        >
                            <option v-for="(label, value) in kinds" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div v-if="form.kind !== 'token_expiry'" class="min-w-0 space-y-1">
                        <label for="goal-metric" class="block text-sm font-medium text-foreground">Métrica</label>
                        <select
                            id="goal-metric"
                            v-model="form.metric"
                            :aria-invalid="form.errors.metric ? 'true' : undefined"
                            :aria-describedby="form.errors.metric ? 'goal-error-metric' : undefined"
                            class="field w-full"
                            required
                            :disabled="busy"
                        >
                            <option v-for="(label, value) in metrics" :key="value" :value="value">{{ label }}</option>
                        </select>
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label for="goal-account" class="block text-sm font-medium text-foreground">Cuenta</label>
                        <select
                            id="goal-account"
                            v-model="form.social_account_id"
                            :aria-invalid="form.errors.social_account_id ? 'true' : undefined"
                            :aria-describedby="form.errors.social_account_id ? 'goal-error-social_account_id' : undefined"
                            class="field w-full"
                            :required="form.kind === 'token_expiry'"
                            :disabled="busy"
                        >
                            <option
                                :value="null"
                                >{{ form.kind === 'token_expiry' ? 'Elige una cuenta' : 'Toda la marca' }}</option
                            >
                            <option v-if="unavailableAccount" :value="form.social_account_id"
                                >Cuenta no disponible:
                                {{ unavailableAccount.account_name ?? 'Referencia conservada' }}</option
                            >
                            <option v-for="account in accounts" :key="account.id" :value="account.id"
                                >{{ account.network_label }}: {{ account.name }}</option
                            >
                        </select>
                    </div>
                    <div class="min-w-0 space-y-1">
                        <label
                            for="goal-threshold"
                            class="block text-sm font-medium text-foreground"
                            >{{ form.kind === 'token_expiry' ? 'Umbral (días)' : 'Umbral' }}</label
                        >
                        <input
                            id="goal-threshold"
                            v-model.number="form.threshold"
                            :aria-invalid="form.errors.threshold ? 'true' : undefined"
                            :aria-describedby="form.errors.threshold ? 'goal-error-threshold' : undefined"
                            type="number"
                            class="field w-full"
                            :min="minimum"
                            :max="limits.max[form.kind]"
                            :step="integer ? 1 : 'any'"
                            required
                            :disabled="busy"
                        />
                    </div>
                    <p class="text-sm text-foreground-muted sm:col-span-2">{{ ruleHint }}</p>
                    <p
                        v-if="apart && form.kind !== 'token_expiry' && form.social_account_id === null"
                        class="text-sm text-foreground-muted sm:col-span-2"
                        data-testid="goal-apart"
                        >«Toda la marca» no incluye {{ apart }}: sus cifras no se pueden sumar con las de otras redes.
                        Elige la cuenta para darle su propio objetivo.</p
                    >
                    <label class="flex items-center gap-2 text-sm text-foreground"
                        ><input
                            v-model="form.enabled"
                            :aria-invalid="form.errors.enabled ? 'true' : undefined"
                            :aria-describedby="form.errors.enabled ? 'goal-error-enabled' : undefined"
                            type="checkbox"
                            :disabled="busy"
                            class="rounded border-control-border"
                        />
                        Activo</label
                    >
                    <label class="flex items-center gap-2 text-sm text-foreground"
                        ><input
                            v-model="form.mail_enabled"
                            :aria-invalid="form.errors.mail_enabled ? 'true' : undefined"
                            :aria-describedby="form.errors.mail_enabled ? 'goal-error-mail_enabled' : undefined"
                            type="checkbox"
                            :disabled="busy"
                            class="rounded border-control-border"
                        />
                        Correo opcional</label
                    >
                    <p class="text-xs text-foreground-muted sm:col-span-2"
                        >El correo requiere también la preferencia de avisos por correo y una dirección verificada.</p
                    >
                    <div v-if="errors.length" role="alert" class="text-sm text-danger sm:col-span-2"
                        ><p
                            v-for="[field, error] in errors"
                            :id="'goal-error-' + field"
                            :key="field"
                            >{{ error }}</p
                        ></div
                    >
                    <div class="flex flex-wrap gap-2 sm:col-span-2">
                        <button
                            type="submit"
                            class="btn-primary"
                            :disabled="busy"
                            >{{ form.processing ? 'Guardando…' : editing === null ? 'Crear objetivo' : 'Guardar cambios' }}</button
                        >
                        <button
                            v-if="editing !== null"
                            type="button"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="reset"
                            >Cancelar edición</button
                        >
                    </div>
                </form>
                <section class="space-y-3" aria-labelledby="goals-list-title">
                    <h2 id="goals-list-title" class="text-lg font-semibold text-foreground-strong"
                        >Objetivos de la marca</h2
                    >
                    <MetricsNotice v-for="network in noticeNetworks" :key="network" :network="network" />
                    <EmptyState
                        v-if="!goals.length"
                        compact
                        title="Aún no hay objetivos"
                        description="Crea el primero con el formulario y te avisaremos cuando se cumpla."
                    />
                    <article
                        v-for="goal in goals"
                        :key="goal.id"
                        :aria-labelledby="'goal-title-' + goal.id"
                        class="space-y-2 card p-4"
                    >
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3
                                    :id="'goal-title-' + goal.id"
                                    class="break-words font-semibold text-foreground-strong"
                                    >{{ goal.name }}</h3
                                >
                                <p class="text-sm text-foreground-muted"
                                    >{{ kinds[goal.kind] }} · {{ goal.enabled ? 'Activo' : 'Pausado' }} ·
                                    {{ goal.social_account_id === null ? 'Toda la marca' : goal.account_name ?? 'Cuenta no disponible' }}</p
                                >
                            </div>
                            <div class="flex gap-2"
                                ><button
                                    type="button"
                                    class="btn-secondary"
                                    :disabled="busy"
                                    :aria-label="`Editar «${goal.name}»`"
                                    @click="edit(goal)"
                                    >Editar</button
                                ><button
                                    type="button"
                                    class="btn-danger-outline"
                                    :disabled="busy"
                                    :aria-label="`Eliminar «${goal.name}»`"
                                    @click="remove(goal)"
                                    >Eliminar</button
                                ></div
                            >
                        </div>
                        <p class="text-sm text-foreground-secondary">{{ ruleDescription(goal) }}</p>
                        <p v-if="goal.account_requires_reconnection" class="text-sm text-warning-ink"
                            >Cuenta pendiente de reconexión; consulta Conexiones.</p
                        >
                        <p v-if="!goal.last_evaluated_at" class="text-sm text-foreground-muted">Aún sin evaluar.</p>
                        <p v-else-if="goal.last_value === null" class="text-sm text-warning-ink"
                            >Sin datos suficientes · periodo {{ goal.last_period }}.</p
                        >
                        <p
                            v-else-if="goal.kind === 'token_expiry'"
                            class="text-sm text-foreground-secondary"
                            >{{ tokenObservation(goal) }}</p
                        >
                        <p v-else class="text-sm text-foreground-secondary"
                            >Último valor:
                            {{ numbers.format(goal.last_value)
                            }}
                            · periodo {{ goal.last_period }}.</p
                        >
                    </article>
                    <Pagination
                        :page="pagination"
                        route-name="goals.index"
                        :params="{ brand_id: brand.id }"
                        label="Paginación de objetivos"
                    />
                </section>
            </template>
        </div>
    </AuthenticatedLayout>
</template>
