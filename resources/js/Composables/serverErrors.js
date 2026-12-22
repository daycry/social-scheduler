import { HttpNetworkError } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';
import { ref, shallowRef } from 'vue';

/** @typedef {{ title: string, message: string, reload?: boolean }} ServerFailure */

/** Motivo por el que el servidor rechazó una acción que no tiene formulario propio (botones y menús). Lo pintan los layouts. */
export const actionError = ref('');
/** Respuesta que no es una página de la aplicación (sesión caducada, sin permiso, error interno…) o corte de red. Lo pinta `ServerFailureDialog`. */
export const serverFailure = shallowRef(/** @type {ServerFailure | null} */ (null));

/** @type {Record<number, ServerFailure>} */
const FAILURES = {
    403: {
        title: 'No tienes permiso',
        message: 'Tu cuenta no puede hacer esto. Si crees que es un error, habla con quien gestiona la marca.',
    },
    404: { title: 'No se ha encontrado', message: 'Lo que buscas ya no existe o no tienes acceso.' },
    413: { title: 'El envío es demasiado grande', message: 'Reduce el tamaño de los archivos e inténtalo de nuevo.' },
    419: {
        title: 'La sesión ha caducado',
        message: 'Recarga la página para continuar. Si tienes texto sin guardar, cópialo antes.',
        reload: true,
    },
    429: { title: 'Demasiados intentos', message: 'Espera un momento y vuelve a probar.' },
    503: {
        title: 'Servicio no disponible',
        message: 'Estamos haciendo tareas de mantenimiento. Vuelve a probar en unos minutos.',
    },
};
/** @type {ServerFailure} */
const UNKNOWN = {
    title: 'No se pudo completar la acción',
    message: 'Ha fallado algo en el servidor. Comprueba si el cambio se ha guardado antes de repetirlo.',
};
/** @type {ServerFailure} */
const OFFLINE = { title: 'No se pudo conectar', message: 'Revisa tu conexión e inténtalo de nuevo.' };

/**
 * @param {{ status: number, headers?: Record<string, unknown>, data?: unknown }} response
 * @returns {ServerFailure}
 */
function describeFailure({ status, headers = {}, data }) {
    const seconds = Number(headers['retry-after']);
    if (status === 429 && seconds > 0)
        return {
            ...FAILURES[429],
            message: `Espera ${seconds} ${seconds === 1 ? 'segundo' : 'segundos'} y vuelve a probar.`,
        };
    // Las validaciones y conflictos que responden en JSON ya traen un mensaje escrito para la persona.
    const message =
        [409, 422].includes(status) && data && typeof data === 'object' && 'message' in data ? data.message : null;
    if (typeof message === 'string' && message) return { title: UNKNOWN.title, message };
    return FAILURES[status] ?? UNKNOWN;
}

/** @type {ServerFailure} */
export const DOWNLOAD_FAILURE = {
    title: 'No se pudo abrir',
    message: 'Revisa tu conexión y vuelve a probar, o recarga la página. Si tienes texto sin guardar, cópialo antes.',
    reload: true,
};

/** @type {ServerFailure} */
const NEW_VERSION = {
    title: 'Hay una versión nueva',
    message: 'Recarga la página para ver los datos al día. Si tienes texto sin guardar, cópialo antes.',
    reload: true,
};

/** Una página de la aplicación con estado de error (la pantalla de OAuth) se pinta: ella misma explica el fallo. @param {{ headers: object }} response */
const isAppPage = ({ headers }) => 'x-inertia' in headers;

/**
 * Opciones de una visita cuyos fallos no se anuncian: un sondeo, que lo vuelve a intentar en su siguiente vuelta, o una visita que
 * explica sus propios fallos en la página.
 * Inertia conserva en la visita la marca `silent`, aunque su tipo no la declare: la usa `announceDownload`.
 * @template {object} T
 * @param {T} options
 */
export const silent = (options) => ({
    ...options,
    silent: true,
    onHttpException: isAppPage,
    /** Un error de programación no es un fallo de red: tiene que llegar a la consola. @param {Error} error */
    onNetworkError: (error) => !(error instanceof HttpNetworkError || failedDownloads.has(error)),
});

/** @typedef {import('@inertiajs/core').GlobalEventsMap['start']['details']['visit']} Visit */

/** Visitas sin terminar: ni la descarga del código de una página ni el evento `location` dicen de qué visita son. @type {Set<Visit>} */
const running = new Set();

/** Fallos de descarga que ya ha tratado `announceDownload`. @type {WeakSet<object>} */
const failedDownloads = new WeakSet();

/**
 * Explica que no se ha podido descargar el código de una página (corte de red o versión nueva publicada): sin aviso, el clic no haría nada.
 * Una visita `silent` lo explica en su propia página.
 * @template T
 * @param {Promise<T>} download
 */
export const announceDownload = (download) =>
    download.catch((error) => {
        if (![...running].some((visit) => !visit.async && 'silent' in visit)) serverFailure.value = DOWNLOAD_FAILURE;
        failedDownloads.add(error);
        throw error;
    });

/**
 * Un solo sitio para los fallos del servidor en las visitas de Inertia:
 *  - `page.props.errors` de una acción sin `onError` (los formularios tienen el suyo y pintan cada error junto a su campo);
 *  - respuestas que no son de Inertia, que si no abrirían la página de error dentro de un modal sin nombre;
 *  - cortes de red;
 *  - versión nueva publicada: Inertia recarga la página al navegar, pero abandona en silencio las recargas en segundo plano.
 * Las visitas `silent` no interrumpen; una recarga que ha pedido la persona sí avisa.
 * @param {{ showTraces?: boolean }} [options] En desarrollo interesa ver la traza de Laravel de un error interno.
 */
export function installServerErrors({ showTraces = false } = {}) {
    let ownErrors = true; // quien inició la última visita se ocupa de sus errores
    let newVersionAnnounced = false;

    const stops = [
        router.on('before', ({ detail: { visit } }) => {
            if (visit.async) return;
            // Inertia conserva en la visita el `onError` de quien la pidió, aunque su tipo no lo declare.
            ownErrors = visit.method === 'get' || Boolean(/** @type {{ onError?: unknown }} */ (visit).onError);
            actionError.value = '';
        }),
        router.on('start', ({ detail: { visit } }) => {
            running.add(visit);
            // Una recarga anterior a la acción traería datos ya superados si respondiera después que ella.
            if (!visit.async && !visit.only.length && visit.url.href !== window.location.href)
                router.cancelAll({ sync: false, prefetch: false });
        }),
        router.on('finish', ({ detail: { visit } }) => {
            running.delete(visit);
        }),
        router.on('location', ({ detail: { versionChange } }) => {
            const reloads = [...running].filter((visit) => visit.async);
            if (!versionChange || reloads.length === 0) return;
            // Un sondeo se repite: avisa una vez. Una recarga pedida por la persona avisa siempre.
            if (newVersionAnnounced && reloads.every((visit) => 'silent' in visit)) return;
            newVersionAnnounced = true;
            serverFailure.value = NEW_VERSION;
        }),
        // El aviso es de la página donde se pulsó: al cambiar de dirección (también con Atrás) ya no procede.
        router.on('navigate', () => {
            actionError.value = '';
        }),
        router.on('error', ({ detail: { errors } }) => {
            if (!ownErrors) actionError.value = [...new Set(Object.values(errors).flat())].join(' ');
        }),
        router.on('httpException', (event) => {
            const { response } = event.detail;
            if (isAppPage(response)) return;
            if (showTraces && response.status >= 500) return;
            event.preventDefault();
            serverFailure.value = describeFailure(response);
        }),
        router.on('networkError', (event) => {
            const { error } = event.detail;
            if (failedDownloads.has(error)) return event.preventDefault();
            if (!(error instanceof HttpNetworkError)) return;
            event.preventDefault();
            serverFailure.value = OFFLINE;
        }),
    ];

    return () => stops.forEach((stop) => stop());
}
