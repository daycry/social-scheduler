const vue = require('eslint-plugin-vue');

/** Lo que da el navegador y usa la interfaz, más las rutas que vuelca `@routes`. */
const globals = [
    'AbortController AbortSignal Blob DOMException DOMMatrix Element File FontFace FormData HTMLElement',
    'HTMLInputElement HTMLSelectElement Headers IntersectionObserver Node Notification ResizeObserver SVGElement',
    'SVGSVGElement TextDecoder TextEncoder URL URLSearchParams XMLHttpRequest atob btoa cancelAnimationFrame',
    'clearInterval clearTimeout console crypto document fetch getComputedStyle history localStorage location',
    'navigator performance requestAnimationFrame sessionStorage setInterval setTimeout window',
    'Ziggy route',
].flatMap((names) => names.split(' '));

module.exports = [
    ...vue.configs['flat/essential'],
    {
        // Errores probables, los mismos en componentes y en módulos.
        files: ['resources/js/**/*.{js,vue}'],
        languageOptions: { globals: Object.fromEntries(globals.map((name) => [name, 'readonly'])) },
        rules: {
            eqeqeq: ['error', 'always', { null: 'ignore' }],
            'no-cond-assign': 'error',
            'no-const-assign': 'error',
            'no-dupe-else-if': 'error',
            'no-dupe-keys': 'error',
            'no-empty': 'error',
            'no-fallthrough': 'error',
            'no-redeclare': 'error',
            'no-self-assign': 'error',
            'no-undef': 'error',
            'no-unreachable': 'error',
            'no-unsafe-optional-chaining': 'error',
            // `const { transition: ignored, ...source } = page` es la forma de copiar sin una clave.
            'no-unused-vars': ['error', { ignoreRestSiblings: true }],
            'no-useless-assignment': 'error',
            'no-useless-catch': 'error',
            'no-useless-escape': 'error',
            'no-var': 'error',
            'prefer-const': 'error',
        },
    },
    {
        files: ['resources/js/Components/**/*.vue'],
        rules: {
            'vue/multi-word-component-names': [
                'error',
                { ignores: ['Checkbox', 'Dropdown', 'Icon', 'Inspector', 'Modal'] },
            ],
        },
    },
    {
        // Inertia identifica las páginas por su ruta de archivo.
        files: ['resources/js/Pages/**/*.vue'],
        rules: { 'vue/multi-word-component-names': 'off' },
    },
];
