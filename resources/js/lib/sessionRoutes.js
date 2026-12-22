import { router } from '@inertiajs/vue3';

/** Si una entrada del historial es de una página que se vio con sesión. @param {{ page?: { props?: { auth?: { user?: unknown } } } } | null} state */
const isPrivate = (state) => Boolean(state?.page?.props?.auth?.user);

/**
 * Sin sesión, el HTML solo trae las rutas públicas (`config/ziggy.php`). Al entrar en la cuenta Inertia no recarga la página: la visita avisa
 * al servidor de que faltan las demás y se añaden antes de pintar. Con Atrás y Adelante Inertia pinta lo guardado sin preguntar al servidor:
 * una página privada se vuelve a pedir, y sin sesión acaba en el acceso.
 * Se instala antes que Inertia, para llegar primero a `popstate`.
 * @param {Pick<import('ziggy-js').Config, 'routes'>} ziggy
 * @param {{ reload?: () => void }} [options]
 */
export function installSessionRoutes(ziggy, { reload = () => window.location.reload() } = {}) {
    // Cerrar sesión solo se ofrece con sesión: si falta su ruta, faltan todas.
    const onlyPublic = () => !('logout' in ziggy.routes);
    /** @param {PopStateEvent} event */
    const onPopState = (event) => {
        if (!onlyPublic() || !isPrivate(event.state)) return;
        event.stopImmediatePropagation();
        reload();
    };
    window.addEventListener('popstate', onPopState);
    // El navegador ha pedido el documento al volver y el servidor lo ha dado sin sesión: vale ese, no el guardado.
    if (onlyPublic() && isPrivate(window.history.state)) window.history.replaceState(null, '');

    const stops = [
        () => window.removeEventListener('popstate', onPopState),
        router.on('before', ({ detail: { visit } }) => {
            if (onlyPublic()) visit.headers['X-Guest-Routes'] = '1';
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
