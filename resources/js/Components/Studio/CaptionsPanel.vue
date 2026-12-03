<script setup>
import { studioFontGroups, studioFontWeightChoices, studioFontWeightStyle } from '@/Studio/fonts';
import ClientPagination from '@/Components/ClientPagination.vue';
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { CAPTION_LIMITS, compileCaptions, parseCaptionFile, encodeCaptionFile } from '@/Studio/captions';
import { downloadBlob } from '@/Studio/download';
import { STUDIO_DOCUMENT_COLORS } from '@/Studio/document';
import { studioRequest } from '@/Studio/api';
import AiNotConfigured from '@/Components/AiNotConfigured.vue';
const props = defineProps({ document: Object, time: Number, duration: Number, apply: Function, disabled: Boolean, fonts: Array, brandId: Number });
const emit = defineEmits(['seek']);
const error = ref(''), warnings = ref([]), saving = ref(false), selectedId = ref(''), query = ref(''), page = ref(1), mode = ref('append'), offset = ref(0);
const captions = computed(() => props.document.timeline.captions);
const cues = computed(() => captions.value?.cues ?? []);
const style = computed(() => captions.value?.style ?? { fontFamily: 'Arial' });
const index = computed(() => compileCaptions(cues.value));
const activeIds = computed(() => new Set(index.value.at(props.time ?? 0).map(cue => cue.id)));
const filtered = computed(() => cues.value.filter(cue => cue.text.toLocaleLowerCase().includes(query.value.toLocaleLowerCase())));
const lastPage = computed(() => Math.max(1, Math.ceil(filtered.value.length / 50)));
const rows = computed(() => filtered.value.slice((page.value - 1) * 50, page.value * 50));
const selected = computed(() => cues.value.find(cue => cue.id === selectedId.value));
const blocked = computed(() => props.disabled || saving.value);
const fontChoices = computed(() => (props.fonts ?? []).filter(font => font.status === 'ready' && (!font.archived_at || font.id === style.value.font_id)));
const fontGroups = computed(() => studioFontGroups(fontChoices.value.filter(font => !font.archived_at).map(font => font.family), style.value.fontFamily));
const weightChoices = computed(() => studioFontWeightChoices(style.value.fontFamily, style.value.fontWeight));
let generation = 0;
watch(query, () => { page.value = 1; });
watch(() => props.document, () => { generation++; page.value = Math.min(page.value, lastPage.value); });
onBeforeUnmount(() => { generation++; });
async function apply(operation) {
    if (blocked.value) return;
    error.value = ''; warnings.value = []; saving.value = true;
    try { await props.apply(operation); }
    catch (e) { error.value = e.message; }
    finally { saving.value = false; }
}
async function addCue() {
    const start = props.time < props.duration ? props.time : 0;
    const cue = { id: `cue_${crypto.randomUUID()}`, start, end: Math.min(props.duration, start + 2), text: 'Nuevo subtítulo' };
    await apply({ action: 'upsert', cue });
    selectedId.value = cue.id;
}
async function importFile(event) {
    const file = event.target.files?.[0];
    if (!file || blocked.value) return;
    error.value = ''; warnings.value = [];
    const request = ++generation;
    try {
        if (file.size > CAPTION_LIMITS.importBytes || !/\.(?:srt|vtt)$/i.test(file.name)) throw new Error('Elige un archivo SRT o VTT de hasta512KiB.');
        const bytes = await file.arrayBuffer();
        if (request !== generation) return;
        if (bytes.byteLength > CAPTION_LIMITS.importBytes) throw new Error('El archivo supera512KiB.');
        const text = new TextDecoder('utf-8', { fatal: true }).decode(bytes), format = /\.vtt$/i.test(file.name) ? 'vtt' : 'srt';
        const parsed = parseCaptionFile(text, format);
        await apply({ action: 'import', format, text, mode: mode.value });
        if (!error.value) warnings.value = parsed.warnings;
    } catch (e) { error.value = e.message; }
    finally { event.target.value = ''; }
}
function patchCue(patch) { if (selected.value) return apply({ action: 'upsert', cue: { ...selected.value, ...patch } }); }
function patchStyle(key, value) {
    const next = key === 'fontWeight' ? studioFontWeightStyle(style.value, props.fonts, value) : { ...style.value, [key]: value };
    return apply({ action: 'style', style: next });
}
function chooseFont(value) {
    const next = { ...style.value };
    if (value.startsWith('id:')) {
        const font = props.fonts?.find(font => font.id === Number(value.slice(3)));
        if (!font) { error.value = 'La tipografía no está disponible.'; return; }
        next.font_id = font.id; next.fontFamily = font.family;
    } else { delete next.font_id; next.fontFamily = value; }
    return apply({ action: 'style', style: next });
}
// Traducción con IA (T-35): el asistente configurado (Claude) propone la traducción; no se guarda nada hasta pulsar «Aplicar». Los textos solo
// se envían al pulsar «Traducir con IA» y sin correos, teléfonos ni enlaces. Sin asistente activado se muestra el mismo aviso que el resto de textos con IA.
const TRANSLATE_BATCH = { cues: 40, chars: 12000 };
const LANGUAGES = ['inglés', 'francés', 'alemán', 'italiano', 'portugués', 'catalán', 'español'];
const aiText = ref(null), translating = ref(false), language = ref('inglés'), proposal = ref(null), translateError = ref('');
const canTranslate = computed(() => !!props.brandId && cues.value.length > 0);
async function loadAiStatus() {
    if (!props.brandId || aiText.value !== null) return;
    try { aiText.value = (await studioRequest('GET', route('studio.ai.status', props.brandId))).text ?? { enabled: false }; }
    catch { aiText.value = { enabled: false }; }
}
function batches() {
    const out = []; let current = [], chars = 0;
    for (const cue of cues.value) {
        if (current.length && (current.length >= TRANSLATE_BATCH.cues || chars + cue.text.length > TRANSLATE_BATCH.chars)) { out.push(current); current = []; chars = 0; }
        current.push({ id: cue.id, text: cue.text }); chars += cue.text.length;
    }
    if (current.length) out.push(current);
    return out;
}
async function translate() {
    if (blocked.value || translating.value || !canTranslate.value) return;
    translateError.value = ''; proposal.value = null; translating.value = true;
    const request = ++generation, texts = new Map();
    try {
        for (const batch of batches()) {
            const result = await studioRequest('POST', route('studio.ai-text', props.brandId), { action: 'translate_captions', language: language.value, cues: batch });
            if (request !== generation) return;
            for (const cue of result.result.cues) texts.set(cue.id, cue.text);
        }
        proposal.value = { language: language.value, texts, cues: cues.value.map(cue => ({ ...cue, text: texts.get(cue.id) ?? cue.text })) };
    } catch (e) { translateError.value = e.message; }
    finally { translating.value = false; }
}
async function applyTranslation() {
    if (!proposal.value) return;
    const current = new Map(cues.value.map(cue => [cue.id, cue]));
    // Solo cambian los textos: los tiempos y los ids son los actuales (si algún subtítulo cambió mientras tanto, se conserva su tiempo).
    const next = proposal.value.cues.filter(cue => current.has(cue.id)).map(cue => ({ ...current.get(cue.id), text: cue.text }));
    await apply({ action: 'replace', captions: { ...(captions.value ?? { style: style.value }), cues: next } });
    if (!error.value) proposal.value = null;
}
function exportTranslation(format) {
    translateError.value = '';
    try {
        downloadBlob(new Blob([encodeCaptionFile(proposal.value.cues, format)], { type: format === 'vtt' ? 'text/vtt;charset=utf-8' : 'application/x-subrip;charset=utf-8' }), `captions-${proposal.value.language}.${format}`);
    } catch (e) { translateError.value = e.message; }
}
function exportFile(format) {
    error.value = '';
    try {
        const text = encodeCaptionFile(cues.value, format);
        downloadBlob(new Blob([text], { type: format === 'vtt' ? 'text/vtt;charset=utf-8' : 'application/x-subrip;charset=utf-8' }), `captions.${format}`);
    } catch (e) { error.value = e.message; }
}
</script>
<template>
    <section aria-label="Subtítulos" class="min-w-0 space-y-3 border-t border-border pt-4" data-testid="captions-panel">
        <div class="flex flex-wrap items-center gap-2"
            ><h3 class="mr-auto text-xs font-semibold text-foreground-secondary"
                >Subtítulos <span class="font-normal text-foreground-subtle">{{ cues.length }}/5000</span></h3
            ><button type="button" class="btn-tool" :disabled="blocked" @click="addCue">Añadir subtítulo</button></div
        >
        <p class="text-[11px] text-foreground-subtle"
            >Una pista para todo el proyecto. Importa SRT/VTT o escribe texto; el reconocimiento de voz aún no está
            disponible; la traducción usa el asistente de IA si está activado.</p
        >
        <div class="flex flex-wrap items-end gap-2">
            <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                >Al importar<select class="field min-w-0" v-model="mode" :disabled="blocked"
                    ><option value="append">Añadir a la pista</option
                    ><option value="replace">Reemplazar la pista</option></select
                ></label
            >
            <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted flex-1"
                >Archivo SRT o VTT<input
                    class="field min-w-0 max-w-full"
                    type="file"
                    accept=".srt,.vtt"
                    aria-label="Importar subtítulos"
                    :disabled="blocked"
                    @change="importFile"
            /></label>
            <button type="button" class="btn-tool" :disabled="blocked || !cues.length" @click="exportFile('srt')"
                >Descargar SRT</button
            ><button type="button" class="btn-tool" :disabled="blocked || !cues.length" @click="exportFile('vtt')"
                >Descargar VTT</button
            >
        </div>
        <p v-if="error" role="alert" class="rounded-lg bg-danger-soft p-2 text-xs text-danger-ink">{{ error }}</p><p
            v-for="warning in warnings"
            :key="warning"
            role="status"
            class="text-xs text-warning-ink"
            >{{ warning }}</p
        >
        <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
            >Buscar subtítulos<input class="field min-w-0" v-model="query" type="search" aria-label="Buscar subtítulos"
        /></label>
        <div class="max-h-52 space-y-1 overflow-y-auto">
            <button
                v-for="cue in rows"
                :key="cue.id"
                type="button"
                :aria-label="`Editar subtítulo ${cue.id}`"
                :aria-pressed="selectedId === cue.id"
                :disabled="blocked"
                data-testid="caption-row"
                class="flex w-full min-w-0 gap-2 rounded-lg border p-2 text-left text-xs"
                :class="activeIds.has(cue.id) ? 'border-accent-fill bg-accent-soft' : 'border-border-subtle'"
                @click="selectedId = cue.id"
            >
                <span class="shrink-0 text-[10px] text-foreground-subtle"
                    >{{ cue.start.toFixed(3) }}–{{ cue.end.toFixed(3) }}</span
                ><span class="min-w-0 truncate">{{ cue.text }}</span
                ><span v-if="activeIds.has(cue.id)" class="sr-only">Activo</span> </button
            ><p v-if="!rows.length" class="text-xs text-foreground-subtle">No hay subtítulos para mostrar.</p>
        </div>
        <ClientPagination
            v-if="lastPage > 1"
            label="Páginas de subtítulos"
            :page="page"
            :last-page="lastPage"
            @change="page = $event"
        />
        <div v-if="selected" class="space-y-2 rounded-xl bg-accent-soft/50 p-3">
            <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                >Texto del subtítulo<textarea
                    class="field min-w-0"
                    :value="selected.text"
                    aria-label="Texto del subtítulo"
                    rows="3"
                    :disabled="blocked"
                    @change="patchCue({ text: $event.target.value })"
                />
            </label>
            <div class="grid grid-cols-2 gap-2"
                ><label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Inicio del subtítulo<input
                        class="field min-w-0"
                        type="number"
                        min="0"
                        :max="duration"
                        step="0.001"
                        :value="selected.start"
                        :disabled="blocked"
                        @change="patchCue({ start: Number($event.target.value) })" /></label
                ><label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Fin del subtítulo<input
                        class="field min-w-0"
                        type="number"
                        min="0"
                        :max="duration"
                        step="0.001"
                        :value="selected.end"
                        :disabled="blocked"
                        @change="patchCue({ end: Number($event.target.value) })" /></label
            ></div>
            <div class="flex flex-wrap gap-2"
                ><button type="button" class="btn-tool" :disabled="blocked" @click="emit('seek', selected.start)"
                    >Ir al subtítulo</button
                ><button
                    type="button"
                    class="btn-tool-danger"
                    :disabled="blocked"
                    @click="apply({ action: 'delete', ids: [selected.id] })"
                    >Eliminar subtítulo</button
                ></div
            >
        </div>
        <div class="flex flex-wrap items-end gap-2"
            ><label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                >Desplazar toda la pista (segundos)<input
                    class="field min-w-0"
                    v-model.number="offset"
                    type="number"
                    step="0.001"
                    :disabled="blocked" /></label
            ><button
                type="button"
                class="btn-tool"
                :disabled="blocked || !cues.length"
                @click="apply({ action: 'offset', seconds: offset })"
                >Aplicar desplazamiento</button
            ></div
        >
        <details
            class="rounded-lg border border-border-subtle p-2"
            data-testid="captions-translate"
            @toggle="$event.target.open && loadAiStatus()"
            ><summary class="cursor-pointer text-xs font-medium">Traducir subtítulos con IA</summary>
            <div class="mt-3 space-y-2">
                <AiNotConfigured v-if="aiText && !aiText.enabled" data-testid="captions-translate-unconfigured" />
                <template v-else-if="aiText">
                    <p class="text-[11px] leading-relaxed text-foreground-subtle"
                        >Al pulsar «Traducir con IA», el texto de los subtítulos se envía al asistente (sin correos,
                        teléfonos ni enlaces, que se sustituyen por marcadores y se restauran después) y consume tu
                        cuota diaria. Revisa la propuesta antes de aplicarla.</p
                    >
                    <div class="flex flex-wrap items-end gap-2"
                        ><label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted flex-1"
                            >Idioma de destino<input
                                class="field min-w-0"
                                v-model="language"
                                list="caption-languages"
                                maxlength="40"
                                :disabled="blocked || translating"
                                aria-label="Idioma de destino" /></label
                        ><datalist id="caption-languages"
                            ><option v-for="item in LANGUAGES" :key="item" :value="item" /></datalist
                        ><button
                            type="button"
                            class="btn btn-secondary"
                            :disabled="blocked || translating || !canTranslate || language.trim().length < 2"
                            @click="translate"
                            >{{ translating ? 'Traduciendo…' : 'Traducir con IA' }}</button
                        ></div
                    >
                    <p
                        v-if="translateError"
                        role="alert"
                        class="rounded-lg bg-danger-soft p-2 text-xs text-danger-ink"
                        >{{ translateError }}</p
                    >
                    <div v-if="proposal" class="space-y-2" data-testid="captions-translation">
                        <p class="text-xs font-medium"
                            >Propuesta en {{ proposal.language }} ({{ proposal.cues.length }} subtítulos)</p
                        >
                        <ul
                            class="max-h-48 space-y-1 overflow-y-auto text-xs"
                            aria-label="Propuesta de traducción, todos los subtítulos"
                            tabindex="0"
                            ><li
                                v-for="cue in proposal.cues"
                                :key="cue.id"
                                class="rounded-lg border border-border-subtle p-2"
                                >{{ cue.text }}</li
                            ></ul
                        >
                        <div class="flex flex-wrap gap-2"
                            ><button
                                type="button"
                                class="btn btn-secondary"
                                :disabled="blocked"
                                @click="applyTranslation"
                                >Aplicar traducción (reemplaza los textos)</button
                            ><button type="button" class="btn btn-secondary" @click="exportTranslation('srt')"
                                >Descargar SRT traducido</button
                            ><button type="button" class="btn btn-secondary" @click="exportTranslation('vtt')"
                                >Descargar VTT traducido</button
                            ><button type="button" class="btn btn-secondary" @click="proposal = null"
                                >Descartar</button
                            ></div
                        >
                    </div>
                </template>
                <p v-else class="text-xs text-foreground-subtle">Consultando el asistente…</p>
            </div>
        </details>
        <details v-if="captions" class="rounded-lg border border-border-subtle p-2"
            ><summary class="cursor-pointer text-xs font-medium">Estilo de subtítulos</summary>
            <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3">
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted col-span-2"
                    >Fuente de subtítulos<select
                        class="field min-w-0"
                        :value="style.font_id ? `id:${style.font_id}` : style.fontFamily ?? 'Arial'"
                        :disabled="blocked"
                        @change="chooseFont($event.target.value)"
                        ><optgroup v-for="group in fontGroups" :key="group.label" :label="group.label">
                            <option
                                v-for="family in group.families"
                                :key="family"
                                :value="family"
                                >{{ family }}</option
                            > </optgroup
                        ><optgroup v-if="fontChoices.length" label="Archivos de esta marca">
                            <option v-for="font in fontChoices" :key="font.id" :value="`id:${font.id}`"
                                >{{ font.name }} ? {{ font.family }}</option
                            >
                        </optgroup></select
                    ></label
                >
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Tamaño<input
                        class="field min-w-0"
                        type="number"
                        min="1"
                        max="1000"
                        :value="style.fontSize ?? 32"
                        :disabled="blocked"
                        @change="patchStyle('fontSize', Number($event.target.value))"
                /></label>
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Color<input
                        class="field min-w-0"
                        type="color"
                        :value="style.fill ?? STUDIO_DOCUMENT_COLORS.white"
                        :disabled="blocked"
                        @change="patchStyle('fill', $event.target.value)"
                /></label>
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Contorno<input
                        class="field min-w-0"
                        type="color"
                        :value="style.stroke ?? STUDIO_DOCUMENT_COLORS.black"
                        :disabled="blocked"
                        @change="patchStyle('stroke', $event.target.value)"
                /></label>
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Grosor<input
                        class="field min-w-0"
                        type="number"
                        min="0"
                        max="20"
                        step="0.5"
                        :value="style.strokeWidth ?? 2"
                        :disabled="blocked"
                        @change="patchStyle('strokeWidth', Number($event.target.value))"
                /></label>
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Posición<select
                        class="field min-w-0"
                        :value="style.position ?? 'bottom'"
                        :disabled="blocked"
                        @change="patchStyle('position', $event.target.value)"
                        ><option value="top">Arriba</option
                        ><option value="center">Centro</option
                        ><option value="bottom">Abajo</option></select
                    ></label
                >
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Alineación<select
                        class="field min-w-0"
                        :value="style.textAlign ?? 'center'"
                        :disabled="blocked"
                        @change="patchStyle('textAlign', $event.target.value)"
                        ><option value="left">Izquierda</option
                        ><option value="center">Centro</option
                        ><option value="right">Derecha</option></select
                    ></label
                >
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Margen seguro<input
                        class="field min-w-0"
                        type="number"
                        min="0"
                        max="0.25"
                        step="0.01"
                        :value="style.margin ?? 0.05"
                        :disabled="blocked"
                        @change="patchStyle('margin', Number($event.target.value))"
                /></label>
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Fondo<input
                        class="field min-w-0"
                        type="color"
                        :value="style.background ?? STUDIO_DOCUMENT_COLORS.black"
                        :disabled="blocked"
                        @change="patchStyle('background', $event.target.value)"
                /></label>
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Peso<select
                        class="field min-w-0"
                        :value="style.fontWeight ?? 400"
                        :disabled="blocked"
                        @change="patchStyle('fontWeight', Number($event.target.value))"
                        ><option
                            v-for="weight in weightChoices"
                            :key="weight"
                            :value="weight"
                            >{{ weight }}</option
                        ></select
                    ></label
                >
                <label class="flex min-w-0 flex-col gap-1 text-xs text-foreground-muted"
                    >Estilo<select
                        class="field min-w-0"
                        :value="style.fontStyle ?? 'normal'"
                        :disabled="blocked"
                        @change="patchStyle('fontStyle', $event.target.value)"
                        ><option value="normal">Normal</option
                        ><option value="italic">Cursiva</option></select
                    ></label
                >
            </div>
        </details>
    </section>
</template>
