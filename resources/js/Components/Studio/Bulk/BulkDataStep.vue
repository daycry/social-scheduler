<script setup>
import { computed, onScopeDispose, ref } from 'vue';
import FormField from '@/Components/FormField.vue';
import InfoNote from '@/Components/InfoNote.vue';
import DialogShell from '@/Components/DialogShell.vue';
import BulkDatasetPicker from './BulkDatasetPicker.vue';
import { decodeTableFile, plural, tableText } from '@/Studio/bulk';

/** Paso 1: la tabla. Pegar, subir un CSV o usar una tabla de la marca acaban en el mismo cuadro de texto, que siempre se puede retocar. */
const text = defineModel('text', { type: String, required: true });
const props = defineProps({
    table: { type: Object, default: null },
    error: { type: String, default: '' },
    slots: { type: Array, required: true },
    limits: { type: Object, required: true },
    images: { type: Object, required: true },
    brand: { type: Object, required: true },
});
const SAMPLE_ROWS = 5;
const KINDS = { field: 'campo', text: 'texto', image: 'imagen' };
const fileInput = ref(null);
const fileError = ref('');
const datasetsOpen = ref(false);
const copied = ref('');
let copyTimer;
const hasImages = computed(() => props.slots.some(({ kind }) => kind === 'image'));
const placeholder = computed(() => {
    const names = [...new Set(props.slots.map(({ label }) => label))].slice(0, 3);
    return `${names.join('\t')}\n${names.map((_, index) => (index ? '…' : 'Primera fila')).join('\t')}`;
});

const readFile = async (event) => {
    const [file] = event.target.files;
    event.target.value = '';
    if (!file) return;
    fileError.value = '';
    try {
        text.value = decodeTableFile(await file.arrayBuffer());
    } catch (error) {
        fileError.value = error.message;
    }
};
const useDataset = (table) => {
    datasetsOpen.value = false;
    fileError.value = '';
    text.value = tableText(table);
};
const copyHeader = async () => {
    const header = tableText({ columns: [...new Set(props.slots.map(({ label }) => label))], rows: [] });
    try {
        await navigator.clipboard.writeText(header);
        copied.value = 'Copiado. Pégalo en la primera fila de tu hoja.';
    } catch {
        copied.value = 'El navegador no ha permitido copiar. Escribe los nombres a mano.';
    }
    clearTimeout(copyTimer);
    copyTimer = setTimeout(() => (copied.value = ''), 6000);
};
onScopeDispose(() => clearTimeout(copyTimer));
</script>

<template>
    <div class="space-y-5">
        <InfoNote title="Una fila por diseño">
            <p
                >La primera fila lleva los nombres de las columnas y cada fila siguiente crea un diseño, hasta
                {{ limits.rows }}. Si una columna se llama igual que algo del diseño, la emparejamos por ti.</p
            >
            <p v-if="hasImages" class="mt-1"
                >Para cambiar una imagen, escribe el nombre de su archivo tal como aparece en Recursos, por ejemplo
                «verano.jpg». También podrás elegirla en la revisión.</p
            >
        </InfoNote>

        <div>
            <h3 class="text-sm font-semibold text-foreground-strong">Qué puede cambiar en este diseño</h3>
            <ul class="mt-2 flex flex-wrap gap-2 text-sm">
                <li
                    v-for="slot in slots"
                    :key="slot.key"
                    class="max-w-full wrap-break-word rounded-lg bg-surface-hover px-2.5 py-1 text-foreground-secondary"
                    >{{ slot.label }} <span class="text-foreground-subtle">· {{ KINDS[slot.kind] }}</span></li
                >
            </ul>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <button type="button" class="btn-tool" @click="copyHeader">Copiar como nombres de columna</button>
                <p role="status" class="text-xs text-foreground-muted">{{ copied }}</p>
            </div>
        </div>

        <div>
            <FormField
                id="bulk-table"
                :error="error"
                error-class="mt-1"
                described-by="bulk-table-help"
                v-slot="{ control }"
            >
                <div class="flex flex-wrap items-end justify-between gap-2">
                    <label for="bulk-table" class="text-sm font-medium text-foreground"
                        >Pega aquí las celdas de tu hoja de cálculo</label
                    >
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="btn-secondary" @click="fileInput.click()">Subir un CSV</button>
                        <button type="button" class="btn-secondary" @click="datasetsOpen = true"
                            >Usar una tabla de la marca</button
                        >
                    </div>
                </div>
                <textarea
                    v-bind="control"
                    v-model="text"
                    rows="7"
                    wrap="off"
                    spellcheck="false"
                    class="field mt-2 font-mono text-xs"
                    :placeholder="placeholder"
                    data-testid="bulk-table"
                />
            </FormField>
            <p id="bulk-table-help" class="mt-1 text-xs text-foreground-subtle"
                >Selecciona las celdas en Excel, Google Sheets o Numbers, cópialas y pégalas en el cuadro.</p
            >
            <input
                ref="fileInput"
                type="file"
                accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values,text/plain"
                class="sr-only"
                tabindex="-1"
                aria-label="Archivo CSV con los datos"
                data-testid="bulk-file"
                @change="readFile"
            />
            <p v-if="fileError" role="alert" class="mt-2 text-sm text-danger">{{ fileError }}</p>
        </div>

        <div v-if="table" class="space-y-2">
            <p role="status" class="text-sm font-medium text-foreground" data-testid="bulk-table-summary"
                >{{ plural(table.rows.length, 'fila', 'filas') }} y
                {{ plural(table.columns.length, 'columna', 'columnas')
                }}<template v-if="table.skipped"
                    >.
                    {{ table.skipped === 1 ? 'Hemos quitado 1 fila vacía' : `Hemos quitado ${table.skipped} filas vacías` }}</template
                >.</p
            >
            <div
                class="overflow-x-auto rounded-lg border border-border focus-visible:outline-solid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                role="region"
                aria-label="Así leemos tu tabla"
                tabindex="0"
            >
                <table class="w-full text-left text-sm">
                    <caption class="sr-only">Primeras filas de la tabla</caption>
                    <thead class="border-b border-border bg-surface-hover text-xs text-foreground-muted">
                        <tr>
                            <th scope="col" class="px-3 py-2">Fila</th>
                            <th
                                v-for="column in table.columns"
                                :key="column"
                                scope="col"
                                class="whitespace-nowrap px-3 py-2"
                                >{{ column }}</th
                            >
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(row, index) in table.rows.slice(0, SAMPLE_ROWS)"
                            :key="index"
                            class="border-b border-border-subtle align-top last:border-0"
                        >
                            <td class="px-3 py-2 text-foreground-subtle">{{ index + 1 }}</td>
                            <td v-for="(cell, i) in row" :key="i" class="min-w-24 max-w-60 px-3 py-2"
                                ><span class="line-clamp-2 wrap-break-word">{{ images[cell] ?? cell }}</span
                                ><span v-if="cell === ''" class="text-foreground-subtle">vacía</span></td
                            >
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="table.rows.length > SAMPLE_ROWS" class="text-xs text-foreground-subtle"
                >Se muestran las {{ SAMPLE_ROWS }} primeras.</p
            >
        </div>

        <DialogShell :open="datasetsOpen" title="Tablas de la marca" @close="datasetsOpen = false">
            <BulkDatasetPicker v-if="datasetsOpen" :brand-id="brand.id" :limits="limits" @select="useDataset" />
        </DialogShell>
    </div>
</template>
