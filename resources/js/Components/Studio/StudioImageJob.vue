<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { usePolling } from '@/Composables/usePolling';
import { studioRequest } from '@/Studio/api';

const props = defineProps({ brandId: String, sourceId: String, sourceName: String, requestToken: Number });
const emit = defineEmits(['busy', 'ready', 'add', 'close']);
const job = ref(null);
const error = ref('');
const stopped = ref(false); // un error detiene la consulta hasta que se pide otra vez
const requesting = ref(false);
const status = computed(() => job.value?.status === 'ready' ? 'Imagen sin fondo preparada.' : job.value?.status === 'failed' ? 'No se ha podido quitar el fondo.' : job.value?.status === 'processing' ? 'Separando el sujeto y el fondo…' : 'Imagen en cola para quitar el fondo…');
let disposed = false;
let generation = 0;

const waiting = computed(() => ['queued', 'processing'].includes(job.value?.status) || (job.value?.status === 'ready' && !job.value.output_asset));
const { exhausted, restart } = usePolling(() => waiting.value && !stopped.value, check, { initialDelay: 1500, maxDelay: 10000, maxAttempts: 35 });
const paused = computed(() => stopped.value || exhausted.value);

function accept(result) {
    job.value = result;
    if (result.status === 'ready') {
        if (!result.output_asset) { error.value = 'El trabajo terminó sin un archivo disponible. Vuelve a consultar el resultado.'; stopped.value = true; return; }
        emit('ready', result.output_asset); emit('busy', false);
    } else if (result.status === 'failed') {
        error.value = result.error || 'No se pudo procesar esta imagen. El original se conserva.';
        emit('busy', false);
    }
}
async function check(signal) {
    try {
        const result = await studioRequest('GET', route('studio.image-jobs.show', { brand: props.brandId, job: job.value.id }), undefined, { signal });
        if (!signal.aborted) accept(result.job);
    } catch (e) {
        if (!signal.aborted) { error.value = e.message; stopped.value = true; }
    }
}
async function begin() {
    const token = ++generation;
    job.value = null; error.value = ''; stopped.value = false; requesting.value = true;
    emit('busy', true);
    try {
        const result = await studioRequest('POST', route('studio.image-jobs.store', props.brandId), { media_id: props.sourceId, operation: 'remove_background' });
        if (disposed || token !== generation) return;
        accept(result.job);
    } catch (e) { if (!disposed && token === generation) { error.value = e.message; emit('busy', false); } }
    finally { if (!disposed && token === generation) requesting.value = false; }
}
function resume() {
    error.value = ''; stopped.value = false;
    restart();
}
function close() { generation++; job.value = null; emit('busy', false); emit('close'); }
watch(() => [props.sourceId, props.requestToken], () => { if (props.sourceId) begin(); }, { immediate: true });
onBeforeUnmount(() => { disposed = true; generation++; });
</script>

<template>
    <section
        class="space-y-3 rounded-2xl border border-accent-border bg-accent-soft/50 p-4"
        aria-label="Seguimiento de eliminación de fondo"
    >
        <div class="flex items-start justify-between gap-3"
            ><div class="min-w-0"
                ><h3 class="text-sm font-semibold text-accent-strong">Quitar fondo</h3
                ><p class="mt-1 break-words text-xs text-foreground-subtle">{{ sourceName }}</p></div
            ><button
                type="button"
                class="rounded-lg px-2 py-1 text-xs text-foreground-subtle hover:bg-surface"
                aria-label="Ocultar seguimiento de imagen"
                @click="close"
                >×</button
            ></div
        >
        <p v-if="job || requesting" role="status" class="text-xs leading-relaxed text-accent-strong">{{ status }}</p>
        <p
            v-if="error"
            role="alert"
            class="rounded-lg bg-danger-soft p-3 text-xs leading-relaxed text-danger-ink"
            >{{ error }}</p
        >
        <p v-if="paused" class="text-xs leading-relaxed text-foreground-muted"
            >La consulta automática se ha detenido. El trabajo puede continuar en el servidor; puedes volver a consultar
            sin crear otro.</p
        >
        <button v-if="paused && job" type="button" class="btn-secondary text-xs" @click="resume"
            >Volver a consultar imagen</button
        >
        <template v-if="job?.status === 'ready' && job.output_asset">
            <img
                loading="lazy"
                :src="job.output_asset.preview_url"
                :alt="`Resultado sin fondo de ${sourceName}`"
                class="max-h-48 w-full rounded-xl border border-border bg-surface object-contain"
            />
            <button
                type="button"
                class="w-full rounded-xl bg-accent-fill px-3 py-2.5 text-xs font-semibold text-on-accent hover:bg-accent-hover"
                @click="emit('add',job.output_asset)"
                >Añadir imagen sin fondo</button
            >
        </template>
        <p class="text-[10px] leading-relaxed text-foreground-subtle"
            >El original se conserva. Al ocultar este panel no se cancela el procesamiento; la imagen terminada aparece
            en los recursos de esta marca.</p
        >
    </section>
</template>
