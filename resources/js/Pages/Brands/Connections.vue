<script setup>
import { createDateFormatter } from '@/lib/format';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import StatusBadge from '@/Components/StatusBadge.vue';
import CredentialsForm from '@/Components/Connections/CredentialsForm.vue';
import NetworkIcon from '@/Components/NetworkIcon.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();

const props = defineProps({
    brand: Object,
    accounts: Array,
    providers: Array,
    pending: Object,
});

const reconnectDate = computed(() => createDateFormatter(props.brand?.timezone, { day: 'numeric', month: 'long', year: 'numeric' }));

const STATUS = {
    activa: { label: 'Conectada', classes: 'bg-success-soft text-success-ink' },
    requiere_reconexion: { label: 'Requiere reconexión', classes: 'bg-warning-soft text-warning-ink' },
    desconectada: { label: 'Desconectada', classes: 'bg-surface-hover text-foreground-muted' },
};

// Una tarjeta por red (como la barra lateral de Analytics en ui-reference.md): cuentas conectadas o «+».
const networks = computed(() =>
    props.providers.map((p) => ({
        ...p,
        accounts: props.accounts.filter((a) => a.network === p.network),
    })),
);

// El OAuth se inicia por POST (CSRF); el servidor responde con Inertia::location hacia la red externa.
const connect = (provider, rerequest = false) =>
    router.post(route('brands.connections.connect', { brand: props.brand.id, provider }), rerequest ? { rerequest: 1 } : {});

const disconnect = async (account) => {
    const target = route('brands.connections.destroy', { brand: props.brand.id, account: account.id });
    const heading = `¿Desconectar ${account.network_label} «${account.name}»?`;
    let message = `${heading} Se eliminarán sus credenciales.`;
    if (account.network === 'youtube') {
        message = `${heading} Se eliminarán las credenciales, el histórico de estadísticas, los comentarios con sus notas, etiquetas y respuestas, los competidores y los informes y exportaciones que incluyen el canal. Para renovar el acceso sin borrar estos datos, usa «Reconectar».`;
        if (account.shared_channel_brands?.length) {
            message += ` El canal sigue conectado en ${account.shared_channel_brands.join(', ')}; para retirar el acceso en Google desconéctalo también allí.`;
        }
    }
    if (await ask({ message, confirmLabel: 'Desconectar cuenta' })) router.delete(target);
};

const toggleDirectPost = (account, enabled) =>
    router.patch(route('brands.connections.direct-post', { brand: props.brand.id, account: account.id }), { enabled }, { preserveScroll: true });

// Pinterest: vuelve a leer los tableros (paginados) por si se han creado otros desde la última lectura.
const refreshingBoards = ref(null);
const refreshBoards = (account) =>
    router.post(route('brands.connections.pinterest-boards.refresh', { brand: props.brand.id, account: account.id }), {}, {
        preserveScroll: true,
        onStart: () => { refreshingBoards.value = account.id; },
        onFinish: () => { refreshingBoards.value = null; },
    });

// Sin preselección: una cuenta de Meta puede gestionar muchas páginas/perfiles y solo se conecta lo que se marque.
const selection = useForm({ keys: [] });
const confirmSelection = () => selection.post(route('brands.connections.select', props.brand.id));
const discardPending = () => router.delete(route('brands.connections.pending.discard', props.brand.id));
</script>

<template>
    <Head :title="`Conexiones · ${brand.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-bold text-foreground-strong">Conexiones · {{ brand.name }}</h1>
                <div class="flex items-center gap-4 text-sm">
                    <Link :href="route('canva.index', brand.id)" class="link" data-testid="canva-link">Canva</Link>
                    <Link :href="route('brands.show', brand.id)" class="link">Volver a la marca</Link>
                </div>
            </div>
        </template>

        <div>
            <div class="max-w-4xl space-y-5">
                <!-- Elección de cuentas tras un OAuth que devolvió varias (p. ej. Páginas de Meta). Hasta confirmar no se conecta nada. -->
                <section
                    v-if="pending"
                    id="eleccion-cuentas"
                    class="card space-y-3 border-2 border-warning-outline bg-warning-soft p-6"
                    aria-labelledby="eleccion-cuentas-titulo"
                >
                    <h2 id="eleccion-cuentas-titulo" class="font-semibold text-warning-ink"
                        >Falta un paso: elige qué cuentas conectar</h2
                    >
                    <p class="text-sm text-warning-ink">
                        La red ha devuelto varias cuentas. Marca las que pertenezcan a esta marca y pulsa «Conectar
                        seleccionadas»; hasta entonces no se conecta ninguna.
                    </p>
                    <label
                        v-for="c in pending.candidates"
                        :key="c.key"
                        class="flex items-center gap-3 text-sm text-foreground-secondary"
                    >
                        <input
                            v-model="selection.keys"
                            type="checkbox"
                            :value="c.key"
                            class="rounded border-control-border"
                        />
                        <span class="font-medium">{{ c.network_label }}</span>
                        <span>{{ c.name }}</span>
                        <span v-if="c.username" class="text-foreground-subtle">@{{ c.username }}</span>
                        <span v-if="c.missing_scopes && c.missing_scopes.length" class="text-xs text-warning-ink">
                            Faltan permisos para publicar: {{ c.missing_scopes.join(', ') }}
                        </span>
                    </label>
                    <div class="flex flex-wrap items-center gap-3">
                        <PrimaryButton
                            :disabled="selection.processing || selection.keys.length === 0"
                            @click="confirmSelection"
                        >
                            Conectar seleccionadas
                        </PrimaryButton>
                        <button type="button" class="link text-sm" @click="discardPending">Descartar</button>
                    </div>
                </section>

                <section v-for="n in networks" :key="n.network" class="card p-6" :data-network="n.network">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="flex items-center gap-2.5 font-semibold text-foreground-strong"
                            ><NetworkIcon :network="n.network" />{{ n.label }}</h2
                        >
                        <CredentialsForm
                            v-if="n.available && n.auth_kind === 'credentials'"
                            :brand-id="brand.id"
                            :provider="n.provider"
                            :label="n.label"
                            :fields="n.fields"
                            :intro="n.intro"
                        />
                        <SecondaryButton v-else-if="n.available" type="button" @click="connect(n.provider)"
                            >+ Conectar</SecondaryButton
                        >
                        <span v-else class="text-xs text-foreground-subtle">No disponible</span>
                    </div>

                    <p v-if="n.accounts.length === 0" class="mt-3 text-sm text-foreground-subtle"
                        >Sin cuentas conectadas.</p
                    >

                    <ul v-else class="mt-3 divide-y divide-border-subtle">
                        <li
                            v-for="a in n.accounts"
                            :key="a.id"
                            class="flex flex-wrap items-center justify-between gap-3 py-3"
                            :data-account="a.id"
                        >
                            <div class="min-w-0">
                                <p class="text-sm font-medium break-words text-foreground-strong">
                                    {{ a.name }}
                                    <span v-if="a.username" class="font-normal text-foreground-subtle"
                                        >@{{ a.username }}</span
                                    >
                                </p>
                                <span class="mt-1 inline-block"
                                    ><StatusBadge :status="a.status" :label="STATUS[a.status].label"
                                /></span>
                                <label
                                    v-if="a.network === 'tiktok'"
                                    class="mt-2 flex items-start gap-2 text-xs text-foreground-secondary"
                                >
                                    <input
                                        type="checkbox"
                                        class="mt-0.5 rounded border-control-border"
                                        :checked="a.direct_post"
                                        @change="toggleDirectPost(a, $event.target.checked)"
                                    />
                                    <span>
                                        Publicar directamente (Direct Post)
                                        <span class="block text-foreground-subtle"
                                            >Requiere auditoría aprobada de TikTok. Desactivado: los vídeos se envían
                                            como borrador a tu bandeja y los terminas de publicar en la app.</span
                                        >
                                    </span>
                                </label>
                                <p
                                    v-if="a.network === 'pinterest' && a.status === 'activa'"
                                    class="mt-2 flex flex-wrap items-center gap-2 text-xs text-foreground-muted"
                                    :data-testid="`pinterest-boards-${a.id}`"
                                >
                                    <span
                                        >{{ a.boards_count === 1 ? '1 tablero disponible' : `${a.boards_count ?? 0} tableros disponibles` }}</span
                                    >
                                    <button
                                        type="button"
                                        class="link"
                                        :disabled="refreshingBoards === a.id"
                                        :aria-busy="refreshingBoards === a.id"
                                        @click="refreshBoards(a)"
                                    >
                                        {{ refreshingBoards === a.id ? 'Actualizando…' : 'Actualizar tableros' }}
                                    </button>
                                </p>
                                <p
                                    v-if="a.network === 'pinterest' && a.boards_partial"
                                    class="mt-1 text-xs text-warning-ink"
                                    role="status"
                                    :data-testid="`pinterest-boards-partial-${a.id}`"
                                >
                                    Mostrando {{ a.boards_count }} tableros, pero hay más; si no ves tu tablero,
                                    indícalo por su id en el compositor.
                                </p>
                                <p
                                    v-if="a.reconnect_before && a.status === 'activa'"
                                    class="mt-1 text-xs text-warning-ink"
                                    data-testid="reconnect-before"
                                >
                                    Reconecta antes del
                                    {{ reconnectDate(a.reconnect_before) }}: {{ a.reconnect_message }} Mientras tanto
                                    sigue publicando.
                                </p>
                                <p v-if="a.status === 'requiere_reconexion'" class="mt-1 text-xs text-warning-ink">
                                    Las publicaciones programadas se conservan, pero no se enviarán hasta que
                                    reconectes<template v-if="a.auth_kind === 'credentials'">
                                        (pulsa «+ Conectar» con credenciales nuevas)</template
                                    >.
                                    <span v-if="a.last_error">({{ a.last_error }})</span>
                                </p>
                            </div>
                            <div class="flex items-center gap-3 text-sm">
                                <button
                                    v-if="(a.network === 'youtube' || a.status !== 'activa') && a.auth_kind !== 'credentials'"
                                    type="button"
                                    class="link"
                                    @click="connect(a.provider, a.provider === 'meta')"
                                >
                                    {{ a.network === 'youtube' || a.status === 'requiere_reconexion' ? 'Reconectar' : 'Conectar de nuevo' }}
                                </button>
                                <button
                                    v-if="a.status !== 'desconectada'"
                                    type="button"
                                    class="font-medium text-danger hover:underline"
                                    @click="disconnect(a)"
                                >
                                    Desconectar
                                </button>
                            </div>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
