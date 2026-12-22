<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import Icon from '@/Components/Icon.vue';
import Pagination from '@/Components/Pagination.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import { createDateFormatter } from '@/lib/format';
import { runProgress } from '@/Studio/bulk';
import { bulkIndexProps } from './props';

const props = defineProps(bulkIndexProps);
const STATUS = {
    pending: { style: 'borrador', label: 'En cola' },
    processing: { style: 'procesando', label: 'Creando' },
    completed: { style: 'publicada', label: 'Terminado' },
    cancelled: { style: 'desconectada', label: 'Cancelado' },
};
const date = createDateFormatter(props.brand.timezone, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <Head title="Lotes de diseños" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <Link
                    :href="route('studio.index', { brand_id: brand.id })"
                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-border text-foreground-subtle hover:bg-canvas"
                    aria-label="Volver al estudio"
                    ><Icon name="chevronLeft" class="h-4 w-4"
                /></Link>
                <h1 class="text-xl font-bold text-foreground-strong">Lotes de diseños</h1>
            </div>
        </template>
        <div class="mx-auto max-w-4xl space-y-5">
            <EmptyState
                v-if="!runs.length"
                title="Todavía no has creado ningún lote"
                description="Abre el menú de un diseño y elige «Crear en lote» para hacer uno por cada fila de una tabla."
            >
                <template #icon><Icon name="grid" class="h-8 w-8" /></template>
                <Link :href="route('studio.index', { brand_id: brand.id })" class="btn-primary">Ir a mis diseños</Link>
            </EmptyState>
            <ul v-else class="card divide-y divide-border-subtle">
                <li v-for="run in runs" :key="run.id">
                    <Link
                        :href="route('studio.bulk.show', run.id)"
                        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 p-4 hover:bg-surface-hover focus-visible:outline-solid focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-focus"
                    >
                        <span class="min-w-0 flex-1 basis-56">
                            <span
                                class="block wrap-break-word text-sm font-medium text-foreground-strong"
                                >{{ run.name }}</span
                            >
                            <span class="mt-0.5 block text-xs text-foreground-muted"
                                >{{ date(run.created_at) }} · {{ runProgress(run).text }}</span
                            >
                        </span>
                        <StatusBadge :status="STATUS[run.status].style" :label="STATUS[run.status].label" />
                    </Link>
                </li>
            </ul>
            <Pagination
                v-if="runs.length"
                :page="pagination"
                route-name="studio.bulk.index"
                :params="{ brand: brand.id }"
                label="Paginación de lotes"
            />
        </div>
    </AuthenticatedLayout>
</template>
