<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import BaseDialog from '@/Components/BaseDialog.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import { studioRequest } from '@/Studio/api';
import { formatBytes, formatDuration, kindLabels } from '@/lib/media';
import { createDateFormatter } from '@/lib/format';
const props = defineProps({
    asset: Object,
    brand: String,
    opener: Object,
    folder: String,
    linked: Boolean,
    /** Hay otra marca propia a la que añadirlo. */
    shareable: Boolean,
    busy: Boolean,
    message: String,
    problem: String,
});
defineEmits(['close', 'studio', 'edit', 'batch']);
const day = createDateFormatter(null, { dateStyle: 'medium' });
const moment = createDateFormatter(null, { dateStyle: 'medium', timeStyle: 'short' });
const player = ref(null);
const total = ref(0);
const uses = ref([]),
    loading = ref(true),
    error = ref(''),
    playback = ref('');
const request = new AbortController();
async function load() {
    loading.value = true;
    error.value = '';
    try {
        const result = await studioRequest(
            'GET',
            route('brands.resources.uses', {
                brand: props.brand,
                media: props.asset.id,
                ...(!props.linked ? { scope: 'unclassified' } : {}),
            }),
            undefined,
            { signal: request.signal },
        );
        uses.value = result.uses;
        total.value = result.total;
    } catch (failure) {
        if (!request.signal.aborted) error.value = failure.message;
    } finally {
        loading.value = false;
    }
}
const codecMessage = 'El navegador no puede reproducir este archivo. Puede que el códec no sea compatible.';
const networkMessage = 'No se ha podido cargar el archivo. Comprueba la conexión o vuelve a intentarlo.';
onMounted(() => {
    load();
    const media = player.value;
    if (!media) return;
    if (!props.asset.preview_url) playback.value = 'Vista previa no disponible.';
    // `canPlayType` descarta los .mov aunque el navegador los reproduzca: solo avisa el error real.
    else media.src = props.asset.preview_url;
});
onBeforeUnmount(() => request.abort());
const labels = {
    post: 'Publicación', published: 'Publicación ya publicada', trash: 'Publicación en la papelera', design: 'Diseño',
    history: 'Diseño archivado o versión anterior', kit: 'Kit de marca', brand: 'Recursos de otra marca', series: 'Serie recurrente',
    autolist: 'Autolista', template: 'Plantilla de publicación', smartlink: 'SmartLink', site: 'Sitio web', avatar: 'Imagen de la marca',
    watermark: 'Marca de agua en una exportación pendiente', export: 'Exportación reciente',
};
async function mediaError(event) {
    const code = event.target.error?.code;
    if (code === 2) playback.value = networkMessage;
    if (code === 3) playback.value = codecMessage;
    if (code !== 4) return;

    // SRC_NOT_SUPPORTED también puede indicar que la URL devolvió 404.
    try {
        const response = await fetch(props.asset.preview_url, {
            method: 'GET',
            headers: { Range: 'bytes=0-0' },
            signal: request.signal,
        });
        await response.body?.cancel();
        playback.value = response.ok ? codecMessage : networkMessage;
    } catch {
        if (!request.signal.aborted) playback.value = networkMessage;
    }
}
</script>
<template>
    <BaseDialog
        open
        close-on-backdrop
        :aria-label="asset.name"
        :return-focus-to="opener"
        class="m-0 ml-auto h-dvh max-h-dvh w-full max-w-full rounded-none bg-surface p-0 text-foreground sm:max-w-lg"
        @close="$emit('close')"
    >
        <Transition
            appear
            enter-active-class="motion-safe:transition motion-safe:duration-150"
            enter-from-class="motion-safe:translate-x-3 motion-safe:opacity-0"
        >
            <div class="space-y-5 p-4 sm:p-6">
                <header class="flex items-start justify-between gap-3"
                    ><h2 class="min-w-0 break-words text-xl font-bold">{{asset.name}}</h2
                    ><button
                        type="button"
                        class="btn-secondary shrink-0"
                        data-dialog-initial-focus
                        @click="$emit('close')"
                        >Cerrar</button
                    ></header
                >
                <img
                    v-if="asset.kind==='image' && asset.preview_url"
                    :src="asset.preview_url"
                    :alt="asset.name"
                    class="max-h-[50vh] w-full rounded-lg object-contain"
                />
                <video
                    v-else-if="asset.kind==='video'"
                    controls
                    playsinline
                    preload="metadata"
                    :poster="asset.resource_thumbnail_url"
                    ref="player"
                    class="max-h-[50vh] w-full"
                    @error="mediaError"
                />
                <audio
                    v-else-if="asset.kind==='audio'"
                    controls
                    preload="metadata"
                    ref="player"
                    class="w-full"
                    @error="mediaError"
                />
                <p v-else>Vista previa no disponible.</p>

                <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-6 gap-y-2 text-sm">
                    <dt class="text-foreground-secondary">Tipo</dt>
                    <dd class="break-words">{{ kindLabels[asset.kind] }} ({{ asset.mime }})</dd>
                    <dt class="text-foreground-secondary">Tamaño</dt>
                    <dd>{{ formatBytes(asset.size) }}</dd>
                    <template v-if="asset.width && asset.height">
                        <dt class="text-foreground-secondary">Dimensiones</dt>
                        <dd>{{ asset.width }} × {{ asset.height }} px</dd>
                    </template>
                    <template v-if="asset.duration != null">
                        <dt class="text-foreground-secondary">Duración</dt>
                        <dd>{{ formatDuration(asset.duration) }}</dd>
                    </template>
                    <template v-if="folder">
                        <dt class="text-foreground-secondary">Carpeta</dt>
                        <dd class="break-words">{{ folder }}</dd>
                    </template>
                    <template v-if="asset.created_at">
                        <dt class="text-foreground-secondary">Subido</dt>
                        <dd>{{ day(asset.created_at) }}</dd>
                    </template>
                </dl>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="linked && ['image', 'video'].includes(asset.kind)"
                        type="button"
                        class="btn-primary"
                        :disabled="busy"
                        @click="$emit('batch', 'compose', $event)"
                        >Usar en publicación</button
                    >
                    <button
                        v-if="linked && asset.kind === 'image' && asset.width && asset.height"
                        type="button"
                        class="btn-secondary"
                        :disabled="busy"
                        @click="$emit('studio')"
                        >Crear diseño con esta imagen</button
                    >
                    <button
                        v-if="!linked"
                        type="button"
                        class="btn-primary"
                        :disabled="busy"
                        @click="$emit('batch', 'attach', $event)"
                        >Añadir a esta marca</button
                    >
                    <a v-if="asset.download_url" :href="asset.download_url" download class="btn-secondary">Descargar</a>
                    <template v-if="linked">
                        <button
                            type="button"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="$emit('edit', 'move_media', $event)"
                            >Mover a…</button
                        >
                        <button
                            type="button"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="$emit('edit', 'rename_media', $event)"
                            >Renombrar</button
                        >
                        <button
                            v-if="shareable"
                            type="button"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="$emit('batch', 'share', $event)"
                            >Añadir a otra marca</button
                        >
                        <button
                            type="button"
                            class="btn-secondary"
                            :disabled="busy"
                            @click="$emit('batch', 'unlink', $event)"
                            >Quitar de esta marca</button
                        >
                    </template>
                    <button
                        type="button"
                        class="btn-danger-outline"
                        :disabled="busy"
                        @click="$emit('batch', 'delete', $event)"
                        >Borrar el archivo</button
                    >
                </div>
                <p v-if="problem" role="alert" class="break-words text-sm text-danger">{{ problem }}</p>
                <div role="status" class="text-sm"
                    ><p v-if="playback">{{ playback }}</p
                    ><p v-if="message">{{ message }}</p></div
                >
                <section aria-labelledby="resource-uses">
                    <h3 id="resource-uses" class="font-semibold">Dónde se usa</h3>
                    <p v-if="error" role="alert" class="text-sm text-danger"
                        >{{ error }} <button type="button" class="link" @click="load">Reintentar</button></p
                    >
                    <p v-else-if="loading" role="status" class="text-sm">Buscando usos…</p>
                    <ul v-else-if="uses.length" class="divide-y divide-control-border text-sm">
                        <li v-for="use in uses" :key="use.type + use.id" class="break-words py-2">
                            <span class="font-medium">{{ labels[use.type] }}</span> ·
                            {{ use.brand
                            }}<template v-if="use.date"> · {{ moment(use.date) }}</template>
                            <p
                                v-if="use.name && use.name !== use.brand"
                                class="text-foreground-secondary"
                                >{{ use.name }}</p
                            >
                            <StatusBadge v-if="use.status" :status="use.status" class="mr-2" />
                            <Link v-if="use.url" :href="use.url" class="link">Abrir</Link>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-foreground-secondary">No se usa en ningún sitio.</p>
                    <p v-if="total > uses.length" class="text-sm">Se muestran {{ uses.length }} de {{ total }} usos.</p>
                </section>
            </div>
        </Transition>
    </BaseDialog>
</template>
