<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue';
import BaseDialog from '@/Components/BaseDialog.vue';
import { studioRequest } from '@/Studio/api';
const props = defineProps({
    asset: Object,
    brand: String,
    opener: Object,
    size: String,
    linked: Boolean,
    busy: Boolean,
    message: String,
});
defineEmits(['close', 'compose', 'studio']);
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
    else if (media.canPlayType(props.asset.mime)) media.src = props.asset.preview_url;
    else playback.value = codecMessage;
});
onBeforeUnmount(() => request.abort());
const labels = {
    post: 'Publicación', design: 'Diseño', history: 'Diseños archivados o historial', kit: 'Kit de marca',
    brand: 'Recursos de otra marca', series: 'Serie recurrente', autolist: 'Autolista',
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
                    ><h2 class="min-w-0 break-all text-xl font-bold">{{asset.name}}</h2
                    ><button class="btn-secondary shrink-0" data-dialog-initial-focus @click="$emit('close')"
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

                <dl class="grid grid-cols-2 gap-2 text-sm"
                    ><dt>Formato</dt><dd class="break-all">{{asset.mime}}</dd
                    ><dt>Tamaño</dt><dd>{{size}}</dd>
                    <template v-if="asset.width && asset.height"
                        ><dt>Dimensiones</dt><dd>{{asset.width}} × {{asset.height}} px</dd></template
                    >
                    <template v-if="asset.duration"
                        ><dt>Duración</dt><dd>{{asset.duration}} s</dd></template
                    ></dl
                >
                <section
                    ><h3 class="font-semibold">Dónde se usa</h3>
                    <p v-if="error"> <button class="link" @click="load">Reintentar</button></p>
                    <ul v-else-if="uses.length" class="divide-y divide-control-border">
                        <li v-for="use in uses" :key="use.type+use.id" class="break-words py-2"
                            ><span class="font-medium">{{labels[use.type]}}</span> ·
                            {{use.brand
                            }}<p v-if="use.name && use.name!==use.brand" class="text-sm">{{use.name}}</p></li
                        > </ul
                    ><p v-else-if="!loading">Sin usos registrados.</p
                    ><p v-if="total > uses.length">Se muestran {{uses.length}} de {{total}} usos.</p></section
                >
                <div role="status"
                    ><p v-if="playback">{{ playback }}</p
                    ><p v-if="loading">Buscando usos…</p><p v-if="error">{{error}}</p
                    ><p v-if="message">{{message}}</p></div
                >
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="linked && ['image','video'].includes(asset.kind)"
                        class="btn-primary"
                        :disabled="busy"
                        @click="$emit('compose',$event.currentTarget)"
                        >Usar en publicación</button
                    >
                    <button
                        v-if="linked && asset.kind==='image' && asset.width && asset.height"
                        class="btn-secondary"
                        :disabled="busy"
                        @click="$emit('studio')"
                        >Crear diseño con esta imagen</button
                    >
                    <a v-if="asset.download_url" :href="asset.download_url" class="btn-secondary"
                        >Descargar documento</a
                    ></div
                >
            </div>
        </Transition>
    </BaseDialog>
</template>
