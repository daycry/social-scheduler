<script setup>
import { uploadBrandImage } from './brandImageUpload.js';
import { nextTick, ref } from 'vue';
import MediaLibraryPicker from '@/Components/Composer/MediaLibraryPicker.vue';
import { fieldErrorDetails, uploadMedia } from '@/lib/http';
import { attachStudioAsset, studioRequest } from '@/Studio/api';

const props = defineProps({
    brandId: { type: String, required: true },
    mimes: { type: Array, required: true },
    filterAsset: { type: Function, required: true },
    selectedIds: { type: Array, required: true },
    maxBytes: Number,
    maxPixels: Number,
    limitHint: String,
    uploadDisabled: Boolean,
    chooseDisabled: Boolean,
});
const emit = defineEmits(['select', 'busy']);
const open = ref(false);
const opener = ref(null);
const status = ref('');
const error = ref('');

function choose(asset) {
    open.value = false;
    error.value = '';
    emit('select', asset);
    status.value = 'Imagen seleccionada: ' + asset.name;
}

async function upload(event) {
    const input = event.target;
    const file = input.files[0];
    input.value = '';
    if (!file) return;
    status.value = '';
    error.value = '';
    emit('busy', true);
    try {
        choose(await uploadBrandImage({
            ...props, file,
            upload: (selected, onInitiated) => uploadMedia(selected, {
                onInitiated, errorDetails: fieldErrorDetails, onStatus: message => { status.value = message; },
            }),
            remove: id => studioRequest('DELETE', route('media.destroy', id)),
            attach: id => {
                status.value = 'Añadiendo la imagen a Recursos…';
                return attachStudioAsset(props.brandId, id);
            },
        }));
    } catch (failure) {
        status.value = '';
        error.value = failure.message;
    } finally {
        emit('busy', false);
        await nextTick();
        if (input.isConnected && document.activeElement === document.body) input.focus();
    }
}
</script>

<template>
    <div class="space-y-2">
        <div class="flex flex-wrap gap-2">
            <label
                class="btn-secondary relative cursor-pointer focus-within:ring-2"
                :class="{ 'opacity-50': uploadDisabled }"
            >
                Subir imagen
                <input
                    type="file"
                    class="sr-only"
                    :accept="mimes.join(',')"
                    :disabled="uploadDisabled"
                    @change="upload"
                />
            </label>
            <button ref="opener" type="button" class="btn-secondary" :disabled="chooseDisabled" @click="open = true"
                >Elegir de Recursos</button
            >
        </div>
        <p v-if="status" role="status" class="break-words text-sm text-foreground-muted">{{ status }}</p>
        <p v-if="error" role="alert" class="break-words text-sm text-danger">{{ error }}</p>
        <MediaLibraryPicker
            v-if="open"
            :brand-id="brandId"
            :selected-ids="selectedIds"
            :filter-asset="filterAsset"
            :return-focus-to="opener"
            empty-message="No hay imágenes disponibles para esta selección."
            @select="choose"
            @close="open = false"
        />
    </div>
</template>
