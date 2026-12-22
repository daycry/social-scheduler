<script setup>
/** @import { MetricCoverage, MetricFreshness, ComparisonQuality } from '@/types/analytics' */
import { computed } from 'vue';
import { metricQuality } from '@/Pages/Dashboard/Partials/quality';
const props = defineProps({
    coverage: /** @type {import('vue').PropType<MetricCoverage | null>} */ (Object),
    freshness: /** @type {import('vue').PropType<MetricFreshness | null>} */ (Object),
    comparison: /** @type {import('vue').PropType<ComparisonQuality | null>} */ (Object),
    compact: Boolean,
});
const quality = computed(() => metricQuality(props.coverage, props.freshness));
/** @type {Partial<Record<ComparisonQuality['status'], string>>} */
const comparisonMessages = {
    unequal_coverage: 'Comparación omitida: faltan observaciones equivalentes en los dos periodos.',
    matched_partial: 'Comparación sobre muestras parciales compatibles; no representa todos los días y cuentas del periodo.',
    not_due: 'La comparación requiere días cerrados en ambos periodos.',
};
const comparisonMessage = computed(() => props.comparison ? comparisonMessages[props.comparison.status] ?? null : null);
</script>

<template>
    <div
        v-if="quality"
        class="mt-2 text-xs leading-relaxed"
        :class="quality.warning ? 'text-warning-ink' : 'text-foreground-subtle'"
        data-testid="metric-quality"
    >
        <details v-if="compact">
            <summary
                class="cursor-pointer rounded-sm focus-visible:outline-solid focus-visible:outline-2 focus-visible:outline-focus"
                >{{ quality.label }}</summary
            >
            <p class="mt-1 max-w-md">{{ quality.detail }}</p>
        </details>
        <template v-else>
            <p class="font-medium">{{ quality.label }}</p>
            <p>{{ quality.detail }}</p>
        </template>
        <p v-if="comparisonMessage" class="mt-1 text-warning-ink">{{ comparisonMessage }}</p>
    </div>
</template>
