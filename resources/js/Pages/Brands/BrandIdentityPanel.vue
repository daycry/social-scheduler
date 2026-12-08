<script setup>
import { computed, ref, watch } from 'vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import StudioFontsDialog from '@/Components/Studio/StudioFontsDialog.vue';
import BrandImagePicker from './BrandImagePicker.vue';
import BrandWatermarkPreview from './BrandWatermarkPreview.vue';
import { studioRequest } from '@/Studio/api';
import { DEFAULT_BRAND_PALETTE } from '@/Studio/document';

const props = defineProps({
    brand: { type: Object, required: true },
    kit: { type: Object, required: true },
    fonts: { type: Array, default: () => [] },
    assets: { type: Array, default: () => [] },
    maxLogos: { type: Number, required: true },
    imageUploadMimes: { type: Array, required: true },
    watermarkLimits: { type: Object, required: true },
});
const busy = ref(false);
const error = ref('');
const message = ref('');
const paletteText = ref((props.kit?.palette ?? DEFAULT_BRAND_PALETTE).join(', '));
const fontsText = ref((props.kit?.fonts ?? ['Arial']).join(', '));
const fontsOpen = ref(false);
const localFonts = ref([...props.fonts]);
const selectedKitFonts = ref((props.kit?.font_ids ?? []).filter((id) => id !== null));
const kitFontChoices = computed(() => localFonts.value.filter(font => !font.archived_at || selectedKitFonts.value.includes(font.id)));
const selectedLogos = ref([...(props.kit?.logos ?? [])]);
const localAssets = ref([...props.assets]);
const logoLimitReached = computed(() => selectedLogos.value.length >= props.maxLogos);
const isImage = asset => asset.kind === 'image';
const logoAssets = computed(() => localAssets.value.filter(asset => isImage(asset) || selectedLogos.value.includes(asset.id)));
const WATERMARK_POSITIONS = [
    { value: 'top-left', label: 'Arriba a la izquierda' }, { value: 'top-right', label: 'Arriba a la derecha' },
    { value: 'bottom-left', label: 'Abajo a la izquierda' }, { value: 'bottom-right', label: 'Abajo a la derecha' }, { value: 'center', label: 'Centro' },
];
const watermark = ref({ enabled: false, logo_id: null, position: 'bottom-right', opacity: 70, size: 20, margin: 3, ...props.kit?.watermark });
function canUseWatermark(asset) {
    return isImage(asset) && props.watermarkLimits.mimes.includes(asset.mime) && asset.size <= props.watermarkLimits.max_bytes
        && asset.width * asset.height <= props.watermarkLimits.max_pixels
        && (!logoLimitReached.value || selectedLogos.value.includes(asset.id));
}
const watermarkLogos = computed(() => logoAssets.value.filter(asset => selectedLogos.value.includes(asset.id) && canUseWatermark(asset)));
const watermarkAsset = computed(() => watermarkLogos.value.find(asset => asset.id === watermark.value.logo_id));
watch(selectedLogos, logos => {
    if (watermark.value.logo_id && !logos.includes(watermark.value.logo_id)) {
        watermark.value.logo_id = null;
        watermark.value.enabled = false;
    }
    if (!watermarkLogos.value.length) watermark.value.enabled = false;
});
function selectImage(asset, forWatermark) {
    if (!selectedLogos.value.includes(asset.id)) {
        if (logoLimitReached.value) return;
        selectedLogos.value = [...selectedLogos.value, asset.id];
    }
    localAssets.value = [asset, ...localAssets.value.filter(item => item.id !== asset.id)];
    if (forWatermark) watermark.value.logo_id = asset.id;
    message.value = '';
    error.value = '';
}
const guidelines = ref(props.kit?.guidelines ?? '');
const voice = ref(props.kit?.voice ?? '');
const saveKit = async () => {
    if (busy.value) return;
    busy.value = true; error.value = ''; message.value = '';
    try {
        const families = fontsText.value.split(',').map(s => s.trim()).filter(Boolean);
        await studioRequest('PUT', route('studio.kit.update', props.brand.id), {
            palette: paletteText.value.split(',').map(s => s.trim()).filter(Boolean), fonts: families,
            font_ids: families.map(family => localFonts.value.find(font => font.family === family && selectedKitFonts.value.includes(font.id))?.id ?? null),
            logos: selectedLogos.value, guidelines: guidelines.value, voice: voice.value,
            watermark: { ...watermark.value, logo_id: selectedLogos.value.includes(watermark.value.logo_id) ? watermark.value.logo_id : null },
        });
        message.value = 'Identidad guardada.';
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
function updateFonts({ fonts = [], deletedIds = [] }) {
    const next = new Map(localFonts.value.map(font => [font.id, font]));
    fonts.forEach(font => next.set(font.id, font)); deletedIds.forEach(id => next.delete(id));
    localFonts.value = [...next.values()];
    selectedKitFonts.value = selectedKitFonts.value.filter(id => !deletedIds.includes(id));
}
function toggleKitFont(font, checked) {
    const familyIds = localFonts.value.filter(item => item.family === font.family).map(item => item.id);
    selectedKitFonts.value = selectedKitFonts.value.filter(id => !familyIds.includes(id));
    let families = fontsText.value.split(',').map(value => value.trim()).filter(Boolean);
    if (checked) { selectedKitFonts.value.push(font.id); if (!families.includes(font.family)) families.push(font.family); }
    else families = families.filter(family => family !== font.family);
    fontsText.value = families.join(', ');
}
</script>

<template>
    <section id="identidad-marca" aria-labelledby="identidad-marca-title" class="card max-w-4xl space-y-4 p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="identidad-marca-title" class="text-lg font-semibold text-foreground-strong">Identidad de marca</h2>
            <button type="button" class="btn-secondary" @click="fontsOpen = true">Tipografías de marca</button>
        </div>
        <form class="space-y-4" @submit.prevent="saveKit">
            <p class="text-sm text-foreground-subtle"
                >Los estilos pertenecen a {{ brand?.name }} y se aplican a los diseños de esta marca.</p
            >
            <fieldset class="min-w-0 space-y-4" :disabled="busy">
                <label class="block text-sm font-medium"
                    >Paleta de colores<input
                        v-model="paletteText"
                        class="field mt-1"
                        :placeholder="DEFAULT_BRAND_PALETTE.join(', ')"
                    /><span class="mt-1 block text-xs font-normal text-foreground-subtle"
                        >Colores hexadecimales separados por comas.</span
                    ></label
                >
                <div class="flex flex-wrap gap-2"
                    ><span
                        v-for="color in paletteText.split(',').map(s => s.trim()).filter(s => /^#[0-9a-f]{3,8}$/i.test(s))"
                        :key="color"
                        class="h-8 w-8 rounded-full border border-border"
                        :style="{ background: color }"
                /></div>
                <label class="block text-sm font-medium"
                    >Tipografías<input v-model="fontsText" aria-label="Tipografías" class="field mt-1" /><span
                        class="mt-1 block text-xs font-normal text-foreground-subtle"
                        >Familias locales separadas por comas. Selecciona debajo los archivos propios de esta
                        marca.</span
                    ></label
                >
                <fieldset class="space-y-2 rounded-xl border border-border p-3"
                    ><legend class="px-1 text-sm font-medium">Archivos tipográficos del kit</legend
                    ><label v-for="font in kitFontChoices" :key="font.id" class="flex min-w-0 items-start gap-2 text-sm"
                        ><input
                            type="checkbox"
                            class="mt-1"
                            :checked="selectedKitFonts.includes(font.id)"
                            :aria-label="`Incluir tipografía ${font.name} en la identidad`"
                            @change="toggleKitFont(font,$event.target.checked)"
                        /><span class="min-w-0 break-words"
                            >{{ font.name
                            }}<span class="block text-xs text-foreground-subtle"
                                >{{ font.family }} · {{ font.style }} ·
                                {{ font.weight
                                }}{{ font.archived_at ? ' · Archivada, ya vinculada' : '' }}</span
                            ></span
                        ></label
                    ><p v-if="!kitFontChoices.length" class="text-xs leading-relaxed text-foreground-subtle"
                        >Sube una tipografía desde Tipografías de marca para vincular el archivo a tu identidad.</p
                    ><p v-else class="text-xs leading-relaxed text-foreground-subtle"
                        >Un archivo por familia en la identidad; puedes elegir otras variantes en cada texto del
                        editor.</p
                    ></fieldset
                >
                <fieldset class="min-w-0 space-y-3 rounded-xl border border-border p-4" aria-label="Logotipos de marca">
                    <legend class="px-1 text-sm font-medium">Logotipos de marca</legend>
                    <p class="text-xs leading-relaxed text-foreground-subtle"
                        >Selecciona hasta {{ maxLogos }} imágenes de esta marca, en el orden en que quieras vincularlas
                        al kit. Los cambios se aplican al guardar la identidad.</p
                    >
                    <BrandImagePicker
                        :brand-id="brand.id"
                        :mimes="imageUploadMimes"
                        :selected-ids="selectedLogos"
                        :filter-asset="isImage"
                        :upload-disabled="logoLimitReached"
                        :choose-disabled="logoLimitReached"
                        limit-hint="Elige un formato de imagen admitido para la subida."
                        @busy="busy = $event"
                        @select="selectImage($event, false)"
                    />
                    <div
                        v-if="logoAssets.length"
                        class="grid max-h-64 grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-2"
                    >
                        <label
                            v-for="asset in logoAssets"
                            :key="asset.id"
                            class="flex min-w-0 cursor-pointer items-center gap-2 rounded-lg border border-border p-2"
                            :class="selectedLogos.includes(asset.id) ? 'border-accent-border bg-accent-soft' : ''"
                            ><input
                                v-model="selectedLogos"
                                type="checkbox"
                                :value="asset.id"
                                :aria-label="`Logo de marca ${asset.name}`"
                                :disabled="!selectedLogos.includes(asset.id) && logoLimitReached"
                            /><img
                                :src="asset.preview_url"
                                alt=""
                                class="h-10 w-10 shrink-0 rounded bg-surface object-contain"
                                loading="lazy"
                            /><span class="min-w-0 break-words text-xs"
                                >{{ asset.name
                                }}<span
                                    v-if="selectedLogos.includes(asset.id)"
                                    class="mt-1 block text-[10px] font-medium text-accent-strong"
                                    >Posición {{ selectedLogos.indexOf(asset.id) + 1 }}</span
                                ></span
                            ></label
                        >
                    </div>
                    <p v-else class="rounded-lg bg-canvas p-3 text-xs text-foreground-subtle"
                        >Todavía no hay imágenes para el kit de esta marca.</p
                    >
                    <p class="text-xs text-foreground-subtle"
                        >{{ selectedLogos.length }}/{{ maxLogos }} seleccionados</p
                    >
                </fieldset>
                <fieldset class="min-w-0 space-y-3 rounded-xl border border-border p-4">
                    <legend class="px-1 text-sm font-medium">Marca de agua</legend>
                    <BrandImagePicker
                        :brand-id="brand.id"
                        :mimes="watermarkLimits.mimes"
                        :selected-ids="watermark.logo_id ? [watermark.logo_id] : []"
                        :filter-asset="canUseWatermark"
                        :max-bytes="watermarkLimits.max_bytes"
                        :max-pixels="watermarkLimits.max_pixels"
                        :upload-disabled="logoLimitReached"
                        :limit-hint="`Elige un PNG, JPEG o WebP de hasta ${watermarkLimits.max_bytes / 1048576} MB y ${watermarkLimits.max_pixels / 1000000} megapíxeles.`"
                        @busy="busy = $event"
                        @select="selectImage($event, true)"
                    />
                    <p class="text-xs leading-relaxed text-foreground-subtle"
                        >Superpone un logotipo del kit en las exportaciones de imagen de esta marca (PNG, JPG y WebP;
                        las del diálogo Exportar pasan por el servidor mientras esté activa y la exportación en lote la
                        aplica siempre que lo esté). Se puede desactivar en cada exportación.</p
                    >
                    <label class="flex items-center gap-2 text-sm font-medium"
                        ><input v-model="watermark.enabled" type="checkbox" :disabled="!watermarkLogos.length" />Aplicar
                        marca de agua automáticamente</label
                    >
                    <p v-if="!watermarkLogos.length" class="rounded-lg bg-canvas p-3 text-xs text-foreground-subtle"
                        >Sube o elige una imagen para ver la marca de agua. La imagen también se incluirá entre los
                        {{ maxLogos }} logotipos del kit.</p
                    >
                    <div v-else class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="block min-w-0 text-sm font-medium"
                            >Logotipo<select
                                v-model="watermark.logo_id"
                                aria-label="Logotipo de la marca de agua"
                                class="field mt-1"
                                ><option :value="null">Elige un logotipo</option
                                ><option
                                    v-for="asset in watermarkLogos"
                                    :key="asset.id"
                                    :value="asset.id"
                                    >{{ asset.name }}</option
                                ></select
                            ></label
                        >
                        <label class="block min-w-0 text-sm font-medium"
                            >Posición<select
                                v-model="watermark.position"
                                aria-label="Posición de la marca de agua"
                                class="field mt-1"
                                ><option
                                    v-for="item in WATERMARK_POSITIONS"
                                    :key="item.value"
                                    :value="item.value"
                                    >{{ item.label }}</option
                                ></select
                            ></label
                        >
                        <label class="block min-w-0 text-sm font-medium"
                            >Opacidad ({{ watermark.opacity }} %)<input
                                v-model.number="watermark.opacity"
                                aria-label="Opacidad de la marca de agua"
                                class="mt-1 w-full"
                                type="range"
                                min="5"
                                max="100"
                                step="1"
                        /></label>
                        <label class="block min-w-0 text-sm font-medium"
                            >Tamaño ({{ watermark.size }} % del ancho)<input
                                v-model.number="watermark.size"
                                aria-label="Tamaño de la marca de agua"
                                class="mt-1 w-full"
                                type="range"
                                min="5"
                                max="50"
                                step="1"
                        /></label>
                        <label class="block min-w-0 text-sm font-medium"
                            >Margen ({{ watermark.margin }} %)<input
                                v-model.number="watermark.margin"
                                aria-label="Margen de la marca de agua"
                                class="mt-1 w-full"
                                type="range"
                                min="0"
                                max="20"
                                step="1"
                        /></label>
                    </div>
                    <BrandWatermarkPreview
                        v-if="watermarkAsset"
                        :key="watermarkAsset.id"
                        :asset="watermarkAsset"
                        :settings="watermark"
                    />
                </fieldset>
                <label class="block text-sm font-medium"
                    >Guía de estilo<textarea v-model="guidelines" class="field mt-1" rows="3" maxlength="10000" />
                </label>
                <label class="block text-sm font-medium"
                    >Voz de la marca<textarea v-model="voice" class="field mt-1" rows="2" maxlength="5000" />
                </label>
            </fieldset>
            <FlashBanner :error="error" :success="message" /><div class="flex justify-end"
                ><button type="submit" class="btn-primary" :disabled="busy">Guardar identidad</button></div
            >
        </form>
        <StudioFontsDialog v-model="fontsOpen" :brand-id="brand.id" @changed="updateFonts" />
    </section>
</template>
