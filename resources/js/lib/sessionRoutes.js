import { router } from '@inertiajs/vue3';

/**
 * Sin sesión, el HTML solo trae las rutas públicas (`config/ziggy.php`). Al entrar en la cuenta Inertia no recarga la página: la visita avisa
 * al servidor de que faltan las demás y se añaden antes de pintar.
 * @param {Pick<import('ziggy-js').Config, 'routes'>} ziggy
 */
export function installSessionRoutes(ziggy) {
    const stops = [
        router.on('before', ({ detail: { visit } }) => {
            // Cerrar sesión solo se ofrece con sesión: si falta su ruta, faltan todas.
            if (!('logout' in ziggy.routes)) visit.headers['X-Guest-Routes'] = '1';
        }),
        router.on('beforeUpdate', ({ detail: { page } }) => {
            const { sessionRoutes } = page.props;
            if (!sessionRoutes) return;
            Object.assign(ziggy.routes, sessionRoutes);
            delete page.props.sessionRoutes; // no hace falta en el historial del navegador
        }),
    ];

    return () => stops.forEach((stop) => stop());
}
