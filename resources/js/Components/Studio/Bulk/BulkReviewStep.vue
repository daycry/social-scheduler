<script setup>
import { computed } from 'vue';
import DocumentPreview from '@/Components/Studio/DocumentPreview.vue';
import BulkRowFix from './BulkRowFix.vue';
import { createDateFormatter } from '@/lib/format';
import { plural } from '@/Studio/bulk';

/** Paso 4: las tres primeras filas dibujadas de verdad y los problemas y avisos de cada fila, con su corrección al lado. */
const name = defineModel('name', { type: String, required: true });
const props = defineProps({
    preview: { type: Object, required: true },
    table: { type: Object, required: true },
    edits: { type: Object, required: true },
    imageColumns: { type: Array, required: true },
    images: { type: Object, required: true },
    fonts: { type: Array, required: true },
    chartResources: { type: Object, required: true },
    brand: { type: Object, required: true },
    withDrafts: Boolean,
    busy: Boolean,
});
const emit = defineEmits(['edit', 'fix', 'remove', 'watermark', 'picked']);
const date = computed(() => createDateFormatter(props.brand.timezone, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }, 'Sin fecha'));
const groups = computed(() =>
    [
        { key: 'problems', title: (count) => `${plural(count, 'fila necesita', 'filas necesitan')} un cambio`, help: '', rows: props.preview.rows.filter((row) => row.problems.length) },
        {
            key: 'warnings',
            title: (count) => plural(count, 'fila con un aviso', 'filas con un aviso'),
            help: 'Se crearán igual, con la letra más pequeña. Acorta el texto si quieres que quepa.',
            rows: props.preview.rows.filter((row) => !row.problems.length && row.warnings.length),
        },
    ].filter(({ rows }) => rows.length),
);
const ready = computed(() => props.preview.rows.filter((row) => !row.problems.length));
</script>

<template>
    <div class="space-y-8">
        <section aria-labelledby="bulk-previews-title">
            <h3 id="bulk-previews-title" class="text-sm font-semibold text-foreground-strong">Así quedarán</h3>
            <ul
                v-if="preview.previews.length"
                class="mt-3 grid grid-cols-1 gap-4 min-[360px]:grid-cols-2 lg:grid-cols-3"
            >
                <li v-for="row in preview.previews" :key="row.position" class="min-w-0" data-testid="bulk-preview">
                    <DocumentPreview
                        :document="row.document"
                        :label="`Vista previa de ${row.name}`"
                        :assets="preview.assets"
                        :fonts="fonts"
                        :chart-resources="chartResources"
                    />
                    <p class="mt-2 truncate text-sm font-medium">{{ row.name }}</p>
                    <p class="text-xs text-foreground-muted"
                        >Fila
                        {{ row.position
                        }}<template v-if="preview.design.pages > 1">
                            · página 1 de {{ preview.design.pages }}</template
                        ></p
                    >
                </li>
            </ul>
            <p v-else class="mt-2 text-sm text-foreground-muted"
                >Todavía no hay ninguna fila lista. Corrige las de abajo para ver cómo quedan.</p
            >
            <p
                v-if="ready.length > preview.previews.length && preview.previews.length"
                class="mt-3 text-xs text-foreground-subtle"
                >Se muestran las {{ preview.previews.length }} primeras de {{ ready.length }}.</p
            >
        </section>

        <section v-if="preview.watermark.available" aria-labelledby="bulk-watermark-title" data-testid="bulk-watermark">
            <h3 id="bulk-watermark-title" class="text-sm font-semibold text-foreground-strong">Marca de agua</h3>
            <label class="mt-2 flex items-center gap-2 text-sm"
                ><input
                    type="checkbox"
                    :checked="preview.watermark.applied"
                    :disabled="busy"
                    aria-describedby="bulk-watermark-help"
                    @click.prevent="emit('watermark', !preview.watermark.applied)"
                />Añadir la marca de agua a las imágenes</label
            >
            <p id="bulk-watermark-help" class="mt-1 wrap-break-word text-sm text-foreground-muted">{{
                preview.watermark.applied ? `Se añadirá la marca de agua de ${brand.name}. No se ve en estas vistas previas.` : 'Las imágenes saldrán sin marca de agua.'
            }}</p>
        </section>

        <section
            v-for="group in groups"
            :key="group.key"
            :aria-labelledby="`bulk-${group.key}-title`"
            :data-testid="`bulk-${group.key}`"
        >
            <h3 :id="`bulk-${group.key}-title`" class="text-sm font-semibold text-foreground-strong">{{
                group.title(group.rows.length)
            }}</h3>
            <p v-if="group.help" class="mt-1 text-sm text-foreground-muted">{{ group.help }}</p>
            <ul class="mt-3 space-y-3">
                <BulkRowFix
                    v-for="row in group.rows"
                    :key="row.position"
                    :row="row"
                    :table="table"
                    :edits="edits"
                    :image-columns="imageColumns"
                    :images="images"
                    :brand-id="brand.id"
                    :removable="preview.rows.length > 1"
                    :busy="busy"
                    @edit="(column, text) => emit('edit', row.position, column, text)"
                    @fix="emit('fix', row.position)"
                    @remove="emit('remove', row.position)"
                    @picked="emit('picked', $event)"
                />
            </ul>
        </section>

        <details v-if="ready.length" class="rounded-xl border border-border">
            <summary class="cursor-pointer px-4 py-3 text-sm font-medium">{{
                plural(ready.length, 'fila lista', 'filas listas')
            }}</summary>
            <ol
                class="max-h-80 divide-y divide-border-subtle overflow-y-auto border-t border-border-subtle text-sm"
                tabindex="0"
                aria-label="Filas listas"
            >
                <li
                    v-for="row in ready"
                    :key="row.position"
                    class="flex flex-wrap justify-between gap-x-4 gap-y-1 px-4 py-2"
                >
                    <span class="min-w-0 wrap-break-word">{{ row.position }}. {{ row.name }}</span>
                    <span v-if="withDrafts" class="text-foreground-muted">{{ date(row.scheduled_at) }}</span>
                </li>
            </ol>
        </details>

        <div class="max-w-md">
            <label for="bulk-name" class="text-sm font-semibold text-foreground-strong">Nombre del lote</label>
            <input id="bulk-name" v-model="name" maxlength="255" class="field mt-1" aria-describedby="bulk-name-help" />
            <p id="bulk-name-help" class="mt-1 text-xs text-foreground-subtle"
                >Los diseños se guardan en una carpeta nueva con este nombre.</p
            >
        </div>
    </div>
</template>
