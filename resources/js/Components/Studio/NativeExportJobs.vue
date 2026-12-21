<script setup>
import ClientPagination from '@/Components/ClientPagination.vue';
import { exportFailure } from '@/Studio/export-conflict';
import { onBeforeUnmount, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { createStudioExportClient, createExportMonitor } from '@/Studio/export-jobs';

const props = defineProps({ active: Boolean, designId: String, sourcePostId: String, format: String, prepare: Function });
const emit = defineEmits(['busy', 'registered', 'conflict']);
const client = createStudioExportClient();
const jobs = ref([]);
const pagination = ref({ current_page: 1, last_page: 1 });
const page = ref(1);
const tracking = ref({ loading: false, paused: false, error: '' });
const submitting = ref(false);
const action = ref(null);
const error = ref('');
const saved = ref([]);
let disposed = false;
let view = 0;
const current = token => !disposed && props.active && token === view;
const labels = { pending: 'En cola', processing: 'Procesando', ready: 'Lista', failed: 'Error', cancelled: 'Cancelada' };
const canUseInPost = job => job.status === 'ready' && job.media_ids?.length && ['png', 'jpeg', 'webp', 'mp4', 'gif'].includes(job.format);
const monitor = createExportMonitor({
    load: ({ signal }) => client.list(props.designId, page.value, signal),
    onUpdate: data => { jobs.value = data.exports; pagination.value = data.pagination; },
    onState: state => { tracking.value = state; },
});
const update = job => { jobs.value = [job, ...jobs.value.filter(item => item.id !== job.id)]; emit('registered', job); };

async function begin() {
    if (submitting.value || action.value) return;
    const token = view;
    submitting.value = true; error.value = ''; monitor.stop(); emit('busy', true);
    try {
        const options = await props.prepare();
        if (!current(token)) return;
        const job = await client.start(props.designId, options);
        if (current(token)) { page.value = 1; update(job); }
    } catch (e) { if (current(token)) { const failure = exportFailure(e); error.value = failure.message; if (failure.conflict) emit('conflict', failure.message); } }
    finally {
        submitting.value = false;
        if (!disposed) { emit('busy', false); if (props.active) monitor.start(); }
    }
}
async function control(job, operation) {
    if (submitting.value || action.value) return;
    const token = view;
    action.value = job.id; error.value = ''; monitor.stop();
    try {
        if (operation === 'draft' || operation === 'update') {
            const result = await client.post(job.id, operation === 'update' ? props.sourcePostId : undefined);
            if (current(token)) router.visit(result.post.edit_url);
        } else if (operation === 'save') {
            await client.saveResources(job.id);
            if (current(token)) saved.value.push(job.id);
        } else {
            const current = await client[operation](job.id);
            if (token === view && !disposed && props.active) update(current);
        }
    } catch (e) { if (current(token)) { const failure = exportFailure(e); error.value = failure.message; if (failure.conflict) emit('conflict', failure.message); } }
    finally {
        action.value = null;
        if (!disposed && props.active) monitor.start();
    }
}
function turn(value) {
    if (submitting.value || action.value || value < 1 || value > pagination.value.last_page) return;
    page.value = value; monitor.start();
}
watch(() => [props.active, props.format, props.designId], ([active], previous) => {
    view++; monitor.stop();
    if (previous && previous[2] !== props.designId) { jobs.value = []; page.value = 1; }
    if (active && !submitting.value && action.value === null) monitor.start();
}, { immediate: true });
onBeforeUnmount(() => { disposed = true; view++; monitor.stop(); emit('busy', false); });
</script>

<template>
    <section class="space-y-4" aria-label="Exportación en segundo plano">
        <div class="rounded-xl border border-accent-border bg-accent-soft p-4">
            <p class="text-sm leading-relaxed text-accent-strong"
                >{{ format === 'pptx' ? 'Podrás descargar el PowerPoint desde esta lista.' : 'Cuando termine la exportación, podrás descargarla o guardarla en Recursos.' }}
                Puedes cerrar este diálogo y seguir editando.</p
            >
            <button
                type="button"
                class="btn-primary mt-3"
                :disabled="submitting || action !== null"
                @click="begin"
                >{{ submitting ? 'Guardando y enviando…' : `Preparar ${format.toUpperCase()}` }}</button
            >
        </div>
        <p
            v-if="error || tracking.error"
            role="alert"
            class="rounded-xl bg-danger-soft p-3 text-sm text-danger-ink"
            >{{ error || tracking.error }}</p
        >
        <div class="flex flex-wrap items-center justify-between gap-2"
            ><h3 class="text-sm font-semibold">Exportaciones del diseño</h3
            ><button
                type="button"
                class="btn-secondary text-xs"
                :disabled="tracking.loading || submitting || action !== null"
                @click="monitor.refresh"
                >Actualizar exportaciones</button
            ></div
        >
        <p v-if="tracking.paused" role="status" class="rounded-xl bg-warning-soft p-3 text-sm text-warning-ink"
            >La consulta automática se ha detenido. El trabajo puede continuar en el servidor. Pulsa Actualizar
            exportaciones para seguir sin crear otro trabajo.</p
        >
        <p
            v-if="!jobs.length"
            class="text-sm text-foreground-subtle"
            >{{ tracking.loading ? 'Consultando exportaciones…' : 'Todavía no hay exportaciones en esta página.' }}</p
        >
        <div class="space-y-3">
            <section
                v-for="job in jobs"
                :key="job.id"
                :aria-label="`Exportación ${job.id}`"
                class="min-w-0 space-y-3 rounded-xl border border-border p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2"
                    ><span class="text-sm font-semibold"
                        >{{ job.format.toUpperCase() }}
                        <span class="font-normal text-foreground-subtle">· Revisión {{ job.revision }}</span></span
                    ><span
                        class="rounded-full bg-surface-hover px-2.5 py-1 text-xs"
                        >{{ labels[job.status] || job.status }}</span
                    ></div
                >
                <div v-if="job.progress && ['pending', 'processing'].includes(job.status)" class="space-y-1"
                    ><label :for="`export-progress-${job.id}`" class="text-xs text-foreground-muted"
                        >Progreso: {{ job.progress.percent }} %</label
                    ><progress
                        :id="`export-progress-${job.id}`"
                        :value="job.progress.percent"
                        max="100"
                        class="h-2 w-full accent-accent-fill"
                /></div>
                <p v-if="job.error" class="break-words text-xs leading-relaxed text-danger-ink">{{ job.error }}</p>
                <p
                    v-if="job.download_notice"
                    class="text-xs leading-relaxed text-foreground-secondary"
                    >{{ job.download_notice }}</p
                >
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="job.can_cancel"
                        type="button"
                        class="btn-secondary text-xs"
                        :disabled="action !== null || submitting"
                        @click="control(job, 'cancel')"
                        >Cancelar</button
                    >
                    <button
                        v-if="job.can_retry"
                        type="button"
                        class="btn-secondary text-xs"
                        :disabled="action !== null || submitting"
                        @click="control(job, 'retry')"
                        >Reintentar</button
                    >
                    <a
                        v-if="job.status === 'ready' && job.download_url"
                        :href="job.download_url"
                        class="btn-secondary text-xs"
                        download
                        >Descargar {{ job.format.toUpperCase() }}</a
                    >
                    <button
                        v-if="canUseInPost(job)"
                        type="button"
                        class="btn-secondary text-xs"
                        :disabled="action !== null || submitting || saved.includes(job.id)"
                        @click="control(job, 'save')"
                        >{{saved.includes(job.id) ? 'Guardado en Recursos' : 'Guardar en Recursos'}}</button
                    >
                    <button
                        v-if="sourcePostId && canUseInPost(job)"
                        type="button"
                        class="btn-primary text-xs"
                        :disabled="action !== null || submitting"
                        @click="control(job, 'update')"
                        >Actualizar publicación</button
                    >
                    <button
                        v-if="canUseInPost(job)"
                        type="button"
                        class="text-xs"
                        :class="sourcePostId ? 'btn-secondary' : 'btn-primary'"
                        :disabled="action !== null || submitting"
                        @click="control(job, 'draft')"
                        >{{ sourcePostId ? 'Crear borrador nuevo' : 'Crear borrador' }}</button
                    >
                </div>
            </section>
        </div>
        <ClientPagination
            v-if="pagination.last_page > 1"
            label="Páginas de exportaciones"
            :page="page"
            :last-page="pagination.last_page"
            :busy="submitting || action !== null"
            @change="turn"
        />
    </section>
</template>
