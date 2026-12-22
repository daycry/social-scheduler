<script setup>
/** @import { ChannelMetrics, Period, SummaryMetric } from '@/types/analytics' */
import KpiCard from '@/Components/KpiCard.vue';
import MetricsNotice from '@/Components/MetricsNotice.vue';
import { useNetworks } from '@/Composables/useNetworks';
import LineChart from './LineChart.vue';

/** Cuentas cuyas cifras no se suman con las de otras redes: una sección por cuenta, sin totales entre ellas. */
defineProps({
    channels: { type: /** @type {import('vue').PropType<ChannelMetrics[]>} */ (Array), required: true },
    comparison: { type: /** @type {import('vue').PropType<Period | null>} */ (Object), default: null },
});

const catalog = useNetworks();

/** @param {ChannelMetrics} channel @param {SummaryMetric} card */
const seriesFor = (channel, card) => [{
    name: card.label,
    color: catalog.color(channel.network),
    points: card.series.map(({ date, total }) => ({ date, value: total })),
}];
</script>

<template>
    <section
        v-for="channel in channels"
        :key="channel.id"
        class="space-y-3"
        :data-channel="channel.id"
        :aria-label="channel.label"
    >
        <h2 class="wrap-break-word text-base font-semibold text-foreground-strong"
            >{{ channel.label }}{{ channel.brand ? ` (${channel.brand.name})` : '' }}</h2
        >
        <MetricsNotice :network="channel.network" />
        <div class="grid gap-4 lg:grid-cols-2">
            <KpiCard
                v-for="card in channel.cards"
                :key="card.key"
                :data-channel-card="card.key"
                :label="card.label"
                :total="card.total"
                :available="card.available"
                :delta-pct="card.delta_pct"
                :comparing="!!comparison"
                :previous="card.previous"
                :comparison-label="comparison ? `Periodo de comparación (${comparison.from} - ${comparison.to})` : ''"
                :coverage="card.coverage"
                :freshness="card.freshness"
                :comparison-quality="card.comparison_quality"
            >
                <LineChart :series="seriesFor(channel, card)" :height="180" />
            </KpiCard>
        </div>
    </section>
</template>
