<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import { workflowError, workflowRequest } from '@/Composables/useWorkflow';
import { Head, Link, router } from '@inertiajs/vue3';
import { postLabel } from '@/lib/postLabel';
import { ref } from 'vue';

import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();

/**
 * Aprobaciones (T-19): bandeja de publicaciones pendientes que puedes decidir (las tuyas y las de las marcas donde eres aprobador),
 * las tuyas ya decididas y la gestión de aprobadores invitados por marca. Aprobar/rechazar son idempotentes; rechazar exige comentario.
 */
const props = defineProps({
    pending: { type: Array, default: () => [] },
    mine: { type: Array, default: () => [] },
    brands: { type: Array, default: () => [] },
});

const message = ref('');
const error = ref('');
const busy = ref(false);
const rejecting = ref(null);
const comment = ref('');
const invite = ref({}); // por marca: email

const done = (text) => {
    message.value = text;
    error.value = '';
    router.reload({ preserveScroll: true, only: ['pending', 'mine', 'brands'] });
};
const fail = (result) => {
    error.value = workflowError(result);
    message.value = '';
};

const isDesign = (item) => item.kind === 'design';
const keyFor = (item) => isDesign(item) ? 'design-' + item.id : String(item.id);
const detail = (item) => route(isDesign(item) ? 'studio.designs.edit' : 'posts.edit', item.id);
const action = (item, verb) => route('workflow.' + (isDesign(item) ? 'design-approval' : 'approval') + '.' + verb, item.id);
const labelFor = (item) => isDesign(item) ? 'el diseño' : 'la publicación';
const decisionLabel = (item) => {
    if (isDesign(item)) return item.approval_status === 'aprobado' ? 'Aprobado' : 'Rechazado';
    return item.approval_status === 'aprobado' ? 'Aprobada' : 'Rechazada';
};

const approve = async (post) => {
    if (busy.value) return;
    busy.value = true;
    const result = await workflowRequest('POST', action(post, 'approve'), { signature: post.content_signature });
    busy.value = false;
    result.ok ? done(isDesign(post) ? 'Diseño aprobado.' : 'Publicación aprobada.') : fail(result);
};
const startReject = (post) => {
    rejecting.value = keyFor(post);
    comment.value = '';
};
const reject = async (post) => {
    if (busy.value) return;
    busy.value = true;
    const result = await workflowRequest('POST', action(post, 'reject'), { comment: comment.value, signature: post.content_signature });
    busy.value = false;
    if (result.ok) {
        rejecting.value = null;
        done(isDesign(post) ? 'Diseño rechazado.' : 'Publicación rechazada.');
    } else {
        fail(result);
    }
};

const sendInvite = async (brand) => {
    const email = (invite.value[brand.id] ?? '').trim();
    if (!email || busy.value) return;
    busy.value = true;
    const result = await workflowRequest('POST', route('workflow.collaborators.store', brand.id), { email, role: 'approver' });
    busy.value = false;
    if (result.ok) {
        invite.value = { ...invite.value, [brand.id]: '' };
        done(result.data?.message ?? 'Invitación enviada.');
    } else {
        fail(result);
    }
};
const revoke = async (brand, collaborator) => {
    if (busy.value || !(await ask({ message: `¿Quitar a ${collaborator.name ?? collaborator.email} como aprobador?`, confirmLabel: 'Quitar aprobador' }))) return;
    if (busy.value) return;
    busy.value = true;
    const result = await workflowRequest('DELETE', route('workflow.collaborators.destroy', [brand.id, collaborator.id]));
    busy.value = false;
    result.ok ? done('Aprobador retirado.') : fail(result);
};
const when = (local) => (local ? local.replace('T', ' ') : 'Sin fecha');
</script>

<template>
    <Head title="Aprobaciones" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-foreground-strong">Aprobaciones</h1>
        </template>

        <div class="max-w-4xl space-y-6">
            <p
                v-if="message"
                class="rounded-lg border border-success-border bg-success-soft p-3 text-sm text-success-ink"
                role="status"
                data-testid="approvals-message"
                >{{ message }}</p
            >
            <p
                v-if="error"
                class="rounded-lg border border-danger-border bg-danger-soft p-3 text-sm text-danger-ink"
                role="alert"
                data-testid="approvals-error"
                >{{ error }}</p
            >

            <section aria-labelledby="pending-title">
                <h2 id="pending-title" class="mb-2 text-base font-semibold text-foreground-strong"
                    >Pendientes de aprobar</h2
                >
                <EmptyState
                    v-if="pending.length === 0"
                    title="No hay nada pendiente"
                    description="Las publicaciones y diseños que te pidan aprobar aparecerán aquí."
                />
                <ul v-else class="space-y-3">
                    <li v-for="p in pending" :key="keyFor(p)" class="card p-4" :data-testid="`pending-${keyFor(p)}`">
                        <p
                            class="line-clamp-3 whitespace-pre-line text-sm text-foreground-strong"
                            >{{ p.text || '(sin texto)' }}</p
                        >
                        <p class="mt-1 text-xs text-foreground-muted" v-if="!isDesign(p)"
                            >{{ p.brand_name }} · {{ p.networks.join(', ') || 'sin destinos' }} ·
                            {{ when(p.scheduled_at_local) }} · pide {{ p.requested_by }}</p
                        >
                        <p v-else class="mt-1 text-xs text-foreground-muted"
                            >{{ p.brand_name }} · Diseño · pide {{ p.requested_by }}</p
                        >
                        <div class="mt-3 flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="btn btn-primary px-3 py-1 text-sm"
                                :disabled="busy"
                                :aria-label="`Aprobar ${labelFor(p)} ${postLabel(p.text, isDesign(p) ? null : when(p.scheduled_at_local))}`"
                                data-testid="approve"
                                @click="approve(p)"
                                >Aprobar</button
                            >
                            <button
                                type="button"
                                class="btn btn-secondary px-3 py-1 text-sm"
                                :disabled="busy"
                                :aria-label="`Rechazar ${labelFor(p)} ${postLabel(p.text, isDesign(p) ? null : when(p.scheduled_at_local))}`"
                                data-testid="reject-start"
                                @click="startReject(p)"
                                >Rechazar</button
                            >
                            <Link :href="detail(p)" class="link text-sm">Ver detalle</Link>
                        </div>
                        <form v-if="rejecting === keyFor(p)" class="mt-3 space-y-2" @submit.prevent="reject(p)">
                            <label
                                :for="`reject-comment-${keyFor(p)}`"
                                class="block text-sm font-medium text-foreground"
                                >Motivo del rechazo</label
                            >
                            <textarea
                                :id="`reject-comment-${keyFor(p)}`"
                                v-model="comment"
                                rows="3"
                                maxlength="2000"
                                class="field"
                                required
                                data-testid="reject-comment"
                            ></textarea>
                            <div class="flex gap-2">
                                <button
                                    type="submit"
                                    class="btn btn-primary px-3 py-1 text-sm"
                                    :disabled="busy || !comment.trim()"
                                    data-testid="reject-confirm"
                                    >Confirmar rechazo</button
                                >
                                <button
                                    type="button"
                                    class="btn btn-secondary px-3 py-1 text-sm"
                                    @click="rejecting = null"
                                    >Cancelar</button
                                >
                            </div>
                        </form>
                    </li>
                </ul>
            </section>

            <section v-if="mine.length" aria-labelledby="mine-title">
                <h2 id="mine-title" class="mb-2 text-base font-semibold text-foreground-strong"
                    >Tus decisiones recientes</h2
                >
                <ul class="space-y-2">
                    <li v-for="p in mine" :key="keyFor(p)" class="card p-3 text-sm">
                        <span
                            class="font-medium"
                            :class="p.approval_status === 'aprobado' ? 'text-success-ink' : 'text-danger-ink'"
                            >{{ decisionLabel(p) }}</span
                        >
                        · {{ p.text || '(sin texto)' }}
                        <span v-if="isDesign(p) && !p.approval_current" class="text-xs text-foreground-muted"
                            >· revisión {{ p.approval_revision }}</span
                        >
                        <span v-if="p.approval_comment" class="block text-xs text-foreground-muted"
                            >Motivo: {{ p.approval_comment }}</span
                        >
                        <Link :href="detail(p)" class="link ms-2 text-xs">Abrir</Link>
                    </li>
                </ul>
            </section>

            <section v-if="brands.length" aria-labelledby="team-title">
                <h2 id="team-title" class="mb-2 text-base font-semibold text-foreground-strong"
                    >Aprobadores por marca</h2
                >
                <p class="mb-3 text-xs text-foreground-muted"
                    >Invita por correo a alguien que ya tenga cuenta. Siempre verás el mismo mensaje, exista o no la
                    cuenta.</p
                >
                <div class="space-y-4">
                    <article v-for="b in brands" :key="b.id" class="card p-4" :data-testid="`brand-${b.id}`">
                        <h3 class="text-sm font-medium text-foreground-strong">{{ b.name }}</h3>
                        <ul class="mt-2 space-y-1 text-sm">
                            <li
                                v-for="c in b.collaborators"
                                :key="c.id"
                                class="flex items-center justify-between gap-2"
                            >
                                <span class="min-w-0 truncate"
                                    >{{ c.name }}
                                    <span class="text-xs text-foreground-muted">{{ c.email }} · aprobador</span></span
                                >
                                <button
                                    type="button"
                                    class="text-xs font-medium text-danger underline"
                                    :aria-label="`Quitar a ${c.email}`"
                                    @click="revoke(b, c)"
                                    >Quitar</button
                                >
                            </li>
                            <li v-if="b.collaborators.length === 0" class="text-xs text-foreground-muted"
                                >Solo tú apruebas las publicaciones de esta marca.</li
                            >
                        </ul>
                        <form class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="sendInvite(b)">
                            <div class="min-w-0 flex-1">
                                <label
                                    :for="`invite-${b.id}`"
                                    class="block text-xs font-medium text-foreground-secondary"
                                    >Correo del aprobador</label
                                >
                                <input
                                    :id="`invite-${b.id}`"
                                    v-model="invite[b.id]"
                                    type="email"
                                    class="field w-full"
                                    autocomplete="off"
                                    data-testid="invite-email"
                                />
                            </div>
                            <button
                                type="submit"
                                class="btn btn-secondary px-3 py-1.5 text-sm"
                                :disabled="busy"
                                data-testid="invite-send"
                                >Invitar</button
                            >
                        </form>
                    </article>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
