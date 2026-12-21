<script setup>
import { Link } from '@inertiajs/vue3';
import { requestJson } from '@/lib/http';
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useComposerContext } from '@/Composables/useComposer';
import { useDeferredDialog } from '@/Composables/useDeferredDialog';
import { useDrivePicker } from '@/Composables/useDrivePicker';
import { focusEditedBlock } from '@/lib/form-errors';
import { usePolling } from '@/Composables/usePolling';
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

// «Google Drive» (C-04b): solo con el Picker configurado en el servidor. Comparte lista y sondeo con «Desde URL».
const drive = useDrivePicker(() => drivePicker.value);

const library = useDeferredDialog(() => import('@/Components/Composer/MediaLibraryPicker.vue'));
const libraryButton = ref(null);
function addFromLibrary(chosen) {
    if (!editable.value) return;
    for (const asset of chosen) onUploaded({ ...asset, in_resources: true, preview_url: route('media.file', asset.id, false) }, null);
    library.close();
}

// «GIF» (C-04b): solo con GIPHY_API_KEY en el servidor. El MP4 elegido se importa por el mismo camino y sondeo que «Desde URL».
const gifs = useDeferredDialog(() => import('@/Components/Composer/GifPicker.vue'));
const gifButton = ref(null);

const url = ref('');
const sending = ref(false);
const error = ref('');
const imports = ref([]); // { id, name, bytes, total, status, error, stalled, cancelling, startedAt, failures }

// Sin un solo byte y sin que el worker haya empezado ninguna pasada (`runs`, el latido) pasados estos minutos, lo más probable es que
// ningún worker esté atendiendo la cola `media`. La cola puede estar solo llena: tras el aviso se sigue comprobando.
const STALL_MS = 3 * 60 * 1000;
// Errores de consulta seguidos que se toleran antes de dar la importación por perdida (un fallo suelto de red no la mata).
const MAX_POLL_FAILURES = 3;
let alive = true;

const call = (target, method, body) => requestJson(method, target, {
    json: body,
    errorMessage: data => data?.message || data?.errors?.url?.[0] || data?.errors?.file_id?.[0] || 'No se pudo importar el fichero.',
});

const percent = (item) => (item.total ? Math.min(100, Math.round((item.bytes / item.total) * 100)) : null);
const megabytes = (bytes) => `${(bytes / 1048576).toFixed(1)} MB`;

const active = (item) => item.status === 'pendiente';
// La importación pendiente retiene el guardado y la salida: el post quedaría sin ese archivo. Una atascada no, o no se podría guardar nunca.
watch(
    () => sending.value || imports.value.some((item) => active(item) && !item.stalled),
    (value) => { importingMedia.value = value; },
);
const tracked = (id) => imports.value.some((i) => i.id === id);

const poll = async () => {
    let progressed = false;
    for (const item of imports.value.filter(active)) {
        try {
            const { asset } = await call(route('media.show', item.id), 'GET');
            // Cancelada, descartada o desmontado el compositor mientras se consultaba.
            if (!alive || !tracked(item.id)) continue;

            const bytes = asset.bytes ?? 0;
            const started = bytes > 0 || (asset.runs ?? 0) > 0;
            progressed ||= bytes !== item.bytes;
            Object.assign(item, { name: asset.name, bytes, total: asset.total, status: asset.status, error: asset.error, failures: 0 });
            // Si el worker acaba empezando (o trae bytes), el aviso de atasco se retira.
            if (started) item.stalled = false;

            if (asset.status === 'listo') {
                registerUpload(asset, null);
                imports.value = imports.value.filter((i) => i.id !== item.id);
            } else if (asset.status === 'pendiente' && !started && Date.now() - item.startedAt >= STALL_MS) {
                item.stalled = true;
            }
        } catch (e) {
            if (!alive || !tracked(item.id)) continue;
            item.failures = (item.failures ?? 0) + 1;
            // Un 403/404 es definitivo (la poda la borró); un fallo suelto de red o un 5xx se reintenta en el siguiente sondeo.
            if (e.status === 403 || e.status === 404 || item.failures >= MAX_POLL_FAILURES) {
                Object.assign(item, { status: 'invalido', error: 'No se pudo consultar el estado de la importación.' });
            }
        }
    }
    // Con progreso se vuelve al intervalo corto; sin él, la espera se alarga hasta el máximo.
    if (progressed) polling.restart();
};
const polling = usePolling(() => imports.value.some(active), poll, { initialDelay: 2000, maxDelay: 15000, maxAttempts: Infinity });

const track = (asset) => {
    imports.value.push({ id: asset.id, name: asset.name, bytes: 0, total: null, status: 'pendiente', error: null, stalled: false, cancelling: false, startedAt: Date.now(), failures: 0 });
    polling.restart();
};

const startImport = async () => {
    const value = url.value.trim();
    if (!value || sending.value) return;
    sending.value = true;
    error.value = '';
    try {
        const { asset } = await call(route('media.import-url'), 'POST', { url: value });
        track(asset);
        url.value = '';
    } catch (e) {
        error.value = e.message;
    } finally {
        sending.value = false;
    }
};

// El token de Drive solo existe en esta llamada: se envía al servidor (que lo cifra en el job) y se descarta.
const importFromDrive = async () => {
    if (sending.value || drive.busy.value) return;
    error.value = '';
    try {
        const picked = await drive.pick();
        if (!picked) return;
        sending.value = true;
        const { asset } = await call(route('media.import-drive'), 'POST', { file_id: picked.fileId, access_token: picked.token });
        track(asset);
    } catch (e) {
        error.value = e.message;
    } finally {
        sending.value = false;
    }
};

const importGif = async (gif) => {
    gifs.close();
    if (sending.value) return;
    sending.value = true;
    error.value = '';
    try {
        const { asset } = await call(route('media.import-gif'), 'POST', { url: gif.mp4 });
        track(asset);
    } catch (e) {
        error.value = e.message;
    } finally {
        sending.value = false;
        nextTick(() => gifButton.value?.focus());
    }
};

// Cancela una importación en curso (o atascada): borra el asset, así el worker la abandona y se libera su cupo de las 3 vivas.
const cancel = async (item) => {
    if (item.cancelling) return;
    item.cancelling = true;
    error.value = '';
    try {
        await call(route('media.destroy', item.id), 'DELETE');
        imports.value = imports.value.filter((i) => i.id !== item.id);
    } catch (e) {
        if (e.status === 404) {
            imports.value = imports.value.filter((i) => i.id !== item.id);
        } else {
            item.cancelling = false;
            error.value = e.message || 'No se pudo cancelar la importación.';
        }
    }
};

const dismiss = (id) => {
    imports.value = imports.value.filter((i) => i.id !== id);
};

onBeforeUnmount(() => {
    alive = false;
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
                class="flex flex-wrap items-center justify-between gap-2 rounded border border-border px-2 py-1 text-sm"
            >
                <MediaThumbnail :asset="mediaById(id)" class="w-16 shrink-0 rounded" />
                <span class="min-w-0 break-words"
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
            <!-- Importar desde una URL pública (C-04a) -->
            <div class="mt-3 border-t border-border pt-3" data-testid="media-import">
                <div class="flex flex-wrap items-end gap-2">
                    <div class="min-w-0 flex-1 basis-56">
                        <label for="media-import-url" class="mb-1 block text-sm font-medium text-foreground-strong"
                            >Desde URL</label
                        >
                        <input
                            id="media-import-url"
                            v-model="url"
                            @keydown.enter.prevent="startImport"
                            type="url"
                            inputmode="url"
                            autocomplete="off"
                            maxlength="2048"
                            placeholder="https://…/imagen.jpg"
                            class="field w-full"
                            :aria-invalid="error ? 'true' : 'false'"
                            aria-describedby="media-import-help media-import-error"
                        />
                    </div>
                    <button
                        type="button"
                        @click="startImport"
                        class="btn-secondary"
                        :disabled="sending || !url.trim()"
                        >{{ sending ? 'Importando…' : 'Importar' }}</button
                    >
                    <button
                        v-if="drive.available()"
                        type="button"
                        class="btn-secondary"
                        data-testid="media-import-drive"
                        :disabled="sending || drive.busy.value"
                        aria-describedby="media-import-help"
                        @pointerenter="drive.preload()"
                        @focus="drive.preload()"
                        @click="importFromDrive"
                        >{{ drive.busy.value ? 'Abriendo Drive…' : 'Google Drive' }}</button
                    >
                    <button
                        v-if="giphyEnabled"
                        ref="gifButton"
                        type="button"
                        class="btn-secondary"
                        data-testid="media-import-gif"
                        aria-haspopup="dialog"
                        :disabled="sending"
                        @pointerenter="gifs.prepare"
                        @focus="gifs.prepare"
                        @click="gifs.show"
                        >GIF</button
                    >
                </div>
                <p id="media-import-help" class="mt-1 text-xs text-foreground-muted"
                    >Enlace público a una imagen JPG, PNG o WebP, o a un vídeo MP4 o MOV.<template
                        v-if="drive.available()"
                    >
                        También puedes elegir un fichero de Google Drive.</template
                    ><template v-if="giphyEnabled"> O busca un GIF en Giphy.</template></p
                >
            </div>
        </div>
        <component
            :is="gifs.component"
            v-if="gifs.component && editable && giphyEnabled"
            :show="gifs.open"
            @close="gifs.close"
            @pick="importGif"
        />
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
        <p
            id="media-import-error"
            role="alert"
            class="mt-1 text-sm text-danger"
            data-testid="media-import-error"
            >{{ error }}</p
        >

        <ul v-if="imports.length" class="mt-2 space-y-2" aria-live="polite">
            <li
                v-for="item in imports"
                :key="item.id"
                class="rounded border border-border px-2 py-1 text-sm"
                data-testid="media-import-item"
            >
                <template v-if="item.status === 'pendiente' && !item.stalled">
                    <span class="break-all"
                        >Importando {{ item.name }}…
                        <span
                            class="text-foreground-muted"
                            >{{ percent(item) !== null ? `${percent(item)} %` : megabytes(item.bytes) }}</span
                        >
                    </span>
                    <button
                        type="button"
                        class="ml-2 text-foreground-secondary underline"
                        :disabled="item.cancelling"
                        :aria-label="`Cancelar la importación de ${item.name}`"
                        @click="cancel(item)"
                        >Cancelar</button
                    >
                    <progress
                        class="mt-1 block h-2 w-full"
                        :aria-label="`Progreso de ${item.name}`"
                        :max="item.total || 100"
                        :value="item.total ? item.bytes : undefined"
                    />
                </template>
                <template v-else-if="item.stalled">
                    <span class="break-all text-danger" role="alert"
                        >La cola de importación no está procesando la descarga de {{ item.name }}. Inténtalo de nuevo
                        más tarde o descártala.</span
                    >
                    <button
                        type="button"
                        class="ml-2 text-foreground-secondary underline"
                        :disabled="item.cancelling"
                        @click="cancel(item)"
                        >Descartar</button
                    >
                </template>
                <template v-else>
                    <span class="break-all text-danger" role="alert"
                        >No se pudo importar {{ item.name }}: {{ item.error }}</span
                    >
                    <button type="button" class="ml-2 text-foreground-secondary underline" @click="dismiss(item.id)"
                        >Descartar</button
                    >
                </template>
            </li>
        </ul>
    </section>
</template>
