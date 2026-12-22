<script setup>
import { Link } from '@inertiajs/vue3';
import { onBeforeUnmount, ref, watch } from 'vue';
import { useComposerContext } from '@/Composables/useComposer';
import { useDeferredDialog } from '@/Composables/useDeferredDialog';
import { useMediaImports } from '@/Composables/useMediaImports';
import { focusEditedBlock } from '@/lib/form-errors';
import MediaImportSources from '@/Components/MediaImportSources.vue';
import MediaImportStatus from '@/Components/MediaImportStatus.vue';
import MediaUploader from '@/Components/MediaUploader.vue';
import AttachmentResourceStatus from '@/Components/Composer/AttachmentResourceStatus.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import OpenStudioImage from '@/Components/OpenStudioImage.vue';

defineProps({ studioOriginUrl: String, csrfToken: String });

const { brand, resourceLinks, form, editable, mediaById, move, removeMedia, onUploaded, uploadingFile, importingMedia, drivePicker, giphyEnabled } = useComposerContext();
const mediaList = ref(null);
// El foco sigue al archivo movido, también cuando llega a un extremo y su flecha se desactiva.
const moveMedia = (index, delta) => {
    move(index, delta);
    focusEditedBlock(mediaList.value, index + delta, delta);
};
const { linkAsset, announcement, announcementBrandId } = resourceLinks;
const filesOpen = ref(false);
const addButton = ref(null);

function closeSources() {
    filesOpen.value = false;
    addButton.value?.focus();
}

function registerUpload(asset, file) {
    onUploaded(asset, file);
    void linkAsset(brand.value.id, asset);
}

const library = useDeferredDialog(() => import('@/Components/Composer/MediaLibraryPicker.vue'));
const libraryButton = ref(null);
function addFromLibrary(chosen) {
    if (!editable.value) return;
    for (const asset of chosen) onUploaded({ ...asset, in_resources: true, preview_url: route('media.file', asset.id, false) }, null);
    library.close();
}

const imports = useMediaImports({ onReady: (asset) => registerUpload(asset, null) });
// La importación pendiente retiene el guardado y la salida: el post quedaría sin ese archivo.
watch(imports.busy, (value) => {
    importingMedia.value = value;
});
onBeforeUnmount(() => {
    importingMedia.value = false;
});
</script>

<template>
    <!-- Media -->
    <section class="card min-w-0 p-4">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <h2 id="media-title" tabindex="-1" class="font-medium text-foreground-strong">Imágenes y vídeos</h2>
            <Link v-if="studioOriginUrl" :href="studioOriginUrl" class="btn-secondary">Editar en el Estudio</Link>
        </div>
        <p v-if="!form.media.length" class="text-sm text-foreground-muted">Todavía no has añadido archivos.</p>
        <ul v-if="form.media.length" ref="mediaList" class="mb-3 space-y-1">
            <li
                v-for="(id, i) in form.media"
                :data-block-index="i"
                :key="id"
                class="flex flex-wrap items-center justify-between gap-2 rounded-sm border border-border px-2 py-1 text-sm"
            >
                <MediaThumbnail :asset="mediaById(id)" class="w-16 shrink-0 rounded-sm" />
                <span class="min-w-0 wrap-break-word"
                    >{{ i + 1 }}. {{ mediaById(id)?.name ?? `Archivo ${id}` }}
                    <span v-if="mediaById(id)?.width" class="text-foreground-subtle"
                        >({{ mediaById(id).width }}×{{ mediaById(id).height }})</span
                    >
                    <a
                        v-if="mediaById(id)?.origin?.url"
                        :href="mediaById(id).origin.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="ml-1 text-xs text-accent-strong underline"
                        data-testid="media-origin"
                        >Origen: {{ mediaById(id).origin.label }}</a
                    >
                </span>
                <AttachmentResourceStatus :asset="mediaById(id)" />
                <OpenStudioImage :brand-id="brand.id" :media="mediaById(id)" :csrf-token="csrfToken" />
                <span v-if="editable" class="space-x-2">
                    <button
                        type="button"
                        class="text-foreground-muted disabled:opacity-40"
                        data-block-shift="-1"
                        :disabled="i === 0"
                        :aria-label="`Subir el archivo ${i + 1}`"
                        @click="moveMedia(i, -1)"
                        >↑</button
                    >
                    <button
                        type="button"
                        class="text-foreground-muted disabled:opacity-40"
                        data-block-shift="1"
                        :disabled="i === form.media.length - 1"
                        :aria-label="`Bajar el archivo ${i + 1}`"
                        @click="moveMedia(i, 1)"
                        >↓</button
                    >
                    <button
                        type="button"
                        class="text-danger"
                        :aria-label="`Quitar el archivo ${i + 1}`"
                        @click="removeMedia(id)"
                        >Quitar</button
                    >
                </span>
            </li>
        </ul>

        <p
            role="status"
            class="sr-only"
            aria-atomic="true"
            >{{ announcementBrandId === brand.id ? announcement : '' }}</p
        >
        <button
            v-if="editable"
            ref="addButton"
            type="button"
            class="btn-secondary mt-2"
            :aria-expanded="filesOpen"
            aria-controls="composer-file-sources"
            @click="filesOpen = !filesOpen"
            >Añadir archivos</button
        >
        <div
            v-if="editable"
            v-show="filesOpen"
            id="composer-file-sources"
            class="mt-3 space-y-3"
            @keydown.esc="closeSources"
        >
            <div class="flex flex-wrap items-start gap-2">
                <MediaUploader
                    label="Subir desde el dispositivo"
                    @uploaded="registerUpload"
                    @busy="uploadingFile = $event"
                />
                <button
                    ref="libraryButton"
                    type="button"
                    class="btn-secondary"
                    aria-haspopup="dialog"
                    @pointerenter="library.prepare"
                    @focus="library.prepare"
                    @click="library.show"
                    >Elegir de Recursos</button
                >
            </div>
            <MediaImportSources
                class="border-t border-border pt-3"
                :imports="imports"
                :drive-picker="drivePicker"
                :giphy="giphyEnabled"
            />
        </div>
        <component
            :is="library.component"
            v-if="library.open && editable"
            multiple
            :brand-id="brand.id"
            :selected-ids="form.media"
            :return-focus-to="libraryButton"
            @select="addFromLibrary"
            @close="library.close"
        />
        <MediaImportStatus :imports="imports" />
    </section>
</template>
