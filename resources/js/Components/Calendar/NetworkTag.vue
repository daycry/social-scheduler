<script setup>
import { computed } from 'vue';
import { useNetworks } from '@/Composables/useNetworks';

/** @import { CalendarItem } from '@/types/calendar' */
const props = defineProps({
    target: { type: /** @type {import('vue').PropType<CalendarItem['targets'][number]>} */ (Object), required: true },
    // Nombre corto y, al pasar por encima, el completo con su estado.
    short: Boolean,
});
const catalog = useNetworks();
// Texto oscurecido sobre un tinte claro del color de marca del catálogo del servidor.
const style = computed(() => {
    const color = catalog.color(props.target.network);
    return {
        backgroundColor: `color-mix(in srgb, ${color} 12%, rgb(var(--color-surface)))`,
        color: `color-mix(in srgb, ${color} 35%, rgb(var(--color-foreground-strong)))`,
        borderColor: `color-mix(in srgb, ${color} 35%, rgb(var(--color-control-border)))`,
    };
});
</script>

<template>
    <span
        class="rounded border px-1 text-xs"
        :style="style"
        :title="short ? `${target.network_label} · ${target.status_label}` : undefined"
        >{{ short ? catalog.shortLabel(target.network) : target.network_label }}</span
    >
</template>
