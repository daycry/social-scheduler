import '../css/app.css';
import './bootstrap';

import { createInertiaApp, usePage } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h, provide } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';

import ConfirmDialog from './Components/ConfirmDialog.vue';
import ServerFailureDialog from './Components/ServerFailureDialog.vue';
import { confirmKey, createConfirmState } from './Composables/useConfirm';
import { themeKey, useTheme } from './Composables/useTheme';
import { installBackGuard } from './Composables/backGuard';
import { installNavigationProgress } from './Composables/navigationProgress';
import { announceDownload, installServerErrors } from './Composables/serverErrors';

import { registerPushWorker } from './lib/push';
import { installSessionRoutes } from './lib/sessionRoutes';

void registerPushWorker().catch(() => {});

installBackGuard(); // antes que Inertia: ver backGuard.js
installNavigationProgress(); // sustituye a la barra de Inertia (role="bar" invalido): ver navigationProgress.js
installServerErrors({ showTraces: import.meta.env.DEV });
installSessionRoutes(Ziggy);

const appName = import.meta.env.VITE_APP_NAME || 'Social Scheduler';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        announceDownload(
            resolvePageComponent(
                `./Pages/${name}.vue`,
                import.meta.glob(['./Pages/**/*.vue', '!./Pages/**/Partials/**']),
            ),
        ),
    setup({ el, App, props, plugin }) {
        return createApp({
            setup() {
                const page = usePage();
                provide(
                    themeKey,
                    useTheme(() => (page.props ?? props.initialPage.props).auth?.user?.theme),
                );

                return () => [h(App, props), h(ConfirmDialog), h(ServerFailureDialog)];
            },
        })
            .provide(confirmKey, createConfirmState())
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: false,
});
