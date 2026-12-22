<script setup>
import { studioFontGroups, studioFontWeightChoices, studioFontWeightStyle } from '@/Studio/fonts';
import ClientPagination from '@/Components/ClientPagination.vue';
import FormField from '@/Components/FormField.vue';
import { onTabsKeydown, useTabs } from '@/Composables/useTabs';
import { computed, nextTick, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import DialogShell from '@/Components/DialogShell.vue';
import { CHART_TEXT_LIMIT, normalizeChartSpec } from '@/Studio/chart-spec';
import { blankDocument, newElement, STUDIO_CHART_COLOR_EXAMPLES } from '@/Studio/document';
import { renderStudioPage } from '@/Studio/canvas';
import * as tableCore from '@/Studio/dataset-table';
const props = defineProps({ modelValue: Boolean, brandId: String, chart: Object, source: Object, chartResources: Object, fonts: { type: Array, default: () => [] }, kit: Object, relatedDialogLoading: Boolean, relatedDialogError: String });
const emit = defineEmits(['update:modelValue', 'apply', 'choose-data']);
const draft = ref(null), tab = ref('data'), error = ref(''), previewUrl = ref(''), previewBusy = ref(false), resolvedKey = ref(''), warnings = ref([]);
const previewFieldError = shallowRef(null);
const { tabProps, panelProps } = useTabs(tab);
const textLimitId = panelProps('style').id + '-text-limit';
/** @type {import('vue').Ref<HTMLElement|null>} */
const dataPanel = ref(null);
/** @type {import('vue').Ref<HTMLElement|null>} */
const stylePanel = ref(null);
const fieldNames = new Map([
    ...['title', 'subtitle', 'source', 'x_title', 'y_title', 'fontSize', 'fontWeight', 'fontStyle', 'text_color',
        'axis_color', 'grid_color', 'background', 'legend', 'show_grid', 'show_axis', 'category_labels',
        'legend_position', 'value_labels', 'label_position', 'category_label_limit'].map(field => ['chart.style.' + field, field]),
    ['chart.style.fontFamily', 'fontFamily'],
    ['chart.style.font_id', 'fontFamily'],
    ...['palette', 'domain', 'tick_count', 'band_gap', 'series_gap', 'kind'].map(field => ['chart.options.' + field, field]),
    ...['category_column', 'series_columns', 'precision'].map(field => ['chart.binding.' + field, field]),
]);
const dataFields = new Set(['kind', 'category_column', 'series_columns', 'precision']);
const dataTable = shallowRef(null), dataOpen = ref(false), dataPage = ref(0), dataBusy = ref(false);
let sequence = 0, controller = null, timer = null, scene = null, disposed = false;
let dataSequence = 0, dataController = null;
const copy = value => JSON.parse(JSON.stringify(value));
const kinds = [['column','Columnas'],['bar','Barras'],['column-grouped','Columnas agrupadas'],['bar-grouped','Barras agrupadas'],['column-stacked','Columnas apiladas'],['bar-stacked','Barras apiladas'],['column-proportional','Columnas proporcionales'],['bar-proportional','Barras proporcionales'],['column-multicolor','Columnas multicolor'],['bar-multicolor','Barras multicolor']];
const columns = computed(() => props.source?.columns ?? dataTable.value?.columns.map((c,i) => ({...c,numeric:dataTable.value.rows.every(r => r.values[i] === null || tableCore.cellType(r.values[i]) === 'number')})) ?? []);
const numericColumns = computed(() => columns.value.filter(c => c.numeric));
const columnsKnown = computed(() => !!props.source || !!dataTable.value);
const missingCategory = computed(() => columnsKnown.value && !!draft.value && !columns.value.some(c => c.id === draft.value.binding.category_column));
const unavailableSeries = computed(() => columnsKnown.value ? draft.value?.binding.series_columns.filter(id => !numericColumns.value.some(c => c.id === id)) ?? [] : []);
const configuration = computed(() => { try {
 const spec = normalizeChartSpec(copy(draft.value));
 if (missingCategory.value) return { spec:null, error:'La categoría seleccionada no está disponible en esta revisión. Elige otra columna.', field: 'category_column' };
 if (unavailableSeries.value.length) return { spec:null, error:'Hay series no disponibles en esta revisión. Retíralas o sustitúyelas por columnas numéricas.', field: 'series_columns' };
 return { spec, error: '', field: null };
 } catch(e) { return { spec:null, error:e.message, field: fieldNames.get(e.field) ?? null }; } });
const fieldIssue = computed(() => configuration.value.field ? configuration.value : previewFieldError.value);
const errorTab = computed(() => fieldIssue.value && (dataFields.has(fieldIssue.value.field) ? 'data' : 'style'));
const footerError = computed(() => {
    if (error.value && error.value !== configuration.value.error) return error.value;
    if (fieldIssue.value) return tab.value === errorTab.value ? '' : fieldIssue.value.error;
    return configuration.value.error;
});
function fieldError(field) {
    return tab.value === errorTab.value && fieldIssue.value?.field === field ? fieldIssue.value.error : '';
}
async function focusFieldError() {
    if (!errorTab.value) return;
    tab.value = errorTab.value;
    await nextTick();
    const panel = tab.value === 'data' ? dataPanel.value : stylePanel.value;
    /** @type {HTMLElement|null|undefined} */
    const target = panel?.querySelector('[aria-invalid="true"], [data-error-target="true"]');
    target?.focus();
}
const key = computed(() => configuration.value.spec ? JSON.stringify(configuration.value.spec) : '');
const canApply = computed(() => !!key.value && key.value === resolvedKey.value && !previewBusy.value && !error.value && !previewFieldError.value);
const fontValue = computed(() => draft.value?.style.font_id ? `font:${draft.value.style.font_id}` : `local:${draft.value?.style.fontFamily}`);
const fontChoices = computed(() => props.fonts.filter(font => font.status === 'ready' && (!font.archived_at || font.id === draft.value?.style.font_id)));
const fontGroups = computed(() => studioFontGroups(fontChoices.value.filter(font => !font.archived_at).map(font => font.family), draft.value?.style.fontFamily));
const weightChoices = computed(() => studioFontWeightChoices(draft.value?.style.fontFamily, draft.value?.style.fontWeight));
const paletteText = computed({get:()=>draft.value?.options.palette.join(', ') ?? '',set:value=>{draft.value.options.palette=value.split(',').map(c=>c.trim());}});
function warningLabel(warning) {
 const labels = {
  TEXT_FITTED: 'El texto se ha ajustado al espacio disponible.',
  CATEGORY_LABEL_SHORTENED: 'Algunas etiquetas se han acortado. Los datos originales siguen completos en la tabla.',
  CATEGORY_LABELS_SAMPLED: 'Se muestra una selección de etiquetas para facilitar la lectura. La tabla conserva todas las categorías.',
  LEGEND_SUMMARIZED: 'La leyenda se ha resumido por espacio. Consulta la tabla para ver todas las categorías o series.',
  ZERO_TOTAL: 'Una categoría tiene un total de cero; no puede mostrar proporciones.',
  APPROXIMATE_COORDINATE: 'Se han aproximado algunos números para dibujarlos. La tabla conserva los valores originales.',
  UNDERFLOW_COORDINATE: 'Algunos valores son demasiado pequeños para representarlos con precisión. La tabla conserva sus valores originales.',
  ZERO_SIZE_BAR: 'Algunos valores son demasiado pequeños para mostrar una barra visible. Consulta sus valores originales en la tabla.',
  ZERO_VALUE_LABEL_ANCHORED: 'Los valores cero se muestran junto al eje porque no tienen área visible.',
  VALUE_LABELS_CROWDED: 'Hay poco espacio para las etiquetas. Reduce las series o el tamaño del texto, o prueba otra posición.',
 };
 return labels[warning?.code] ?? 'Hay un aviso sobre la representación del gráfico. Consulta los datos originales en la tabla.';
}
function chooseFont(value) {
 if (value.startsWith('font:')) { const font=props.fonts.find(f=>f.id===value.slice(5)); if (!font) return;
 Object.assign(draft.value.style,{font_id:font.id,fontFamily:font.family,fontStyle:font.style==='italic'?'italic':'normal',fontWeight:Math.round(font.weight/100)*100});
 } else {delete draft.value.style.font_id;draft.value.style.fontFamily=value.slice(6);}
}
function chooseWeight(value) {
    draft.value.style = studioFontWeightStyle(draft.value.style, props.fonts, Number(value));
}
function invalidate() {sequence++;controller?.abort();clearTimeout(timer);resolvedKey.value='';previewBusy.value=false;previewFieldError.value=null;}
function invalidateData() {dataSequence++;dataController?.abort();dataController=null;dataBusy.value=false;}
function disposeScene() {const old=scene;scene=null;if(old) Promise.resolve(old.dispose()).catch(()=>{});}
function close() {invalidate();invalidateData();disposeScene();previewUrl.value='';dataTable.value=null;emit('update:modelValue',false);}
function apply() {if(canApply.value) {emit('apply',copy(configuration.value.spec));close();}}
function chooseData() {
 const snapshot = JSON.stringify(draft.value);
 emit('choose-data', JSON.parse(snapshot), () => JSON.stringify(draft.value) === snapshot);
}
function toggleSeries(id, checked) {const values=draft.value.binding.series_columns;draft.value.binding.series_columns=checked ? [...values,id] : values.filter(value=>value!==id);}
async function viewData() {
 invalidateData();const ticket=dataSequence, resources=props.chartResources, reference=copy(draft.value.binding.dataset);dataController=new AbortController();const signal=dataController.signal;dataBusy.value=true;error.value='';
 try {const snapshot=await resources.resolve(reference,{signal});const current=draft.value?.binding.dataset;if(disposed||signal.aborted||!props.modelValue||ticket!==dataSequence||resources!==props.chartResources||reference.id!==current?.id||reference.revision!==current?.revision||reference.sha256!==current?.sha256)return;dataTable.value=snapshot.table;dataOpen.value=true;dataPage.value=0;}
 catch(e){if(ticket===dataSequence && e.name!=='AbortError')error.value=e.message;}finally{if(ticket===dataSequence){dataBusy.value=false;dataController=null;}}
}
const displayedColumns = computed(() => {const ids=[draft.value?.binding.category_column,...(draft.value?.binding.series_columns??[])];return ids.map(id=>({id,label:dataTable.value?.columns.find(c=>c.id===id)?.label??id,index:dataTable.value?.columns.findIndex(c=>c.id===id)}));});
const displayedRows = computed(() => dataTable.value?.rows.slice(dataPage.value*50,(dataPage.value+1)*50)??[]);
function cellLabel(cell) {if(cell===null)return 'Vacío (null)'; const type=tableCore.cellType(cell);return `${type==='number'?'Número':'Texto'}: ${cell===''?'""':tableCore.cellText(cell)}`;}
async function refreshPreview() {
 invalidate(); const ticket=sequence;controller=new AbortController();const signal=controller.signal;
 error.value=configuration.value.error; if(!configuration.value.spec || !props.modelValue || !props.chartResources)return;
 const spec=copy(configuration.value.spec), currentKey=key.value, resources=props.chartResources;
 previewBusy.value=true;let created;
 try {
 const document=blankDocument(800,500);document.pages[0].elements=[newElement('chart',{x:0,y:0,width:800,height:500,chart:spec})];
 created=await renderStudioPage(document,document.pages[0].id,[],props.fonts,{chartResources:resources,signal});
 if(disposed||signal.aborted||ticket!==sequence||resources!==props.chartResources||!props.modelValue){await created.dispose();return;}
 const url=created.canvas.toDataURL({format:'png',multiplier:1});
 const messages=created.canvas.getObjects().flatMap(object=>object.studioChartScene?.warnings??[]);
 disposeScene();scene=created;created=null;previewUrl.value=url;warnings.value=messages;resolvedKey.value=currentKey;
 }catch(e){
  if(created)await created.dispose();
  if(ticket===sequence&&!signal.aborted){
   const field=fieldNames.get(e.field);
   if(field)previewFieldError.value={field,error:e.message};
   else error.value=e.message;
  }
 }
 finally{if(ticket===sequence)previewBusy.value=false;}
}
watch(() => [props.modelValue,props.brandId,props.chart,props.source,props.chartResources],()=>{
 invalidate();invalidateData();disposeScene();dataTable.value=null;dataOpen.value=false;previewUrl.value='';warnings.value=[];error.value='';
 if(!props.modelValue)return;
 if(props.chart)draft.value=copy(normalizeChartSpec(copy(props.chart)));
 else if(props.source){const category=props.source.columns.find(c=>!c.numeric)??props.source.columns[0];const series=props.source.columns.find(c=>c.numeric&&c.id!==category?.id);
 if(!series){draft.value=null;error.value='No hay una columna numérica distinta de la categoría. Convierte una columna a Número en el editor de datos y guarda la revisión.';return;}
 draft.value=copy(normalizeChartSpec({binding:{dataset:copy(props.source.dataset),category_column:category.id,series_columns:[series.id],precision:'safe'}}));}
 else {draft.value=null;return;}
 tab.value='data';timer=setTimeout(refreshPreview,200);
},{immediate:true});
watch(draft,()=>{invalidate();error.value=configuration.value.error;timer=setTimeout(refreshPreview,200);},{deep:true});
watch(()=>props.fonts,()=>{invalidate();disposeScene();timer=setTimeout(refreshPreview,200);},{deep:true});
onBeforeUnmount(()=>{disposed=true;invalidate();invalidateData();disposeScene();dataTable.value=null;});
</script>
<template>
    <DialogShell :open="modelValue" title="Diseñar gráfico" size="lg" @close="close">
        <div class="space-y-5 min-w-0">
            <div
                v-if="draft"
                class="flex gap-2 rounded-xl bg-surface-hover p-1"
                role="tablist"
                aria-label="Pasos del gráfico"
                @keydown="onTabsKeydown"
                ><button type="button" class="btn-toggle flex-1 px-3" v-bind="tabProps('data')" @click="tab='data'"
                    >1 · Datos</button
                ><button type="button" class="btn-toggle flex-1 px-3" v-bind="tabProps('style')" @click="tab='style'"
                    >2 · Estilo</button
                ></div
            >
            <template v-if="draft">
                <section ref="dataPanel" v-show="tab==='data'" v-bind="panelProps('data')" class="flex flex-col gap-4">
                    <div class="rounded-xl border border-accent-border bg-accent-soft p-4"
                        ><p class="text-sm font-semibold"
                            >Tabla {{ draft.binding.dataset.id }} · Revisión
                            {{ draft.binding.dataset.revision }} fija</p
                        ><p class="mt-1 break-all font-mono text-[10px]">SHA-256 {{ draft.binding.dataset.sha256 }}</p
                        ><button
                            type="button"
                            class="btn-secondary px-3 text-xs mt-3 aria-busy:cursor-wait aria-busy:opacity-60"
                            :aria-busy="relatedDialogLoading || undefined"
                            @click="chooseData"
                            >Elegir otra revisión guardada</button
                        ><p
                            v-if="relatedDialogError"
                            class="mt-2 text-xs text-danger"
                            role="alert"
                            >{{ relatedDialogError }}</p
                        ><p class="mt-2 text-xs text-foreground-muted"
                            >La revisión sólo cambia al elegirla y aplicar el gráfico. Puedes deshacer ese cambio.</p
                        ></div
                    >
                    <button
                        type="button"
                        class="btn-secondary self-start px-3 text-xs"
                        :disabled="dataBusy"
                        @click="viewData"
                        >Ver datos del gráfico</button
                    >
                    <p v-if="!columns.length" class="text-sm text-foreground-muted"
                        >Abre «Ver datos del gráfico» para cargar las columnas de esta revisión histórica.</p
                    >
                    <FormField v-slot="{ control }" :error="fieldError('kind')"
                        ><label class="block text-sm font-medium"
                            >Tipo de gráfico<select
                                v-bind="control"
                                v-model="draft.options.kind"
                                class="field appearance-auto bg-none mt-1.5 block"
                                ><option
                                    v-for="[value,label] in kinds"
                                    :key="value"
                                    :value="value"
                                    >{{ label }}</option
                                ></select
                            ></label
                        ></FormField
                    >
                    <FormField v-slot="{ control }" :error="fieldError('category_column')"
                        ><label class="block text-sm font-medium"
                            >Categoría<select
                                v-bind="control"
                                v-model="draft.binding.category_column"
                                class="field appearance-auto bg-none mt-1.5 block"
                                ><option v-if="missingCategory" :value="draft.binding.category_column" disabled
                                    >{{ draft.binding.category_column }} · No disponible en esta revisión</option
                                ><option v-for="c in columns" :key="c.id" :value="c.id">{{ c.label }}</option></select
                            ></label
                        ></FormField
                    >
                    <p
                        v-if="missingCategory && !fieldError('category_column')"
                        role="status"
                        class="rounded-lg bg-warning-soft p-3 text-sm text-warning-ink"
                        >La categoría {{ draft.binding.category_column }} no está disponible en esta revisión. Elige su
                        nueva columna en el selector de categoría.</p
                    >
                    <section
                        v-if="unavailableSeries.length"
                        class="space-y-2 rounded-xl border border-warning-border bg-warning-soft p-3"
                        aria-label="Series que necesitan asignación"
                        ><p class="text-sm text-warning-ink"
                            >Estas columnas no están disponibles como series numéricas en esta revisión. Retíralas y
                            elige sus sustitutas entre las series de abajo. El estilo se conserva.</p
                        ><div
                            v-for="id in unavailableSeries"
                            :key="id"
                            class="flex flex-wrap items-center justify-between gap-2 text-sm"
                            ><span class="break-all">{{ id }} · No disponible como serie numérica</span
                            ><button
                                type="button"
                                class="btn-secondary px-3 text-xs"
                                :aria-label="`Retirar serie ${id}`"
                                @click="toggleSeries(id,false)"
                                >Retirar serie {{ id }}</button
                            ></div
                        ></section
                    >
                    <FormField v-slot="{ group }" :error="fieldError('series_columns')"
                        ><fieldset v-bind="group" class="rounded-xl border border-border p-3"
                            ><legend class="px-1 text-sm font-semibold">Series numéricas · entre 1 y 12</legend
                            ><label v-for="c in numericColumns" :key="c.id" class="flex gap-2 py-2 text-sm"
                                ><input
                                    type="checkbox"
                                    :checked="draft.binding.series_columns.includes(c.id)"
                                    :disabled="c.id===draft.binding.category_column && !draft.binding.series_columns.includes(c.id)"
                                    @change="toggleSeries(c.id,$event.target.checked)"
                                />{{ c.label }}</label
                            ><p v-if="!numericColumns.length" class="text-sm"
                                >Sin columnas numéricas: conviértelas a Número en el editor de datos y guarda una
                                revisión.</p
                            ></fieldset
                        ></FormField
                    >
                    <FormField v-slot="{ control }" :error="fieldError('precision')"
                        ><label class="block text-sm font-medium"
                            >Precisión<select
                                v-bind="control"
                                v-model="draft.binding.precision"
                                class="field appearance-auto bg-none mt-1.5 block"
                                ><option value="safe">Segura · rechazar pérdida de precisión</option
                                ><option value="approximate">Aproximada · acepto aproximar números</option></select
                            ></label
                        ></FormField
                    >
                </section>
                <section ref="stylePanel" v-show="tab==='style'" v-bind="panelProps('style')" class="space-y-4">
                    <fieldset class="grid min-w-0 gap-4 rounded-xl border border-border p-4"
                        ><legend class="px-1.5 text-sm font-semibold">Texto y tipografía</legend>
                        <p :id="textLimitId" class="text-xs text-foreground-subtle"
                            >Máximo {{ CHART_TEXT_LIMIT }} caracteres por campo.</p
                        >
                        <FormField
                            v-for="[field,label] in [['title','Título'],['subtitle','Subtítulo'],['source','Fuente de datos'],['x_title','Título del eje X'],['y_title','Título del eje Y']]"
                            :key="field"
                            v-slot="{ control }"
                            :error="fieldError(field)"
                            :described-by="textLimitId"
                            ><label class="block text-sm font-medium"
                                >{{label
                                }}<input
                                    v-bind="control"
                                    v-model="draft.style[field]"
                                    class="field mt-1.5 block" /></label
                        ></FormField>
                        <FormField v-slot="{ control }" :error="fieldError('fontFamily')"
                            ><label class="block text-sm font-medium"
                                >Tipografía<select
                                    v-bind="control"
                                    :value="fontValue"
                                    class="field appearance-auto bg-none mt-1.5 block"
                                    @change="chooseFont($event.target.value)"
                                    ><optgroup v-for="group in fontGroups" :key="group.label" :label="group.label"
                                        ><option
                                            v-for="family in group.families"
                                            :key="family"
                                            :value="`local:${family}`"
                                            >{{family}}</option
                                        ></optgroup
                                    ><optgroup v-if="fontChoices.length" label="Archivos de esta marca"
                                        ><option v-for="font in fontChoices" :key="font.id" :value="`font:${font.id}`"
                                            >{{font.name}} · {{font.family}}</option
                                        ></optgroup
                                    ></select
                                ></label
                            ></FormField
                        >
                        <FormField v-slot="{ control }" :error="fieldError('fontSize')">
                            <label class="block text-sm font-medium">
                                Tamaño de letra
                                <input
                                    v-model.number="draft.style.fontSize"
                                    v-bind="control"
                                    type="number"
                                    min="8"
                                    max="72"
                                    class="field mt-1.5 block"
                                />
                            </label>
                        </FormField>
                        <FormField v-slot="{ control }" :error="fieldError('fontWeight')"
                            ><label class="block text-sm font-medium"
                                >Peso<select
                                    v-bind="control"
                                    :value="draft.style.fontWeight"
                                    @change="chooseWeight($event.target.value)"
                                    class="field appearance-auto bg-none mt-1.5 block"
                                    ><option
                                        v-for="weight in weightChoices"
                                        :key="weight"
                                        :value="weight"
                                        >{{ weight }}</option
                                    ></select
                                ></label
                            ></FormField
                        ><FormField v-slot="{ control }" :error="fieldError('fontStyle')"
                            ><label class="block text-sm font-medium"
                                >Estilo<select
                                    v-bind="control"
                                    v-model="draft.style.fontStyle"
                                    class="field appearance-auto bg-none mt-1.5 block"
                                    ><option value="normal">Normal</option
                                    ><option value="italic">Cursiva</option></select
                                ></label
                            ></FormField
                        >
                    </fieldset>
                    <fieldset class="grid min-w-0 gap-4 rounded-xl border border-border p-4"
                        ><legend class="px-1.5 text-sm font-semibold">Colores</legend
                        ><FormField v-slot="{ control }" :error="fieldError('palette')"
                            ><label class="block text-sm font-medium"
                                >Paleta propia · hex separados por comas<input
                                    v-bind="control"
                                    v-model="paletteText"
                                    class="field font-mono"
                                    :placeholder="STUDIO_CHART_COLOR_EXAMPLES.palette" /></label></FormField
                        ><button
                            type="button"
                            class="btn-secondary px-3 text-xs"
                            :disabled="!kit?.palette?.length"
                            @click="draft.options.palette=[...kit.palette]"
                            >Usar paleta del kit</button
                        ><FormField
                            v-for="[field,label] in [['text_color','Color del texto'],['axis_color','Color de ejes'],['grid_color','Color de rejilla'],['background','Fondo']]"
                            :key="field"
                            v-slot="{ control }"
                            :error="fieldError(field)"
                            ><label class="block text-sm font-medium"
                                >{{label
                                }}<input
                                    v-bind="control"
                                    v-model="draft.style[field]"
                                    class="field font-mono"
                                    :placeholder="STUDIO_CHART_COLOR_EXAMPLES.background" /></label></FormField
                        ><p class="text-xs text-foreground-subtle"
                            >Se conserva la transparencia de los colores hexadecimales.</p
                        ></fieldset
                    >
                    <fieldset class="grid min-w-0 gap-4 rounded-xl border border-border p-4"
                        ><legend class="px-1.5 text-sm font-semibold">Ejes, leyenda y etiquetas</legend
                        ><FormField
                            v-for="[field,label] in [['legend','Mostrar leyenda'],['show_grid','Mostrar rejilla'],['show_axis','Mostrar ejes'],['category_labels','Mostrar categorías']]"
                            :key="field"
                            v-slot="{ control }"
                            :error="fieldError(field)"
                            ><label class="flex items-center gap-2 text-sm"
                                ><input v-bind="control" v-model="draft.style[field]" type="checkbox" />{{label}}</label
                            ></FormField
                        ><FormField v-slot="{ control }" :error="fieldError('legend_position')"
                            ><label class="block text-sm font-medium"
                                >Posición de leyenda<select
                                    v-bind="control"
                                    v-model="draft.style.legend_position"
                                    class="field appearance-auto bg-none mt-1.5 block"
                                    ><option value="bottom">Abajo</option
                                    ><option value="right">Derecha</option></select
                                ></label
                            ></FormField
                        ><FormField v-slot="{ control }" :error="fieldError('value_labels')"
                            ><label class="block text-sm font-medium"
                                >Etiquetas de valores<select
                                    v-bind="control"
                                    v-model="draft.style.value_labels"
                                    class="field appearance-auto bg-none mt-1.5 block"
                                    ><option value="none">Ocultas</option
                                    ><option value="raw">Valor original</option
                                    ><option value="percentage">Porcentaje · sólo proporcionales</option></select
                                ></label
                            ></FormField
                        ><FormField v-slot="{ control }" :error="fieldError('label_position')"
                            ><label class="block text-sm font-medium"
                                >Posición de etiquetas<select
                                    v-bind="control"
                                    v-model="draft.style.label_position"
                                    class="field appearance-auto bg-none mt-1.5 block"
                                    ><option value="outside">Fuera</option
                                    ><option value="inside">Dentro</option></select
                                ></label
                            ></FormField
                        >
                        <FormField v-slot="{ control }" :error="fieldError('category_label_limit')">
                            <label class="block text-sm font-medium">
                                Límite visual de categoría
                                <input
                                    v-model.number="draft.style.category_label_limit"
                                    v-bind="control"
                                    type="number"
                                    min="1"
                                    max="80"
                                    class="field mt-1.5 block"
                                />
                            </label>
                        </FormField>
                    </fieldset>
                    <fieldset class="grid min-w-0 gap-4 rounded-xl border border-border p-4">
                        <legend class="px-1.5 text-sm font-semibold">Rango y separación</legend>
                        <FormField v-slot="{ group }" :error="fieldError('domain')">
                            <fieldset v-bind="group" class="grid min-w-0 gap-4">
                                <legend class="sr-only">Dominio</legend>
                                <label
                                    v-for="[field,label] in [['domain_min','Mínimo del dominio'],['domain_max','Máximo del dominio']]"
                                    :key="field"
                                    class="block text-sm font-medium"
                                >
                                    {{label}} · vacío = automático
                                    <input
                                        :value="draft.options[field]"
                                        type="number"
                                        step="any"
                                        class="field mt-1.5 block"
                                        @input="draft.options[field]=$event.target.value===''?null:Number($event.target.value)"
                                    />
                                </label>
                            </fieldset>
                        </FormField>
                        <FormField v-slot="{ control }" :error="fieldError('tick_count')">
                            <label class="block text-sm font-medium">
                                Número de marcas del eje
                                <input
                                    v-model.number="draft.options.tick_count"
                                    v-bind="control"
                                    type="number"
                                    min="2"
                                    max="21"
                                    class="field mt-1.5 block"
                                />
                            </label>
                        </FormField>
                        <FormField
                            v-for="[field,label] in [['band_gap','Separación de categorías'],['series_gap','Separación de series']]"
                            :key="field"
                            v-slot="{ control }"
                            :error="fieldError(field)"
                        >
                            <label class="block text-sm font-medium">
                                {{label}}
                                <input
                                    v-model.number="draft.options[field]"
                                    v-bind="control"
                                    type="number"
                                    min="0"
                                    max="0.9"
                                    step="0.05"
                                    class="field mt-1.5 block"
                                />
                            </label>
                        </FormField>
                    </fieldset>
                </section>
                <section class="rounded-xl border border-border bg-canvas p-3" aria-label="Vista previa del gráfico"
                    ><p v-if="previewBusy" role="status" class="text-sm">Preparando vista previa…</p
                    ><img
                        v-if="previewUrl"
                        :src="previewUrl"
                        alt="Vista previa del gráfico con los datos guardados"
                        class="w-full rounded-lg"
                    /><p v-else class="py-8 text-center text-sm text-foreground-subtle"
                        >La vista previa aparecerá al validar los datos.</p
                    ><ul v-if="warnings.length" class="mt-2 space-y-1 text-xs text-warning-ink"
                        ><li v-for="(warning,index) in warnings" :key="index">{{warningLabel(warning)}}</li></ul
                    ></section
                >
                <section
                    v-if="dataOpen && dataTable"
                    class="space-y-3 bg-surface"
                    aria-label="Tabla accesible del gráfico"
                    ><h3 class="font-semibold">Datos originales de la revisión {{draft.binding.dataset.revision}}</h3
                    ><div
                        class="max-h-80 overflow-auto rounded-xl border"
                        role="region"
                        aria-label="Datos originales del gráfico"
                        tabindex="0"
                        ><table class="w-full text-left text-xs"
                            ><caption class="sr-only"
                                >Categorías y series seleccionadas, tipos y valores originales</caption
                            ><thead
                                ><tr
                                    ><th scope="col" class="p-2">Fila</th
                                    ><th
                                        v-for="c in displayedColumns"
                                        :key="c.id"
                                        scope="col"
                                        class="p-2"
                                        >{{c.label}}</th
                                    ></tr
                                ></thead
                            ><tbody
                                ><tr v-for="row in displayedRows" :key="row.id"
                                    ><th scope="row" class="p-2">{{row.id}}</th
                                    ><td
                                        v-for="c in displayedColumns"
                                        :key="c.id"
                                        class="p-2 whitespace-pre-wrap"
                                        >{{c.index < 0 ? 'Columna no disponible en esta revisión' : cellLabel(row.values[c.index])}}</td
                                    ></tr
                                ></tbody
                            ><tfoot v-if="dataTable.rows.length===0"
                                ><tr
                                    ><td :colspan="displayedColumns.length+1" class="p-2"
                                        >Esta revisión no contiene filas.</td
                                    ></tr
                                ></tfoot
                            ></table
                        ></div
                    ><ClientPagination
                        label="Páginas de datos del gráfico"
                        :page="dataPage + 1"
                        :last-page="Math.max(1, Math.ceil(dataTable.rows.length / 50))"
                        @change="dataPage = $event - 1"
                    >
                        · {{ dataTable.rows.length }} filas</ClientPagination
                    ></section
                >
            </template>
            <div v-if="footerError" class="space-y-2 rounded-xl bg-danger-soft p-3 text-sm text-danger-ink">
                <p role="alert">{{ footerError }}</p>
                <button
                    v-if="errorTab && tab !== errorTab"
                    type="button"
                    class="btn-secondary px-3 text-xs"
                    @click="focusFieldError"
                    >Ir al ajuste con error</button
                >
            </div>
            <footer class="sticky bottom-0 flex flex-wrap justify-end gap-2 border-t bg-surface py-3"
                ><button type="button" class="btn-secondary px-3 text-xs" @click="close">Cancelar</button
                ><button
                    type="button"
                    class="btn-primary transition-none disabled:opacity-40"
                    :disabled="!canApply"
                    @click="apply"
                    >{{chart?'Aplicar gráfico':'Insertar gráfico'}}</button
                ></footer
            >
        </div>
    </DialogShell>
</template>
