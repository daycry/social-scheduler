<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { postLabel } from '@/lib/postLabel';
import { computed } from 'vue';
import LineChart from '@/Pages/Dashboard/Partials/LineChart.vue';
import MetricsNotice from '@/Components/MetricsNotice.vue';
import { useNetworks } from '@/Composables/useNetworks';
import { fmt, TOTAL_COLOR, UNAVAILABLE } from '@/Pages/Dashboard/Partials/format';

/** Panel de campaña (C-03, CA-11): KPIs del último snapshot de cada destino. «Sin datos» nunca se pinta como 0. */
const props = defineProps({
    campaign: Object,
    brand: Object,
    summary: Object,
});

const catalog = useNetworks();
const k = computed(() => props.summary.kpis);
// Los canales de una red cuyas cifras van solas tienen su propia sección; si no hay otra red, no hay totales que enseñar.
const totals = computed(() => props.summary.by_network.length > 0 || props.summary.channels.length === 0);
const apart = computed(() => catalog.names(props.summary.channels.map((c) => c.network)));
const pct = (v) => (v === null || v === undefined ? UNAVAILABLE : `${fmt(v, 2)} %`);

// `metricCards` recibe los totales de la campaña o los de un canal.
const metricCards = (m) => [
    { key: 'views', label: 'Visualizaciones', value: fmt(m.views), none: m.views === null },
    { key: 'reach', label: 'Alcance acumulado', value: fmt(m.reach), none: m.reach === null, hint: 'Suma del alcance de cada publicación; no son usuarios únicos.' },
    { key: 'interactions', label: 'Interacciones', value: fmt(m.interactions), none: m.interactions === null },
    { key: 'likes', label: 'Me gusta', value: fmt(m.likes), none: m.likes === null },
    { key: 'comments', label: 'Comentarios', value: fmt(m.comments), none: m.comments === null },
    { key: 'shares', label: 'Compartidos', value: fmt(m.shares), none: m.shares === null },
    { key: 'saved', label: 'Guardados', value: fmt(m.saved), none: m.saved === null },
    { key: 'engagement', label: 'Engagement', value: pct(m.engagement_rate), none: m.engagement_rate === null },
];

const cards = computed(() => [
    { key: 'posts', label: 'Publicaciones', value: fmt(k.value.posts), plain: true },
    ...(totals.value ? metricCards(k.value) : []),
]);

const chart = (daily, metric, name, color = TOTAL_COLOR) => [{ name, color, points: daily.map((d) => ({ date: d.date, value: d[metric] })) }];
const DAILY = [['views', 'Visualizaciones'], ['interactions', 'Interacciones']];
/** Tarjetas de un canal: solo lo que su red da (sin alcance ni guardados vacíos). */
const channelCards = (c) => [
    { key: 'targets', label: 'Publicaciones', value: fmt(c.targets) },
    ...metricCards(c).filter((m) => !m.none || ['views', 'interactions'].includes(m.key)),
];
const range = computed(() => {
    const { starts_on: a, ends_on: b } = props.campaign;
    if (a && b) return `${a} → ${b}`;
    if (a) return `Desde ${a}`;
    if (b) return `Hasta ${b}`;
    return 'Sin fechas';
});
</script>

<template>
    <Head :title="`Campaña ${campaign.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span
                    class="h-4 w-4 shrink-0 rounded-full border border-control-border"
                    :style="{ backgroundColor: campaign.color }"
                    aria-hidden="true"
                ></span>
                <h1 class="min-w-0 wrap-break-word text-xl font-bold text-foreground-strong">{{ campaign.name }}</h1>
                <span
                    v-if="campaign.archived"
                    class="rounded-sm bg-surface-pressed px-1.5 py-0.5 text-xs font-medium text-foreground-secondary"
                    >Archivada</span
                >
                <span class="text-sm text-foreground-muted">{{ brand?.name }} · {{ range }}</span>
                <Link
                    :href="route('campaigns.index', { brand_id: campaign.brand_id })"
                    class="ms-auto text-sm font-medium text-accent-strong underline"
                    >Todas las campañas</Link
                >
            </div>
        </template>

        <div class="space-y-5">
            <p
                class="rounded-lg border border-warning-border bg-warning-soft p-3 text-sm text-warning-ink"
                data-testid="campaign-frozen-note"
            >
                Las métricas de cada publicación se actualizan durante {{ summary.frozen_days }} días tras publicarla;
                después se quedan congeladas con el último dato leído. El alcance se rotula «acumulado» porque suma el
                de cada publicación y no cuenta usuarios únicos.
            </p>

            <section
                aria-label="Resumen de la campaña"
                class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5"
                data-testid="campaign-kpis"
            >
                <div v-for="c in cards" :key="c.key" class="card p-4" :data-testid="`kpi-${c.key}`">
                    <p class="text-xs font-medium text-foreground-muted">{{ c.label }}</p>
                    <p
                        class="mt-1 font-semibold"
                        :class="c.none ? 'text-base text-foreground-muted' : 'text-2xl text-foreground-strong'"
                        >{{ c.value }}</p
                    >
                    <p v-if="c.hint" class="mt-1 text-xs text-foreground-muted">{{ c.hint }}</p>
                </div>
            </section>

            <p v-if="k.posts === 0" class="card p-5 text-sm text-foreground-muted"
                >Esta campaña aún no tiene publicaciones. Asígnala desde el compositor para ver aquí sus métricas.</p
            >

            <template v-else>
                <p
                    v-if="totals && summary.channels.length"
                    class="text-sm text-foreground-muted"
                    data-testid="apart-note"
                    >Los totales de arriba no incluyen {{ apart }}: sus cifras van aparte porque no se pueden sumar con
                    las de otras redes.</p
                >
                <section v-if="totals" class="card p-5" aria-labelledby="camp-network">
                    <h2 id="camp-network" class="text-sm font-medium text-foreground-secondary">Por red</h2>
                    <p v-if="summary.by_network.length === 0" class="mt-2 text-sm text-foreground-muted"
                        >Ninguna publicación de la campaña está publicada todavía.</p
                    >
                    <div
                        v-else
                        class="mt-3 overflow-x-auto"
                        tabindex="0"
                        role="region"
                        aria-label="Métricas de la campaña por red"
                    >
                        <table class="min-w-full text-sm" data-testid="campaign-by-network">
                            <thead class="text-left text-xs text-foreground-muted">
                                <tr>
                                    <th class="py-1 pr-3">Red</th><th class="pr-3 text-right">Destinos</th
                                    ><th class="pr-3 text-right">Visualiz.</th>
                                    <th class="pr-3 text-right">Alcance acum.</th
                                    ><th class="pr-3 text-right">Interacc.</th><th class="text-right">Engagement</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="n in summary.by_network"
                                    :key="n.network"
                                    class="border-t border-border-subtle"
                                >
                                    <th scope="row" class="py-1.5 pr-3 text-left font-medium">{{ n.network_label }}</th>
                                    <td class="pr-3 text-right">{{ fmt(n.targets) }}</td>
                                    <td class="pr-3 text-right">{{ fmt(n.views) }}</td>
                                    <td class="pr-3 text-right">{{ fmt(n.reach) }}</td>
                                    <td class="pr-3 text-right">{{ fmt(n.interactions) }}</td>
                                    <td class="text-right">{{ pct(n.engagement_rate) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <p class="text-xs text-foreground-muted" data-testid="campaign-daily-note">
                    La evolución diaria suma lo leído cada día de cada destino; un destino sin lectura ese día (p. ej.
                    ya congelado) no suma, así que su último punto puede no coincidir con los totales de arriba, que
                    usan el último dato de cada destino.
                </p>
                <section v-if="totals" class="grid gap-4 lg:grid-cols-2" aria-label="Evolución diaria">
                    <div class="card p-5">
                        <h2 class="text-sm font-medium text-foreground-secondary">Visualizaciones leídas por día</h2>
                        <div class="mt-3"
                            ><LineChart :series="chart(summary.daily, 'views', 'Visualizaciones')" :height="180"
                        /></div>
                    </div>
                    <div class="card p-5">
                        <h2 class="text-sm font-medium text-foreground-secondary">Interacciones leídas por día</h2>
                        <div class="mt-3"
                            ><LineChart :series="chart(summary.daily, 'interactions', 'Interacciones')" :height="180"
                        /></div>
                    </div>
                </section>

                <section
                    v-for="(c, i) in summary.channels"
                    :key="i"
                    class="card space-y-4 p-5"
                    :aria-label="c.label"
                    data-testid="campaign-channel"
                >
                    <h2 class="wrap-break-word text-base font-semibold text-foreground-strong">{{ c.label }}</h2>
                    <MetricsNotice :network="c.network" />
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div v-for="m in channelCards(c)" :key="m.key">
                            <dt class="text-xs font-medium text-foreground-muted">{{ m.label }}</dt>
                            <dd
                                class="font-semibold"
                                :class="m.none ? 'text-foreground-muted' : 'text-lg text-foreground-strong'"
                                >{{ m.value }}</dd
                            >
                        </div>
                    </dl>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <div v-for="[metric, name] in DAILY" :key="metric">
                            <h3 class="text-sm font-medium text-foreground-secondary">{{ name }} leídas por día</h3>
                            <LineChart :series="chart(c.daily, metric, name, catalog.color(c.network))" :height="160" />
                        </div>
                    </div>
                </section>

                <section class="card p-5" aria-labelledby="camp-posts">
                    <h2 id="camp-posts" class="text-sm font-medium text-foreground-secondary">Publicaciones</h2>
                    <p
                        v-if="summary.posts_truncated"
                        class="mt-2 rounded-sm border border-warning-border bg-warning-soft p-2 text-xs text-warning-ink"
                        data-testid="campaign-posts-truncated"
                    >
                        Se muestran las {{ summary.posts_limit }} publicaciones más recientes de
                        {{ summary.posts_total }}. Los totales y las gráficas incluyen todas.
                    </p>
                    <ul class="mt-3 divide-y">
                        <li v-for="p in summary.posts" :key="p.id" class="py-3 text-sm" data-testid="campaign-post">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <Link
                                    :href="route('posts.edit', p.id)"
                                    class="min-w-0 wrap-break-word font-medium text-accent-strong underline"
                                    >{{ p.text || 'Sin texto' }}</Link
                                >
                                <span class="text-xs text-foreground-muted"
                                    >{{ p.status_label }} ·
                                    {{ p.scheduled_local ? `${p.scheduled_local} (${p.timezone})` : 'Sin fecha' }}</span
                                >
                            </div>
                            <div
                                v-if="p.targets.length"
                                class="mt-2 overflow-x-auto"
                                tabindex="0"
                                role="region"
                                :aria-label="`Métricas por destino de ${postLabel(p.text)}`"
                            >
                                <table class="min-w-full text-xs">
                                    <thead class="text-left text-foreground-muted">
                                        <tr
                                            ><th class="py-1 pr-3">Destino</th><th class="pr-3 text-right">Visualiz.</th
                                            ><th class="pr-3 text-right">Alcance</th
                                            ><th class="pr-3 text-right">Interacc.</th
                                            ><th class="text-right">Engagement</th></tr
                                        >
                                    </thead>
                                    <tbody>
                                        <tr v-for="t in p.targets" :key="t.id" class="border-t border-border-subtle">
                                            <th scope="row" class="py-1 pr-3 text-left font-medium">
                                                <a
                                                    v-if="t.url"
                                                    :href="t.url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="text-accent-strong underline"
                                                    >{{ t.network_label }}</a
                                                >
                                                <template v-else>{{ t.network_label }}</template>
                                                <span
                                                    v-if="t.status !== 'publicada'"
                                                    class="ms-1 font-normal text-foreground-muted"
                                                    >({{ t.status_label }})</span
                                                >
                                            </th>
                                            <td class="pr-3 text-right">{{ fmt(t.metrics.views) }}</td>
                                            <td class="pr-3 text-right">{{ fmt(t.metrics.reach) }}</td>
                                            <td class="pr-3 text-right">{{ fmt(t.metrics.interactions) }}</td>
                                            <td class="text-right">{{ pct(t.engagement_rate) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </li>
                    </ul>
                </section>
            </template>
        </div>
    </AuthenticatedLayout>
</template>
