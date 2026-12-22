<script setup>
import { useNetworks } from '@/Composables/useNetworks';

defineProps({
    preview: /** @type {import('vue').PropType<import('@/types/reports').ReportPreview | null>} */ (Object),
    label: { type: /** @type {import('vue').PropType<(type: string) => string>} */ (Function), required: true },
});
const catalog = useNetworks();
/** @param {number | null | undefined} v */
const fmt = (v) => (v === null || v === undefined ? 'No disponible' : new Intl.NumberFormat('es-ES', { maximumFractionDigits: 1 }).format(v));
/** @param {import('@/types/reports').ReportPreview['timeline']} t */
const evolution = (t) => (t.points.length ? `${t.label}: ${t.points.length} ${t.granularity === 'week' ? 'semanas' : 'días'} con serie.` : 'Sin serie con datos en este periodo.');
</script>

<template>
    <section v-if="preview" class="card space-y-3 p-5" data-preview aria-label="Vista previa del informe">
        <h2 class="text-sm font-medium text-foreground"
            >Vista previa · {{ preview.brand.name }} · {{ preview.period.from }} - {{ preview.period.to }}</h2
        >
        <div
            v-for="(b, i) in preview.blocks"
            :key="i"
            class="min-w-0 rounded-md border border-border p-3 text-sm"
            :data-preview-block="b.type"
        >
            <h3 class="font-medium text-foreground">{{ b.title || label(b.type) }}</h3>
            <p
                v-if="b.type === 'text'"
                class="mt-1 whitespace-pre-wrap wrap-break-word text-foreground-secondary"
                >{{ b.text }}</p
            >
            <template v-else-if="b.type === 'kpis'">
                <ul v-if="preview.combined" class="mt-1 grid gap-1 sm:grid-cols-2">
                    <li v-for="c in preview.cards" :key="c.key" class="text-foreground-secondary"
                        >{{ c.label }}: <strong>{{ fmt(c.total) }}</strong></li
                    >
                </ul>
                <p
                    v-if="preview.combined && preview.channels.length"
                    class="mt-1 text-xs text-foreground-muted"
                    data-preview-apart
                    >Estos totales no incluyen {{ catalog.names(preview.channels.map((c) => c.network)) }}: sus cifras
                    van aparte.</p
                >
                <div v-for="channel in preview.channels" :key="channel.id" class="mt-2" data-preview-channel>
                    <p class="font-medium text-foreground">{{ channel.label }}</p>
                    <ul class="grid gap-1 sm:grid-cols-2">
                        <li v-for="c in channel.cards" :key="c.key" class="text-foreground-secondary"
                            >{{ c.label }}: <strong>{{ fmt(c.total) }}</strong></li
                        >
                    </ul>
                    <p class="text-xs text-foreground-muted">{{ channel.notice }}</p>
                </div>
            </template>
            <template v-else-if="b.type === 'evolution'">
                <p v-if="preview.combined" class="mt-1 text-foreground-secondary">{{ evolution(preview.timeline) }}</p>
                <p v-for="channel in preview.channels" :key="channel.id" class="mt-1 text-foreground-secondary"
                    >{{ channel.label }} · {{ evolution(channel.timeline) }}</p
                >
            </template>
            <ul v-else-if="b.type === 'top_posts'" class="mt-1 space-y-1 text-foreground-secondary">
                <li v-for="n in preview.networks.filter((x) => x.posts.length)" :key="n.label"
                    >{{ n.label }}: {{ n.posts.length }} publicaciones destacadas
                    <span v-if="n.notice" class="block text-xs text-foreground-muted">{{ n.notice }}</span></li
                >
                <li v-if="!preview.networks.some((x) => x.posts.length)" class="text-foreground-muted"
                    >Sin publicaciones con métricas en este periodo.</li
                >
            </ul>
            <div v-else-if="b.type === 'competitors'" class="mt-1 overflow-x-auto">
                <p v-if="!b.data.competitors.length && !b.data.own" class="text-foreground-muted"
                    >Sin competidores con datos.</p
                >
                <ul v-else class="space-y-1 text-foreground-secondary">
                    <li v-if="b.data.own"
                        >@{{ b.data.own.username }} (tu cuenta): {{ fmt(b.data.own.followers_end) }} seguidores</li
                    >
                    <li v-for="c in b.data.competitors" :key="c.username"
                        >@{{ c.username }}: {{ fmt(c.followers_end) }} seguidores</li
                    >
                </ul>
            </div>
            <div v-else-if="b.type === 'ads'" class="mt-1 text-foreground-secondary">
                <p v-if="!b.data.available" class="wrap-break-word">{{ b.data.message }}</p>
                <template v-else>
                    <p
                        >Cuenta {{ b.data.account }}: {{ b.data.campaigns.length }} campañas ·
                        {{ preview.period.from }} - {{ preview.period.to }}</p
                    >
                    <ul class="mt-1 space-y-1">
                        <li v-for="c in b.data.campaigns" :key="c.name" class="wrap-break-word">{{ c.name }}</li>
                    </ul>
                </template>
            </div>
        </div>
    </section>
</template>
