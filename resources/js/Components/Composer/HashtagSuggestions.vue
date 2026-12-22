<script setup>
import { computed, nextTick, ref } from 'vue';
import MetricsNotice from '@/Components/MetricsNotice.vue';
import PopoverPanel from '@/Components/PopoverPanel.vue';
import { useComposerContext } from '@/Composables/useComposer';
import { useNetworks } from '@/Composables/useNetworks';
import { requestJson } from '@/lib/http';

/**
 * Menú «Hashtags» (C-04a) de la barra del editor: sugerencias del HISTÓRICO PROPIO de la marca (sin IA), ordenadas por la mejora de
 * interacciones sobre su media. Cada chip inserta `#tag` en el cursor del campo activo. Si el texto supera el máximo de hashtags de
 * alguna red elegida (Instagram 30, …) se avisa; el contador por red del compositor ya lo marca en rojo. Las redes cuyas cifras van solas
 * tienen su propia lista, con su aviso.
 */
const emit = defineEmits(['insert']);
const { brand, form, accounts, limits, hashtagsOf, insertIntoActive } = useComposerContext();

const open = ref(false);
const loading = ref(false);
const failed = ref(false);
const groups = ref([]); // `{ network, result }`; `network` es null en la lista de las redes que se comparan entre sí
const button = ref(null);
const list = ref(null);

const catalog = useNetworks();
const suggested = computed(() => groups.value.filter((g) => g.result.available));
const accountOf = (id) => accounts.value.find((a) => a.id === id);

// Máximo de hashtags por destino elegido (los tipos sin tope no aparecen).
const maxima = computed(() =>
    form.targets
        .map((t) => ({ account: accountOf(t.account_id), target: t, max: limits.value?.[t.content_type]?.max_hashtags ?? null }))
        .filter((r) => r.max != null),
);
const exceeded = computed(() => maxima.value.filter((r) => hashtagsOf(r.target) > r.max));
const label = (r) => `${r.account?.network_label ?? r.account?.name ?? 'Esta red'}`;

const load = async () => {
    loading.value = true;
    failed.value = false;
    try {
        const networks = [...new Set(accounts.value.map((a) => a.network))];
        const alone = networks.filter(catalog.standsAlone);
        const lists = alone.length && alone.length === networks.length ? alone : [null, ...alone];
        groups.value = await Promise.all(
            lists.map(async (network) => ({
                network,
                result: await requestJson('GET', route('brands.hashtags', network ? { brand: brand.value.id, network } : brand.value.id)),
            })),
        );
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
};

const close = () => {
    open.value = false;
};
const toggle = async () => {
    open.value = !open.value;
    if (!open.value) return;
    await load();
    await nextTick();
    // Al llegar las sugerencias, el foco pasa a la primera si la persona sigue en el menú.
    const first = list.value?.querySelector('button');
    if (first?.closest('[role="dialog"]').contains(document.activeElement)) first.focus();
};
const pick = (tag) => {
    const text = `#${tag.tag}`;
    if (!insertIntoActive(text, { pad: true })) emit('insert', text, { pad: true });
};
const lift = (t) => (t.lift_pct == null ? null : `${t.lift_pct > 0 ? '+' : ''}${String(t.lift_pct).replace('.', ',')} %`);
</script>

<template>
    <!-- En móvil el menú se ancla a la barra del editor (ancho completo); desde `sm` cuelga del botón. -->
    <div class="sm:relative">
        <button
            ref="button"
            type="button"
            class="btn btn-secondary"
            aria-haspopup="dialog"
            :aria-expanded="open"
            data-testid="hashtags-open"
            @click="toggle"
            ><span aria-hidden="true"># </span>Hashtags</button
        >

        <PopoverPanel
            :open="open"
            :trigger="button"
            label="Hashtags sugeridos"
            class="inset-x-0 top-full sm:inset-x-auto sm:left-0 sm:w-96"
            data-testid="hashtags-menu"
            @close="close"
        >
            <p class="text-xs text-foreground-muted"
                >De tu propio histórico (sin IA): los que has usado al menos
                {{ groups[0]?.result.min_uses ?? 2 }} veces, de mejor a peor rendimiento.</p
            >

            <p v-if="loading" class="mt-2 text-sm text-foreground-muted" role="status">Cargando…</p>
            <p v-else-if="failed" class="mt-2 text-sm text-danger" role="alert"
                >No se pudieron cargar las sugerencias.</p
            >
            <p
                v-else-if="groups.length && !suggested.length"
                class="mt-2 text-sm text-foreground-muted"
                data-testid="hashtags-empty"
                >{{ groups[0].result.reason }}</p
            >
            <div v-else ref="list" class="max-h-60 overflow-y-auto">
                <section v-for="g in suggested" :key="g.network ?? 'combined'" data-testid="hashtags-group">
                    <h3 v-if="g.network" class="mt-3 text-xs font-medium text-foreground-secondary">{{
                        catalog.label(g.network)
                    }}</h3>
                    <ul
                        class="mt-2 flex flex-wrap gap-1.5"
                        :aria-label="g.network ? `Hashtags de ${catalog.label(g.network)}` : 'Hashtags'"
                    >
                        <li v-for="t in g.result.tags" :key="t.tag">
                            <button
                                type="button"
                                class="rounded-full border border-accent-marker bg-accent-soft px-2.5 py-1 text-sm font-medium text-accent-strong hover:bg-accent-marker focus:outline-hidden focus-visible:ring-2 focus-visible:ring-focus"
                                data-testid="hashtag-chip"
                                :title="`${t.uses} usos · ${Math.round(t.avg_interactions)} interacciones de media`"
                                @click="pick(t)"
                                >#{{ t.tag
                                }}<span class="ms-1.5 text-xs font-normal text-accent-strong/80"
                                    >{{ t.uses }}×<template v-if="lift(t)"> · {{ lift(t) }}</template></span
                                ></button
                            >
                        </li>
                    </ul>
                    <MetricsNotice class="mt-2" :network="g.network" />
                </section>
            </div>

            <p v-if="maxima.length" class="mt-2 text-xs text-foreground-muted" data-testid="hashtags-max">
                Máximo por red:
                <template v-for="(r, i) in maxima" :key="r.target.account_id + r.target.content_type"
                    ><template v-if="i">, </template>{{ label(r) }} {{ r.max }}</template
                >.
            </p>
            <p
                v-if="exceeded.length"
                class="mt-1 text-xs font-medium text-danger"
                role="status"
                data-testid="hashtags-over"
            >
                Supera el máximo de hashtags en
                <template v-for="(r, i) in exceeded" :key="r.target.account_id + r.target.content_type"
                    ><template v-if="i">, </template>{{ label(r) }} ({{ hashtagsOf(r.target) }} de
                    {{ r.max }})</template
                >.
            </p>

            <p class="mt-2 border-t border-border-subtle pt-2 text-right"
                ><button type="button" class="text-xs font-medium text-accent-strong underline" @click="close"
                    >Cerrar</button
                ></p
            >
        </PopoverPanel>
    </div>
</template>
