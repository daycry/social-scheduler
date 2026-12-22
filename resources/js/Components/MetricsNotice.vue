<script setup>
import { useNetworks } from '@/Composables/useNetworks';
import { computed } from 'vue';

/** Aviso de lo que calcula la aplicación, junto a las cifras de una red que lo exige (`Network::metricsNotice()`); nada en las demás. */
const props = defineProps({
    network: { type: String, default: null },
});

const catalog = useNetworks();
const notice = computed(() => catalog.find(props.network)?.metrics_notice ?? null);
</script>

<template>
    <p
        v-if="notice"
        class="rounded-lg border border-border bg-surface-hover p-3 text-sm text-foreground-secondary"
        data-testid="metrics-notice"
        >{{ notice }}</p
    >
</template>
