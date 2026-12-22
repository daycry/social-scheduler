<script setup>
import BaseDialog from '@/Components/BaseDialog.vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { setBackHandler } from '@/Composables/backGuard';

/**
 * Confirmación al salir con cambios sin guardar:
 *  - navegación de Inertia (Cerrar, enlaces): se intercepta con `router.on('before')` y se pregunta en un diálogo propio;
 *  - botón Atrás / gesto de volver: Inertia gestiona `popstate` sin evento `before`, así que se escucha `popstate` con un listener
 *    instalado antes que el de Inertia (`backGuard.js`), se detiene su propagación, se deshace el retroceso (`history.go(1)`) y se pregunta; confirmar repite `history.back()`;
 *  - cierre o recarga de la pestaña: `beforeunload`.
 *  - «Salir» (cerrar la sesión), que es un POST: al confirmar se repite con su método.
 * Protege los cambios y las subidas activas. Guardar, publicar o eliminar usan también una visita distinta de GET, y una recarga parcial
 * que conserva el estado (paginar una lista de la misma pantalla) no saca de la página. Volver a pedir la misma dirección monta la
 * página de nuevo: conserva los datos del servidor, pero cancela las subidas.
 */
const props = defineProps({
    dirty: Boolean,
    transferring: Boolean, // archivos subiendo o importándose
    place: { type: String, default: 'en esta página' }, // «en esta publicación», «en este sitio»…
    transferWarning: { type: String, default: 'Hay archivos subiendo o importándose. Si sales ahora, no se añadirán a la publicación.' },
});
const needsGuard = computed(() => props.dirty || props.transferring);

const BACK = '__back__';
const pending = ref(null); // visita que se quería hacer, { url, method } (o BACK si fue el botón Atrás)
let leaving = false;
let opener = null;
let removeBefore = null;
let restoring = false; // el `popstate` provocado por `history.go(1)` no se trata como un Atrás del usuario

const samePage = (url) => {
    try {
        const target = new URL(url, window.location.href);
        return target.pathname === window.location.pathname && target.search === window.location.search;
    } catch {
        return true;
    }
};

const isLogout = (visit) => visit.method === 'post' && visit.url.pathname === new URL(route('logout'), window.location.href).pathname;
const staysHere = (visit) =>
    visit.preserveState === true ? visit.only.length > 0 || samePage(visit.url) : !props.transferring && samePage(visit.url);
const leavesPage = (visit) => isLogout(visit) || (visit.method === 'get' && !staysHere(visit));

const onBefore = (event) => {
    const visit = event.detail.visit;
    if (leaving || !needsGuard.value || !leavesPage(visit)) return;
    opener = document.activeElement;
    pending.value = { url: visit.url.toString(), method: visit.method };
    return false; // cancela la visita
};

const onPopState = (event) => {
    if (restoring) {
        restoring = false;
        event.stopImmediatePropagation();
        return;
    }
    if (leaving || !needsGuard.value) return;
    event.stopImmediatePropagation(); // Inertia no llega a cambiar de página
    restoring = true;
    history.go(1); // deshace el retroceso: la URL y el formulario siguen como estaban
    opener = document.activeElement;
    pending.value = BACK;
};

const onBeforeUnload = (event) => {
    if (leaving || !needsGuard.value) return;
    event.preventDefault();
    event.returnValue = '';
};

const stay = () => {
    pending.value = null;
};
const leave = () => {
    const visit = pending.value;
    leaving = true;
    pending.value = null;
    if (visit === BACK) {
        history.back();
        return;
    }
    // Si la visita falla o se cancela, `leaving` vuelve a false para seguir protegiendo el formulario.
    router.visit(visit.url, {
        method: visit.method,
        onCancel: () => (leaving = false),
        onError: () => (leaving = false),
        onFinish: () => (leaving = false),
    });
};

onMounted(() => {
    removeBefore = router.on('before', onBefore);
    window.addEventListener('beforeunload', onBeforeUnload);
    setBackHandler(onPopState);
});
onBeforeUnmount(() => {
    removeBefore?.();
    window.removeEventListener('beforeunload', onBeforeUnload);
    setBackHandler(null);
});
</script>

<template>
    <BaseDialog
        v-if="pending"
        :open="Boolean(pending)"
        :return-focus-to="opener"
        role="alertdialog"
        aria-labelledby="unsaved-title"
        aria-describedby="unsaved-desc"
        class="m-auto w-[calc(100vw_-_2rem)] max-w-md rounded-lg border-0 bg-surface p-5 shadow-xl backdrop:bg-overlay-strong/50"
        data-testid="unsaved-guard"
        @close="stay"
    >
        <h2 id="unsaved-title" class="text-lg font-semibold text-foreground-strong">¿Salir sin guardar?</h2>
        <p
            id="unsaved-desc"
            class="mt-2 text-sm text-foreground-secondary"
            >{{ transferring ? transferWarning : `Tienes cambios sin guardar ${place}. Si sales ahora, se perderán.` }}</p
        >
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button data-dialog-initial-focus type="button" class="btn btn-primary" @click="stay"
                >Seguir editando</button
            >
            <button type="button" class="btn btn-secondary" @click="leave">Salir sin guardar</button>
        </div>
    </BaseDialog>
</template>
