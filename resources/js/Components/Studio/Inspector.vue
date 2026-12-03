<script setup>
import { computed } from 'vue';
import { MAX_SHADOWS, STUDIO_DOCUMENT_COLORS, STUDIO_MASK_ELEMENT_TYPES, STUDIO_PERSPECTIVE_ELEMENT_TYPES, addShadowLayer, removeShadowLayer, shadowLayers, withGradientType, withShadowLayer } from '@/Studio/document';
import { resolveStudioFont, studioFontGroups, studioFontWeightChoices } from '@/Studio/fonts';
const props = defineProps({ selection: { type: Array, default: () => [] }, kit: Object, fonts: { type: Array, default: () => [] }, imageBusy: Boolean, chartLoading: Boolean });
const emit = defineEmits(['patch', 'action', 'remove-background', 'edit-chart']);
const item = computed(() => props.selection[0]);
const patch = (key, value) => emit('patch', { [key]: value });
const numeric = (key, event) => { const value = Number(event.target.value); if (Number.isFinite(value) && event.target.value !== '') patch(key, value); };
const solid = computed(() => typeof item.value?.fill === 'string' ? item.value.fill : item.value?.fill?.stops?.[0]?.color ?? STUDIO_DOCUMENT_COLORS.element);
const gradient = (field, value) => {
    const existing = typeof item.value.fill === 'object' ? JSON.parse(JSON.stringify(item.value.fill)) : { type: 'linear', angle: 45, stops: [{ offset: 0, color: solid.value }, { offset: 1, color: STUDIO_DOCUMENT_COLORS.white }] };
    if (field === 'angle' || field === 'r') existing[field] = Number(value);
    else existing.stops[field === 'start' ? 0 : existing.stops.length - 1].color = value;
    patch('fill', existing);
};
const layers = computed(() => shadowLayers(item.value?.shadow));
const shadow = (index, key, value) => patch('shadow', withShadowLayer(item.value.shadow, index, { [key]: value }));
const filter = (key, value) => patch('filters', { ...item.value.filters, [key]: value });
const table = computed(() => item.value?.type === 'table' ? item.value.table : null);
const tableRows = computed(() => table.value?.rows.length ?? 0);
const tableCols = computed(() => table.value?.rows[0]?.length ?? 0);
const patchTable = change => patch('table', { ...item.value.table, ...change });
const editCell = (r, c, value) => patchTable({ rows: item.value.table.rows.map((row, i) => i === r ? row.map((cell, j) => j === c ? value : cell) : row) });
const addRow = () => tableRows.value < 30 && patchTable({ rows: [...item.value.table.rows, Array(tableCols.value).fill('')] });
const removeRow = () => tableRows.value > 1 && patchTable({ rows: item.value.table.rows.slice(0, -1) });
const addColumn = () => tableCols.value < 12 && patchTable({ rows: item.value.table.rows.map(row => [...row, '']) });
const removeColumn = () => tableCols.value > 1 && patchTable({ rows: item.value.table.rows.map(row => row.slice(0, -1)) });
const colors = computed(() => props.kit?.palette ?? []);
const activeFonts = computed(() => props.fonts.filter(font => font.status === 'ready' && !font.archived_at));
const brandFamilies = computed(() => [...new Set(activeFonts.value.map(font => font.family))].sort());
const fontChoices = computed(() => props.fonts.filter(font => font.status === 'ready' && (!font.archived_at || font.id === item.value?.font_id)));
const pinnedFont = computed(() => fontChoices.value.find(font => font.id === item.value?.font_id));
const family = computed(() => pinnedFont.value?.family ?? item.value?.fontFamily ?? 'Arial');
const fontGroups = computed(() => studioFontGroups(brandFamilies.value, family.value));
const fontValue = computed(() => pinnedFont.value ? `font:${pinnedFont.value.id}` : `${brandFamilies.value.includes(family.value) ? 'family' : 'local'}:${family.value}`);
const documentWeight = weight => Math.round(weight / 100) * 100;
const weightValue = computed(() => item.value?.fontWeight ?? (pinnedFont.value ? documentWeight(pinnedFont.value.weight) : 400));
const weightChoices = computed(() => {
    const weights = fontChoices.value.filter(font => font.family === family.value).map(font => documentWeight(font.weight));
    return weights.length ? [...new Set([...weights, weightValue.value])].sort((a, b) => a - b) : studioFontWeightChoices(family.value, weightValue.value);
});
function chooseFont(value) {
    if (value.startsWith('font:')) {
        const font = fontChoices.value.find(entry => entry.id === Number(value.slice(5)));
        if (font) emit('patch', { font_id: font.id, fontFamily: font.family, fontStyle: font.style, fontWeight: documentWeight(font.weight) });
        return;
    }
    const fontFamily = value.slice(value.indexOf(':') + 1);
    const font = resolveStudioFont({ fontFamily, fontWeight: weightValue.value, fontStyle: item.value?.fontStyle }, activeFonts.value);
    emit('patch', { font_id: null, fontFamily, fontWeight: font ? documentWeight(font.weight) : weightValue.value });
}
function chooseWeight(value) {
    const fontWeight = Number(value);
    if (!weightChoices.value.includes(fontWeight)) return;
    emit('patch', { fontWeight, font_id: null, ...(family.value === item.value?.fontFamily ? {} : { fontFamily: family.value }) });
}
function chooseMask(type) {
    const { width, height } = item.value;
    switch (type) {
        case 'none': patch('mask', null); break;
        case 'rounded_rect': patch('mask', { type, radius: Math.min(24, width / 2, height / 2) }); break;
        case 'path': patch('mask', { type, d: `M0 0 H${width} V${height} H0 Z` }); break;
        case 'star': patch('mask', { type, points: 5, innerRadius: 0.5 }); break;
        case 'polygon': patch('mask', { type, sides: 6 }); break;
        default: patch('mask', { type });
    }
}
const maskNumber = (key, event) => {
    if (event.target.value !== '' && event.target.validity.valid) {
        patch('mask', { ...item.value.mask, [key]: Number(event.target.value) });
    }
};
function patchPerspective(axis, value) {
    const angle = Number(value);
    if (value === '' || !Number.isFinite(angle) || angle < -60 || angle > 60) return;
    const perspective = { rotateX: 0, rotateY: 0, ...item.value.perspective, [axis]: angle };
    patch('perspective', perspective.rotateX || perspective.rotateY ? perspective : null);
}
</script>
<template>
    <section aria-label="Propiedades del elemento" class="space-y-5 text-xs">
        <h2
            class="text-sm font-semibold"
            >{{ selection.length > 1 ? `${selection.length} elementos seleccionados` : 'Propiedades' }}</h2
        >
        <p v-if="!item" class="rounded-xl border border-dashed border-border p-5 leading-relaxed text-foreground-subtle"
            >Selecciona un elemento en el lienzo o en Capas para editarlo.</p
        >
        <template v-else>
            <label class="block space-y-1 font-medium"
                >Nombre de la capa<input
                    class="field text-xs"
                    :value="item.name"
                    maxlength="255"
                    @change="patch('name', $event.target.value)"
            /></label>
            <p v-if="item.locked" class="rounded-lg bg-warning-soft p-3 text-warning-ink"
                >Este elemento está bloqueado.
                <button type="button" class="font-semibold underline" @click="patch('locked', false)"
                    >Desbloquear</button
                ></p
            >
            <fieldset :disabled="item.locked" class="space-y-5 disabled:opacity-50">
                <template v-if="item.type === 'text'">
                    <label class="block space-y-1 font-medium"
                        >Contenido del texto<textarea
                            class="field text-xs"
                            :value="item.text"
                            rows="4"
                            maxlength="10000"
                            @input="patch('text', $event.target.value)"
                        />
                    </label>
                    <label class="block space-y-1 font-medium"
                        >Tipografía del texto<select
                            class="field text-xs"
                            aria-label="Tipografía del texto"
                            :value="fontValue"
                            @change="chooseFont($event.target.value)"
                            ><optgroup v-for="group in fontGroups" :key="group.label" :label="group.label">
                                <option
                                    v-for="name in group.families"
                                    :key="name"
                                    :value="`${brandFamilies.includes(name) ? 'family' : 'local'}:${name}`"
                                    >{{ name }}</option
                                > </optgroup
                            ><optgroup v-if="fontChoices.length" label="Archivos de esta marca"
                                ><option v-for="font in fontChoices" :key="font.id" :value="`font:${font.id}`"
                                    >{{ font.name }} · {{ font.style }}
                                    {{ font.weight
                                    }}{{ font.archived_at ? ' · Archivada' : '' }}</option
                                ></optgroup
                            ></select
                        ></label
                    >
                    <p v-if="matchedFont" class="text-[10px] leading-relaxed text-accent-strong"
                        >Este texto utiliza un archivo tipográfico de la marca, también en sus exportaciones.</p
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label class="space-y-1"
                            >Tamaño de letra<input
                                type="number"
                                class="field text-xs"
                                :value="item.fontSize"
                                min="1"
                                max="1000"
                                @change="numeric('fontSize', $event)" /></label
                        ><label class="space-y-1"
                            >Alineación del texto<select
                                class="field text-xs"
                                :value="item.textAlign"
                                @change="patch('textAlign', $event.target.value)"
                                ><option value="left">Izquierda</option
                                ><option value="center">Centro</option
                                ><option value="right">Derecha</option
                                ><option value="justify">Justificado</option></select
                            ></label
                        ></div
                    >
                    <label class="block space-y-1 font-medium"
                        >Peso tipográfico<select
                            class="field text-xs"
                            :value="weightValue"
                            @change="chooseWeight($event.target.value)"
                        >
                            <option v-for="weight in weightChoices" :key="weight" :value="weight">{{ weight }}</option>
                        </select></label
                    >
                    <div class="flex gap-2"
                        ><button
                            type="button"
                            class="btn-toggle italic"
                            :aria-pressed="item.fontStyle === 'italic'"
                            @click="patch('fontStyle', item.fontStyle === 'italic' ? 'normal' : 'italic')"
                            >Cursiva</button
                        ><button
                            type="button"
                            class="btn-toggle underline"
                            :aria-pressed="item.underline"
                            @click="patch('underline', !item.underline)"
                            >Subrayado</button
                        ></div
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label class="space-y-1"
                            >Interlineado<input
                                class="field text-xs"
                                type="number"
                                min="0.5"
                                max="5"
                                step="0.1"
                                :value="item.lineHeight"
                                @change="numeric('lineHeight', $event)" /></label
                        ><label class="space-y-1"
                            >Espaciado<input
                                class="field text-xs"
                                type="number"
                                min="-200"
                                max="2000"
                                :value="item.charSpacing"
                                @change="numeric('charSpacing', $event)" /></label
                    ></div>
                </template>
                <section v-if="table" class="space-y-3 rounded-xl border border-border p-3" aria-label="Tabla">
                    <h3 class="font-semibold">Tabla · {{ tableRows }} filas × {{ tableCols }} columnas</h3>
                    <div class="max-h-64 overflow-auto"
                        ><table class="w-full border-collapse text-xs"
                            ><tbody
                                ><tr v-for="(row, r) in table.rows" :key="r"
                                    ><td v-for="(cell, c) in row" :key="c" class="p-0.5"
                                        ><input
                                            class="field w-full min-w-16 text-xs"
                                            :value="cell"
                                            maxlength="500"
                                            :aria-label="`Celda fila ${r + 1} columna ${c + 1}`"
                                            @change="editCell(r, c, $event.target.value)" /></td></tr></tbody></table
                    ></div>
                    <div class="grid grid-cols-2 gap-2"
                        ><button type="button" class="btn-tool" :disabled="tableRows >= 30" @click="addRow"
                            >Añadir fila</button
                        ><button type="button" class="btn-tool" :disabled="tableRows <= 1" @click="removeRow"
                            >Quitar fila</button
                        ><button type="button" class="btn-tool" :disabled="tableCols >= 12" @click="addColumn"
                            >Añadir columna</button
                        ><button type="button" class="btn-tool" :disabled="tableCols <= 1" @click="removeColumn"
                            >Quitar columna</button
                        ></div
                    >
                    <label class="flex items-center gap-2"
                        ><input
                            type="checkbox"
                            :checked="table.header"
                            @change="patchTable({ header: $event.target.checked })"
                        />Primera fila como encabezado</label
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label class="space-y-1"
                            >Tamaño de letra de la tabla<input
                                type="number"
                                class="field text-xs"
                                aria-label="Tamaño de letra de la tabla"
                                min="8"
                                max="200"
                                :value="table.fontSize"
                                @change="patchTable({ fontSize: Number($event.target.value) })" /></label
                        ><label class="space-y-1"
                            >Alineación de la tabla<select
                                class="field text-xs"
                                aria-label="Alineación de la tabla"
                                :value="table.align"
                                @change="patchTable({ align: $event.target.value })"
                                ><option value="left">Izquierda</option
                                ><option value="center">Centro</option
                                ><option value="right">Derecha</option></select
                            ></label
                        ></div
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label
                            >Color del encabezado<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="table.headerFill.slice(0,7)"
                                @input="patchTable({ headerFill: $event.target.value })" /></label
                        ><label
                            >Color del borde de la tabla<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="table.borderColor.slice(0,7)"
                                @input="patchTable({ borderColor: $event.target.value })" /></label
                    ></div>
                </section>
                <section
                    v-if="item.type === 'connector'"
                    class="space-y-3 rounded-xl border border-border p-3"
                    aria-label="Conector"
                >
                    <h3 class="font-semibold">Conector</h3>
                    <p
                        class="text-[10px] leading-relaxed text-foreground-subtle"
                        >{{ item.from && item.to ? 'Unido a dos elementos: sigue sus movimientos.' : 'Conector libre. Selecciona dos elementos y pulsa Añadir conector para unirlos.' }}</p
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label class="space-y-1"
                            >Trazado del conector<select
                                class="field text-xs"
                                aria-label="Trazado del conector"
                                :value="item.route"
                                @change="patch('route', $event.target.value)"
                                ><option value="straight">Recto</option
                                ><option value="elbow">En ángulo</option></select
                            ></label
                        ><label class="space-y-1"
                            >Flecha del conector<select
                                class="field text-xs"
                                aria-label="Flecha del conector"
                                :value="item.arrow"
                                @change="patch('arrow', $event.target.value)"
                                ><option value="none">Sin flecha</option
                                ><option value="end">Al final</option
                                ><option value="both">En ambos extremos</option></select
                            ></label
                        ></div
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label
                            >Color de la línea<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="(item.stroke || STUDIO_DOCUMENT_COLORS.element).slice(0,7)"
                                @input="patch('stroke',$event.target.value)" /></label
                        ><label
                            >Grosor de la línea<input
                                class="field mt-1 text-xs"
                                type="number"
                                min="1"
                                max="40"
                                :value="item.strokeWidth"
                                @change="numeric('strokeWidth',$event)" /></label
                    ></div>
                </section>
                <section
                    v-if="item.type === 'chart'"
                    class="space-y-2 rounded-xl border border-accent-border bg-accent-soft p-3"
                    ><h3 class="font-semibold">Gráfico con datos guardados</h3
                    ><p class="text-xs"
                        >Tabla {{ item.chart.binding.dataset.id }} · Revisión
                        {{ item.chart.binding.dataset.revision }} fija</p
                    ><p class="break-all font-mono text-[10px]">{{item.chart.binding.dataset.sha256}}</p
                    ><button
                        type="button"
                        class="btn-tool aria-busy:cursor-wait aria-busy:opacity-60"
                        :aria-busy="chartLoading || undefined"
                        @click="emit('edit-chart')"
                        >Editar configuración y datos del gráfico</button
                    ></section
                ><div class="grid grid-cols-2 gap-2"
                    ><label
                        v-for="field in [{key:'x',label:'Posición X'},{key:'y',label:'Posición Y'},{key:'width',label:'Ancho del elemento'},{key:'height',label:'Alto del elemento'},{key:'scaleX',label:'Escala horizontal'},{key:'scaleY',label:'Escala vertical'},{key:'rotation',label:'Rotación'}]"
                        :key="field.key"
                        class="space-y-1"
                        >{{ field.label
                        }}<input
                            class="field text-xs"
                            type="number"
                            step="any"
                            :value="Math.round(item[field.key] * 1000) / 1000"
                            @change="numeric(field.key, $event)" /></label
                    ><label class="space-y-1"
                        >Opacidad<input
                            class="field text-xs"
                            type="number"
                            min="0"
                            max="1"
                            step="0.05"
                            :value="item.opacity"
                            @change="numeric('opacity', $event)" /></label
                ></div>
                <template v-if="!['image','video','group','chart','table','connector'].includes(item.type)">
                    <label class="flex items-center justify-between gap-2 font-medium"
                        >Color de relleno<input
                            type="color"
                            class="h-8 w-10 rounded border border-border p-0.5"
                            :value="solid.slice(0,7)"
                            @input="patch('fill', $event.target.value)"
                    /></label>
                    <div class="flex flex-wrap gap-1.5"
                        ><button
                            v-for="color in colors"
                            :key="color"
                            type="button"
                            class="h-6 w-6 rounded-full border border-border"
                            :style="{ background: color }"
                            :aria-label="`Aplicar color ${color}`"
                            @click="patch('fill', color)"
                    /></div>
                    <label class="flex items-center gap-2"
                        ><input
                            type="checkbox"
                            :checked="typeof item.fill === 'object'"
                            @change="patch('fill', $event.target.checked ? {type:'linear',angle:45,stops:[{offset:0,color:solid},{offset:1,color:STUDIO_DOCUMENT_COLORS.white}]} : solid)"
                        />Degradado</label
                    >
                    <div v-if="typeof item.fill === 'object'" class="grid grid-cols-3 gap-2"
                        ><label
                            >Inicio<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="solid.slice(0,7)"
                                @input="gradient('start',$event.target.value)" /></label
                        ><label
                            >Final<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="item.fill.stops.at(-1).color.slice(0,7)"
                                @input="gradient('end',$event.target.value)" /></label
                        ><label v-if="item.fill.type === 'linear'"
                            >Ángulo<input
                                type="number"
                                class="field mt-1 text-xs"
                                min="-360"
                                max="360"
                                :value="item.fill.angle"
                                @change="gradient('angle',$event.target.value)" /></label
                        ><label v-else
                            >Radio<input
                                type="number"
                                class="field mt-1 text-xs"
                                min="0.01"
                                max="2"
                                step="0.05"
                                :value="item.fill.r"
                                @change="gradient('r',$event.target.value)" /></label
                        ><label class="col-span-3"
                            >Tipo de degradado<select
                                class="field mt-1 text-xs"
                                :value="item.fill.type"
                                @change="patch('fill', withGradientType(item.fill, $event.target.value))"
                                ><option value="linear">Lineal</option
                                ><option value="radial">Radial</option></select
                            ></label
                        ></div
                    >
                    <div class="grid grid-cols-2 gap-2"
                        ><label
                            >Color del borde<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="item.stroke || STUDIO_DOCUMENT_COLORS.black"
                                @input="patch('stroke',$event.target.value)" /></label
                        ><label
                            >Grosor del borde<input
                                class="field mt-1 text-xs"
                                type="number"
                                min="0"
                                max="1000"
                                :value="item.strokeWidth"
                                @change="numeric('strokeWidth',$event)" /></label
                    ></div>
                    <label v-if="item.type === 'rect'" class="block space-y-1"
                        >Esquinas redondeadas<input
                            type="number"
                            class="field text-xs"
                            min="0"
                            max="16000"
                            :value="item.radius"
                            @change="numeric('radius',$event)"
                    /></label>
                </template>
                <template v-if="['image','video'].includes(item.type)">
                    <h3 class="font-semibold">Recorte y filtros</h3
                    ><div class="grid grid-cols-2 gap-2"
                        ><label v-for="key in ['cropX','cropY']" :key="key"
                            >{{ key === 'cropX' ? 'Recorte X' : 'Recorte Y'
                            }}<input
                                type="number"
                                class="field mt-1 text-xs"
                                min="0"
                                max="32000"
                                :value="item[key]"
                                @change="numeric(key,$event)" /></label
                    ></div>
                    <label
                        v-for="field in [{key:'brightness',label:'Brillo'},{key:'contrast',label:'Contraste'},{key:'saturation',label:'Saturación'},{key:'blur',label:'Desenfoque'}]"
                        :key="field.key"
                        class="block space-y-2"
                        >{{ field.label
                        }}<input
                            type="range"
                            class="w-full accent-accent-fill"
                            :min="field.key === 'blur' ? 0 : -1"
                            max="1"
                            step="0.05"
                            :value="item.filters?.[field.key] ?? 0"
                            @change="filter(field.key,Number($event.target.value))"
                    /></label>
                    <div class="flex flex-wrap gap-3"
                        ><label
                            v-for="field in [{key:'grayscale',label:'Grises'},{key:'sepia',label:'Sepia'},{key:'invert',label:'Invertir'}]"
                            :key="field.key"
                            class="flex items-center gap-1.5"
                            ><input
                                type="checkbox"
                                :checked="item.filters?.[field.key]"
                                @change="filter(field.key,$event.target.checked)"
                            />{{ field.label }}</label
                        ></div
                    >
                </template>
                <template v-if="selection.every(layer => STUDIO_MASK_ELEMENT_TYPES.includes(layer.type))">
                    <div class="space-y-3 border-t border-border-subtle pt-4"
                        ><h3 class="font-semibold">Recorte con máscara</h3
                        ><label class="block space-y-1"
                            >{{ item.type === 'image' ? 'Máscara de imagen' : 'Máscara'
                            }}<select
                                class="field text-xs"
                                :aria-label="item.type === 'image' ? 'Máscara de imagen' : 'Máscara'"
                                :value="item.mask?.type ?? 'none'"
                                @change="chooseMask($event.target.value)"
                                ><option value="none">Sin máscara</option
                                ><option value="ellipse">Elipse</option
                                ><option value="rounded_rect">Rectángulo redondeado</option
                                ><option value="path">Trazado SVG</option
                                ><option value="star">Estrella</option
                                ><option value="polygon">Polígono</option
                                ><option value="heart">Corazón</option></select
                            ></label
                        ><label v-if="item.mask?.type === 'rounded_rect'" class="block space-y-1"
                            >Radio de la máscara<input
                                type="number"
                                class="field text-xs"
                                aria-label="Radio de la máscara"
                                min="0"
                                max="16000"
                                step="any"
                                :value="item.mask.radius"
                                @change="maskNumber('radius', $event)" /></label
                        ><label v-if="item.mask?.type === 'path'" class="block space-y-1"
                            >Datos del trazado SVG<textarea
                                class="field text-xs"
                                rows="3"
                                maxlength="20000"
                                :value="item.mask.d"
                                @change="patch('mask', { type: 'path', d: $event.target.value })"
                            /></label
                        ><label
                            v-if="item.mask?.type === 'star' || item.mask?.type === 'polygon'"
                            class="block space-y-1"
                            >{{ item.mask.type === 'star' ? 'Puntas' : 'Lados'
                            }}<input
                                type="number"
                                class="field text-xs"
                                min="3"
                                max="12"
                                :value="item.mask.points ?? item.mask.sides"
                                @change="maskNumber(item.mask.type === 'star' ? 'points' : 'sides', $event)" /></label
                        ><label v-if="item.mask?.type === 'star'" class="block space-y-1"
                            >Radio interior de la estrella<input
                                type="number"
                                class="field text-xs"
                                min="0.2"
                                max="0.9"
                                step="any"
                                :value="item.mask.innerRadius"
                                @change="maskNumber('innerRadius', $event)" /></label
                    ></div>
                </template>
                <div
                    v-if="selection.length === 1 && STUDIO_PERSPECTIVE_ELEMENT_TYPES.includes(item.type)"
                    class="space-y-2 border-t border-border-subtle pt-4"
                >
                    <h3 class="font-semibold">Perspectiva</h3>
                    <div class="grid grid-cols-2 gap-2">
                        <label v-for="axis in ['rotateX', 'rotateY']" :key="axis" class="space-y-1">
                            {{ axis === 'rotateX' ? 'Eje X (°)' : 'Eje Y (°)' }}
                            <input
                                type="number"
                                class="field text-xs"
                                min="-60"
                                max="60"
                                step="any"
                                :value="item.perspective?.[axis] ?? 0"
                                @change="patchPerspective(axis, $event.target.value)"
                            />
                        </label>
                    </div>
                </div>
                <template v-if="item.type === 'image'">
                    <button
                        type="button"
                        class="w-full rounded-lg border border-accent-border bg-accent-soft px-3 py-2 text-xs font-medium text-accent-strong hover:bg-accent-marker disabled:opacity-50"
                        :disabled="imageBusy"
                        @click="emit('remove-background', item.asset_id)"
                        >Quitar fondo de imagen seleccionada</button
                    ><p class="text-[10px] leading-relaxed text-foreground-subtle"
                        >Genera otra imagen para conservar el original y sus ajustes.</p
                    >
                </template>
                <template v-if="item.type === 'video'"
                    ><h3 class="font-semibold">Vídeo · vista de fotograma</h3
                    ><div class="grid grid-cols-2 gap-2"
                        ><label
                            >Inicio (segundos)<input
                                type="number"
                                class="field mt-1 text-xs"
                                min="0"
                                step="0.1"
                                :value="item.trimStart"
                                @change="numeric('trimStart',$event)" /></label
                        ><label
                            >Fin (segundos)<input
                                type="number"
                                class="field mt-1 text-xs"
                                min="0"
                                step="0.1"
                                :value="item.trimEnd"
                                @change="patch('trimEnd',$event.target.value === '' ? null : Number($event.target.value))" /></label></div
                    ><label class="block space-y-1"
                        >Volumen<input
                            type="range"
                            min="0"
                            max="1"
                            step="0.05"
                            class="w-full accent-accent-fill"
                            :value="item.volume"
                            @change="numeric('volume',$event)" /></label
                    ><label class="flex items-center gap-2"
                        ><input
                            type="checkbox"
                            :checked="item.muted"
                            @change="patch('muted',$event.target.checked)"
                        />Silenciar vídeo</label
                    ></template
                >
                <div class="border-t border-border-subtle pt-4"
                    ><label class="flex items-center gap-2"
                        ><input
                            type="checkbox"
                            :checked="!!item.shadow"
                            @change="patch('shadow',$event.target.checked ? {color:STUDIO_DOCUMENT_COLORS.shadow,blur:12,offsetX:0,offsetY:4} : null)"
                        />Sombra</label
                    ><fieldset v-for="(layer, index) in layers" :key="index" class="mt-3 grid grid-cols-2 gap-2"
                        ><legend
                            v-if="layers.length > 1"
                            class="col-span-2 flex items-center justify-between text-xs font-medium"
                            >Sombra
                            {{ index + 1
                            }}<button
                                type="button"
                                class="btn-tool"
                                :aria-label="`Quitar sombra ${index + 1}`"
                                @click="patch('shadow', removeShadowLayer(item.shadow, index))"
                                >Quitar</button
                            ></legend
                        ><label
                            >Color de sombra<input
                                type="color"
                                class="mt-1 h-8 w-full"
                                :value="layer.color.slice(0,7)"
                                @input="shadow(index,'color',$event.target.value + layer.color.slice(7))" /></label
                        ><label
                            v-for="field in [{key:'blur',label:'Difusión'},{key:'offsetX',label:'Desplazamiento X'},{key:'offsetY',label:'Desplazamiento Y'}]"
                            :key="field.key"
                            >{{ field.label
                            }}<input
                                class="field mt-1 text-xs"
                                type="number"
                                :value="layer[field.key]"
                                @change="shadow(index,field.key,Number($event.target.value))" /></label></fieldset
                    ><button
                        v-if="layers.length && layers.length < MAX_SHADOWS"
                        type="button"
                        class="btn-tool mt-3"
                        @click="patch('shadow', addShadowLayer(item.shadow))"
                        >Añadir sombra</button
                    ></div
                >
                <div class="flex gap-2"
                    ><button type="button" class="btn-tool" @click="emit('action','flip','x')"
                        >Voltear horizontal</button
                    ><button type="button" class="btn-tool" @click="emit('action','flip','y')"
                        >Voltear vertical</button
                    ></div
                >
                <div class="grid grid-cols-3 gap-2"
                    ><button
                        v-for="align in [{key:'left',label:'Izquierda'},{key:'center',label:'Centro'},{key:'right',label:'Derecha'},{key:'top',label:'Arriba'},{key:'middle',label:'Medio'},{key:'bottom',label:'Abajo'}]"
                        :key="align.key"
                        type="button"
                        class="btn-tool"
                        :aria-label="`Alinear ${align.label.toLowerCase()}`"
                        @click="emit('action','align',align.key)"
                        >{{ align.label }}</button
                    ></div
                >
            </fieldset>
        </template>
    </section>
</template>
