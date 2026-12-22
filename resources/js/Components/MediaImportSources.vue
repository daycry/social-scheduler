<script setup>
import { nextTick, ref } from 'vue';
import { useDeferredDialog } from '@/Composables/useDeferredDialog';
import { useDrivePicker } from '@/Composables/useDrivePicker';

/** Formulario para importar desde una URL, Google Drive o Giphy. `imports` es lo que devuelve `useMediaImports`. */
const props = defineProps({ imports: Object, drivePicker: Object, giphy: Boolean });
const { sending, error, start } = props.imports;
const url = ref('');

// «Google Drive» (C-04b): solo con el Picker configurado en el servidor.
const drive = useDrivePicker(() => props.drivePicker);

// «GIF» (C-04b): solo con GIPHY_API_KEY en el servidor. El MP4 elegido se importa como los demás.
const gifs = useDeferredDialog(() => import('@/Components/Composer/GifPicker.vue'));
const gifButton = ref(null);

async function importUrl() {
    const value = url.value.trim();
    if (value && (await start(route('media.import-url'), { url: value }))) url.value = '';
}

// El token de Drive solo existe en esta llamada: se envía al servidor (que lo cifra en el job) y se descarta.
async function importFromDrive() {
    if (sending.value || drive.busy.value) return;
    error.value = '';
    let picked;
    try {
        picked = await drive.pick();
    } catch (e) {
        error.value = e.message;
    }
    if (picked) await start(route('media.import-drive'), { file_id: picked.fileId, access_token: picked.token });
}

async function importGif(gif) {
    gifs.close();
    await start(route('media.import-gif'), { url: gif.mp4 });
    nextTick(() => gifButton.value?.focus());
}
</script>

<template>
    <div data-testid="media-import">
        <div class="flex flex-wrap items-end gap-2">
            <div class="min-w-0 flex-1 basis-56">
                <label for="media-import-url" class="mb-1 block text-sm font-medium text-foreground-strong"
                    >Desde URL</label
                >
                <input
                    id="media-import-url"
                    v-model="url"
                    @keydown.enter.prevent="importUrl"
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
                @click="importUrl"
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
                v-if="giphy"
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
            >Enlace público a una imagen JPG, PNG o WebP, o a un vídeo MP4 o MOV.<template v-if="drive.available()">
                También puedes elegir un fichero de Google Drive.</template
            ><template v-if="giphy"> O busca un GIF en Giphy.</template></p
        >
        <component
            :is="gifs.component"
            v-if="gifs.component && giphy"
            :show="gifs.open"
            @close="gifs.close"
            @pick="importGif"
        />
    </div>
</template>
