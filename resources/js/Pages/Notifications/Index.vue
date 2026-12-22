<script setup>
import Pagination from '@/Components/Pagination.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, Link, router } from '@inertiajs/vue3';

defineProps({ notifications: Array, pagination: Object });

const markRead = (id) => router.post(route('notifications.read', id), {}, { preserveScroll: true });
const markAll = () => router.post(route('notifications.read-all'), {}, { preserveScroll: true });
const WORKFLOW = {
    approval_requested: 'Aprobación pendiente',
    approval_approved: 'Publicación aprobada',
    approval_rejected: 'Publicación rechazada',
    manual_due: 'Toca publicar a mano',
    collaborator_invited: 'Invitación para aprobar',
    collaborator_revoked: 'Acceso retirado',
    series_failed: 'Una serie no se ha podido generar',
    autolist_failed: 'Una autolista necesita atención',
    media_missing: 'Falta un archivo en una publicación',
    studio_design_shared: 'Te han compartido un diseño',
    studio_design_role: 'Ha cambiado tu rol en un diseño',
    studio_design_revoked: 'Te han retirado el acceso a un diseño',
    studio_design_copied: 'Han creado una copia de un diseño tuyo',
    studio_design_comment: 'Comentario nuevo en un diseño',
    studio_design_approval_requested: 'Diseño pendiente de aprobación',
    studio_design_approval_approved: 'Diseño aprobado',
    studio_design_approval_rejected: 'Diseño rechazado',
};
// Texto del enlace genérico (`n.url`) por tipo; el resto abre con «Abrir».
const LINK = {
    goal_alert: 'Ver objetivos',
    series_failed: 'Ver series',
    autolist_failed: 'Ver autolistas',
    connection_expiring: 'Reconectar',
    studio_design_shared: 'Abrir diseño',
    studio_design_role: 'Abrir diseño',
    studio_design_copied: 'Abrir copia',
    studio_design_comment: 'Abrir diseño',
    studio_design_approval_requested: 'Ver aprobaciones',
    studio_design_approval_approved: 'Ver aprobaciones',
    studio_design_approval_rejected: 'Ver aprobaciones',
    job_failed_report: 'Ver informes',
    job_failed_studio_export: 'Abrir diseño',
    job_failed_studio_ai: 'Abrir el estudio',
    job_failed_canva: 'Abrir Canva',
    job_failed_import: 'Ver Recursos',
    job_failed_summary: 'Ver detalle',
    job_failed_full_export: 'Ver exportación',
    job_done_studio_export: 'Abrir diseño',
    job_done_studio_ai: 'Abrir el estudio',
    job_done_canva: 'Abrir Canva',
    job_done_import: 'Ver Recursos',
    job_done_full_export: 'Ver exportación',
    weekly_digest: 'Abrir el panel',
};
// Un aviso de una publicación lleva siempre «Ver publicación» (aunque traiga también `url`); el resto, la etiqueta de su tipo.
const linkLabel = (n) => (n.post_id ? 'Ver publicación' : (LINK[n.type] ?? 'Abrir'));
const DYNAMIC_TITLES = {
    connection_expiring: (n) => `Reconecta ${n.network_label ?? 'tu cuenta'} antes de que caduque`,
    publish_failed: (n) => `No se pudo publicar en ${n.network_label}`,
    first_comment_failed: (n) => `No se pudo dejar el primer comentario en ${n.network_label}`,
    reconnect_required: (n) => `Reconecta ${n.network_label ?? 'tu cuenta'}`,
};
function title(n) {
    if (WORKFLOW[n.type]) return WORKFLOW[n.type];
    if (n.title && (n.type === 'goal_alert' || n.type === 'weekly_digest' || n.type?.startsWith('job_failed_') || n.type?.startsWith('job_done_'))) return n.title;
    return DYNAMIC_TITLES[n.type]?.(n) ?? 'Aviso';
}
</script>

<template>
    <Head title="Avisos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-bold text-foreground-strong">Avisos</h1>
                <SecondaryButton type="button" @click="markAll">Marcar todo como leído</SecondaryButton>
            </div>
        </template>

        <div>
            <div class="max-w-3xl space-y-3">
                <p v-if="notifications.length === 0" class="card p-6 text-foreground-muted">No tienes avisos.</p>
                <article
                    v-for="n in notifications"
                    :key="n.id"
                    class="card p-4"
                    :class="n.read ? 'opacity-70' : (n.type?.startsWith('job_done_') || n.type === 'weekly_digest' ? 'border-l-4 border-success-fill' : 'border-l-4 border-danger-fill')"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="font-medium text-foreground-strong">{{ title(n) }}</h2>
                            <p class="text-sm text-foreground-secondary">{{ n.message }}</p>
                            <p v-if="n.excerpt" class="mt-1 text-xs text-foreground-subtle"
                                >«{{ n.excerpt }}»<span v-if="n.scheduled_at">
                                    · programada para {{ n.scheduled_at }}</span
                                ></p
                            >
                            <p v-if="n.brand_name || n.account_name" class="text-xs text-foreground-subtle"
                                >{{ n.brand_name }} {{ n.account_name }}</p
                            >
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-1 text-sm">
                            <Link
                                v-if="n.type === 'manual_due' && n.url"
                                :href="n.url"
                                class="link"
                                data-testid="manual-notice-link"
                                >Abrir aviso</Link
                            >
                            <Link v-else-if="n.type === 'approval_requested' && n.url" :href="n.url" class="link"
                                >Revisar</Link
                            >
                            <Link
                                v-else-if="n.url"
                                :href="n.url"
                                class="link"
                                :data-testid="`notice-link-${n.type}`"
                                >{{ linkLabel(n) }}</Link
                            >
                            <Link v-else-if="n.post_id" :href="route('posts.edit', n.post_id)" class="link"
                                >Ver publicación</Link
                            >
                            <Link
                                v-else-if="n.brand_id"
                                :href="route('brands.connections.index', n.brand_id)"
                                class="link"
                                >Conexiones</Link
                            >
                            <button v-if="!n.read" type="button" class="text-foreground-muted" @click="markRead(n.id)"
                                >Marcar leído</button
                            >
                        </div>
                    </div>
                </article>
                <Pagination :page="pagination" route-name="notifications.index" label="Paginación de avisos" />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
