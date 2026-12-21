<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import Icon from '@/Components/Icon.vue';
import BulkRunRow from '@/Components/Studio/Bulk/BulkRunRow.vue';
import { useConfirm } from '@/Composables/useConfirm';
import { usePolling } from '@/Composables/usePolling';
import { providePickerUploads } from '@/Composables/useResourceUploads';
import { studioRequest } from '@/Studio/api';
import { plural, runProgress } from '@/Studio/bulk';
import { bulkShowProps } from './props';

const props = defineProps(bulkShowProps);
const ask = useConfirm();
providePickerUploads();
const run = ref(props.run);
const busy = ref(false);
const error = ref('');
watch(() => props.run, (next) => (run.value = next));

const TITLES = { pending: 'En cola', processing: 'Creando', completed: 'Terminado', cancelled: 'Cancelado' };
const progress = computed(() => runProgress(run.value));
const pending = computed(() => run.value.counts.failed + run.value.counts.cancelled);
const calendar = computed(() => route('calendar.index', { brand_id: run.value.brand_id }));

const polling = usePolling(
    () => progress.value.active && !busy.value,
    async (signal) => {
        const before = JSON.stringify(run.value.counts);
        const { run: next } = await studioRequest('GET', route('studio.bulk.show', run.value.id), undefined, { signal });
        run.value = next;
        // Mientras avance se consulta a menudo; la espera solo crece cuando no hay novedades.
        if (progress.value.active && JSON.stringify(next.counts) !== before) setTimeout(polling.restart);
    },
    { initialDelay: 1500, maxDelay: 15000, maxAttempts: 20 },
);

/** @param {string} action @param {object} [body] */
const send = async (action, body) => {
    if (busy.value) return false;
    busy.value = true;
    error.value = '';
    try {
        run.value = (await studioRequest('POST', route(`studio.bulk.${action}`, run.value.id), body)).run;
        return true;
    } catch (failure) {
        error.value = failure.message;
        return false;
    } finally {
        busy.value = false;
    }
};
const retry = async (item, done = () => {}) => {
    if ((await send('retry', { items: [item] })) && run.value.items.find(({ id }) => id === item.id)?.status !== 'failed') done();
};
const cancel = async () => {
    const left = run.value.counts.pending + run.value.counts.exporting;
    const accepted = await ask({
        title: 'Cancelar el lote',
        message: `Se detendrá lo que falta (${plural(left, 'fila', 'filas')}). Los diseños y borradores ya creados se conservan y podrás reanudar el resto.`,
        confirmLabel: 'Cancelar el lote',
        cancelLabel: 'Seguir creando',
    });
    if (accepted) await send('cancel');
};
</script>

<template>
    <Head :title="`${run.name} · Lote`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex min-w-0 items-center gap-3">
                <Link
                    :href="route('studio.bulk.index', run.brand_id)"
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border text-foreground-subtle hover:bg-canvas"
                    aria-label="Volver a los lotes"
                    ><Icon name="chevronLeft" class="h-4 w-4"
                /></Link>
                <div class="min-w-0">
                    <h1 class="break-words text-xl font-bold text-foreground-strong">{{ run.name }}</h1>
                    <p v-if="run.design" class="truncate text-sm text-foreground-muted"
                        >Creado con el diseño «{{ run.design.name }}»</p
                    >
                </div>
            </div>
        </template>

        <div class="mx-auto flex max-w-4xl flex-col gap-5">
            <FlashBanner :error="error" />
            <section class="card space-y-4 p-4 sm:p-6" aria-labelledby="bulk-progress-title">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 id="bulk-progress-title" class="text-lg font-semibold text-foreground-strong">{{
                        TITLES[run.status]
                    }}</h2>
                    <p
                        role="status"
                        class="text-sm text-foreground-secondary"
                        data-testid="bulk-progress"
                        >{{ progress.text }}</p
                    >
                </div>
                <div
                    class="h-2 overflow-hidden rounded-full bg-surface-hover"
                    role="progressbar"
                    aria-label="Filas terminadas"
                    aria-valuemin="0"
                    :aria-valuemax="run.total"
                    :aria-valuenow="progress.done"
                >
                    <div
                        class="h-full rounded-full bg-accent-fill transition-[width]"
                        :style="{ width: `${progress.percent}%` }"
                    />
                </div>
                <p v-if="progress.active" class="text-sm text-foreground-muted">{{
                    polling.exhausted.value
                        ? 'Está tardando más de lo normal. El lote sigue en la cola del servidor: no hace falta crearlo otra vez.'
                        : 'Puedes salir de esta página: el lote sigue solo y lo encontrarás en «Lotes».'
                }}</p>
                <p v-else-if="run.with_posts && run.counts.ready" class="text-sm text-foreground-muted"
                    >Los borradores no se publican solos. Revísalos en el calendario y prográmalos cuando quieras.</p
                >
                <div class="flex flex-wrap gap-2">
                    <Link v-if="run.with_posts && run.counts.ready" :href="calendar" class="btn-primary"
                        >Ver en el calendario</Link
                    >
                    <Link
                        v-if="run.folder_id && run.items.some((item) => item.design_id)"
                        :href="route('studio.index', { brand_id: run.brand_id, folder_id: run.folder_id })"
                        class="btn-secondary"
                        >Ver los diseños</Link
                    >
                    <button v-if="polling.exhausted.value" type="button" class="btn-secondary" @click="polling.restart"
                        >Comprobar ahora</button
                    >
                    <button v-if="pending" type="button" class="btn-secondary" :disabled="busy" @click="send('retry')"
                        >Reintentar {{ plural(pending, 'fila', 'filas') }}</button
                    >
                    <button
                        v-if="progress.active"
                        type="button"
                        class="btn-danger-outline"
                        :disabled="busy"
                        @click="cancel"
                        >Cancelar</button
                    >
                </div>
            </section>

            <section class="card" aria-labelledby="bulk-rows-title">
                <h2
                    id="bulk-rows-title"
                    class="border-b border-border px-4 py-3 text-sm font-semibold text-foreground-strong"
                    >Filas</h2
                >
                <ol class="divide-y divide-border-subtle">
                    <BulkRunRow
                        v-for="item in run.items"
                        :key="item.id"
                        :item="item"
                        :run="run"
                        :busy="busy"
                        @retry="retry"
                    />
                </ol>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
