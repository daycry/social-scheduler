<script setup>
import { computed } from 'vue';

/** @import { CalendarItem } from '@/types/calendar' */
const props = defineProps({
    kind: {
        type: /** @type {import('vue').PropType<'approval' | 'series' | 'manual' | 'notes'>} */ (String),
        required: true,
    },
    approval: { type: /** @type {import('vue').PropType<CalendarItem['approval_status']>} */ (String), default: null },
    // Manual que espera a que alguien lo publique.
    due: Boolean,
    // Con más aire alrededor, para la tabla.
    roomy: Boolean,
});

const APPROVALS = {
    pendiente: { label: 'Pendiente de aprobación', style: 'bg-warning-soft text-warning-ink' },
    aprobado: { label: 'Aprobado', style: 'bg-success-soft text-success-ink' },
    rechazado: { label: 'Rechazado', style: 'bg-danger-soft text-danger-ink' },
};
const badge = computed(() => {
    if (props.kind === 'approval') return { ...APPROVALS[props.approval ?? 'pendiente'], test: 'approval-badge' };
    if (props.kind === 'series') return { label: 'Serie', style: 'bg-accent-soft text-accent-strong', test: 'series-badge' };
    if (props.kind === 'manual') return { label: props.due ? 'Manual: toca publicar' : 'Manual', style: 'bg-surface-hover text-foreground', test: 'manual-badge' };
    return { label: 'Nota', style: 'bg-warning-soft text-warning-ink', test: 'notes-indicator' };
});
</script>

<template>
    <span
        class="rounded-sm text-[11px]"
        :class="[badge.style, roomy ? 'px-1.5 py-0.5' : 'px-1', { 'font-medium': kind === 'approval' || kind === 'series' }]"
        :data-testid="badge.test"
        :title="kind === 'notes' ? 'Esta publicación tiene notas internas' : undefined"
        ><span v-if="kind === 'notes'" aria-hidden="true">📝 </span>{{ badge.label }}</span
    >
</template>
