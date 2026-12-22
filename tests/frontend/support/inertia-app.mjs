import { window } from './dom.mjs';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { randomUUID } from 'node:crypto';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { build } from 'vite';

/**
 * Monta páginas y componentes reales en un DOM de pruebas, con Vue e Inertia de verdad: solo se sustituye el servidor (`respond`)
 * y el generador de rutas. Sirve para comprobar lo que la persona ve y lo que se envía, no cómo está escrito el fichero.
 */
const root = fileURLToPath(new URL('../../../', import.meta.url));
const source = path.join(root, 'resources/js');

const { default: axios } = await import('axios');
const inertia = await import('@inertiajs/vue3');
const runtime = await import('vue');

let current = { name: 'dashboard', params: {} };
/** `route()` de Ziggy: rutas predecibles (`/nombre/parámetros`) y ruta actual configurable. */
function route(name, params) {
    if (name === undefined) {
        return {
            get params() { return current.params; },
            current: pattern => pattern === undefined ? current.name : new RegExp(`^${pattern.replaceAll('.', '\\.').replaceAll('*', '.*')}$`).test(current.name),
            has: () => true,
        };
    }
    const values = params === undefined || params === null ? [] : typeof params === 'object' ? Object.values(params) : [params];
    return ['', name, ...values.map(encodeURIComponent)].join('/');
}
window.route = globalThis.route = route;

/**
 * Compila ficheros .vue o .js de resources/js y devuelve sus módulos por nombre. `stubs` sustituye ficheros
 * de resources/js (por su ruta relativa) por otro código. */
export async function load(files, stubs = {}) {
    const entry = '\0pruebas';
    files = { confirmation: 'Composables/useConfirm.js', ...files };
    const names = Object.keys(files);
    const result = await build({
        root, configFile: false, logLevel: 'error', publicDir: false,
        resolve: { alias: { '@': source }, preserveSymlinks: true },
        define: { 'import.meta.env.VITE_APP_NAME': '"Pruebas"' },
        plugins: [{
            name: 'pruebas', enforce: 'pre',
            resolveId: id => id === entry ? entry : null,
            load: id => id === entry
                ? names.map(name => `export * as ${name} from ${JSON.stringify('@/' + files[name])};`).join('\n')
                : stubs[path.relative(source, id.split('?')[0]).replaceAll('\\', '/')] ?? null,
        }, vue()],
        build: {
            write: false, minify: false, target: 'node22', assetsInlineLimit: 0,
            rollupOptions: {
                input: entry, preserveEntrySignatures: 'strict',
                external: id => /^(vue|axios|@inertiajs\/|@vue\/)/.test(id),
                output: { format: 'es', codeSplitting: false },
            },
        },
    });
    const { code } = result.output.find(item => item.type === 'chunk');
    const folder = path.join(root, 'storage/framework/cache/pruebas-vue');
    mkdirSync(folder, { recursive: true });
    const file = path.join(folder, `${randomUUID()}.mjs`);
    writeFileSync(file, code);
    try {
        return await import(pathToFileURL(file).href);
    } finally {
        rmSync(file);
    }
}

const brand = { id: 'marca-1', name: 'Marca uno', timezone: 'Europe/Madrid', avatar_url: null };
export const shared = {
    auth: { user: { id: 'u1', name: 'Ana Pérez', email: 'ana@example.test', theme: 'light' } },
    flash: { success: null, error: null }, errors: {}, unreadNotifications: 0, unreadInbox: 0, pendingConnections: [], canViewSystemStatus: false,
    shell: { brands: [brand, { ...brand, id: 'marca-2', name: 'Marca dos' }], currentBrand: brand, accounts: {}, networks: [] },
};

export const settle = async (turns = 6) => {
    for (let i = 0; i < turns; i++) await new Promise(resolve => setTimeout(resolve));
    await runtime.nextTick();
};

/**
 * Arranca una aplicación Inertia real con la página dada. `respond(request)` recibe `{ method, url, data }` y devuelve
 * `{ props }`, `{ component, props }`, `{ status, html }`, `{ offline: true }` o una promesa; sin valor, se repiten las props iniciales.
 * `resolve(componente, nombre)` permite retrasar o hacer fallar la descarga de una página.
 * `beside` añade componentes hermanos de la página, como los diálogos globales de app.js.
 */
export async function visitPage(t, { modules, page, props = {}, pages = {}, url = '/', routeName = 'dashboard', routeParams = {}, respond = () => ({}), confirm = () => true, beside = [], setup = () => {}, resolve = component => component }) {
    current = { name: routeName, params: routeParams };
    window.history.replaceState({}, '', url);
    const requests = [];
    const first = { component: 'Prueba', props: { ...shared, ...props }, url, version: '1', clearHistory: false, encryptHistory: false };
    axios.defaults.adapter = async config => {
        const request = { method: config.method, url: config.url, data: typeof config.data === 'string' ? JSON.parse(config.data) : config.data };
        requests.push(request);
        const answer = await respond(request) ?? {};
        if (answer.offline) throw new axios.AxiosError('Network Error', 'ERR_NETWORK', config, {});
        const status = answer.status ?? 200;
        const response = answer.html === undefined
            ? { data: { ...first, ...answer, url: answer.url ?? url, props: { ...first.props, ...answer.props } }, headers: { 'x-inertia': 'true' } }
            : { data: answer.html, headers: { 'content-type': 'text/html', ...answer.headers } };
        const complete = { ...response, status, statusText: '', config, request: {} };
        if (status < 400) return complete;
        throw Object.assign(new axios.AxiosError('Respuesta de error', 'ERR_BAD_RESPONSE', config, {}, complete), { response: complete });
    };
    const element = document.createElement('div');
    document.body.append(element);
    const asked = [];
    let app;
    await inertia.createInertiaApp({
        id: 'prueba', page: structuredClone(first), progress: false, title: title => title,
        resolve: name => resolve(name === 'Prueba' ? page : (pages[name] ?? page), name),
        setup({ App, props: initial, plugin }) {
            app = runtime.createApp({ render: () => [runtime.h(App, initial), ...beside.map(component => runtime.h(component))] }).use(plugin);
            app.config.globalProperties.route = route;
            app.config.warnHandler = () => {}; // la página recibe también las props compartidas, que no declara
            app.config.errorHandler = error => { throw error; };
            app.provide(modules.confirmation.confirmKey, { pending: runtime.shallowRef(null), ask: options => { asked.push(options); return Promise.resolve(confirm(options)); } });
            setup(app);
            app.mount(element);
        },
    });
    await settle();
    t.after(() => { app.unmount(); element.remove(); });
    const find = selector => element.querySelector(selector);
    const all = selector => [...element.querySelectorAll(selector)];
    // Texto del control tal como lo lee un lector de pantalla: sin los iconos `aria-hidden`.
    const label = node => {
        const copy = node.cloneNode(true);
        for (const icon of copy.querySelectorAll('[aria-hidden="true"]')) icon.remove();
        return copy.textContent.trim();
    };
    const button = (text, scope = element) => [...scope.querySelectorAll('button, a')].find(node => node.getAttribute('aria-label') === text || node.textContent.trim() === text || label(node) === text);
    return {
        element, requests, asked, find, all, button, app,
        text: () => element.textContent.replace(/\s+/g, ' '),
        async click(target) {
            const node = typeof target === 'string' ? button(target) ?? find(target) : target;
            if (!node) throw new Error(`No existe el control ${target}`);
            node.click();
            await settle();
        },
        async fill(target, value) {
            const node = typeof target === 'string' ? find(target) : target;
            if (!node) throw new Error(`No existe el campo ${target}`);
            node.value = value;
            node.dispatchEvent(new window.Event(node.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
            await settle(1);
        },
        async submit(form) { form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true })); await settle(); },
    };
}

export { inertia, runtime, window };
