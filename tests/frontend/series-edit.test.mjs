import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import { computed, ref, watch } from 'vue';
import { HttpError } from '../../resources/js/lib/http.js';
import { useRequest } from '../../resources/js/Composables/useRequest.js';

const source = readFileSync(new URL('../../resources/js/Pages/Series/Index.vue', import.meta.url), 'utf8');
const { descriptor } = parse(source);
const script = compileScript(descriptor, { id: 'series-edit-regression' }).content
    .replace(/^import .*?;\r?$/gm, '')
    .replace('export default', 'return');
const createComponent = new Function('computed', 'ref', 'watch', 'usePage', 'dateIn', 'router', 'route', 'useConfirm', 'requestJson', 'useRequest',
    'AuthenticatedLayout', 'FormField', 'EmptyState', 'StatusBadge', 'Head', 'Link', script);

function setup() {
    const pending = Promise.withResolvers();
    const calls = [];
    const component = createComponent(
        computed, ref, watch, () => ({ props: {} }), () => '2026-12-10', { reload: options => calls.push(['reload', options]) },
        (_, value) => String(value), () => () => false,
        (...args) => { calls.push(args); return pending.promise; },
        useRequest, {}, {}, {}, {}, {}, {},
    );
    const state = component.setup({ brands: [], series: [] }, { expose() {} });
    const first = { id: 71, text: 'Serie A', time_local: '09:00' };
    const second = { id: 72, text: 'Serie B', time_local: '18:00' };
    state.startEdit(first);
    return { state, first, second, pending, calls };
}

test('a late series validation error never marks fields in another editor', async () => {
    const { state, first, second, pending, calls } = setup();
    const saving = state.saveEdit(first);
    state.startEdit(second);
    pending.reject(new HttpError('Texto demasiado largo', 422, { message: 'Revisa la serie A', errors: { text: ['Texto demasiado largo'] } }));
    await saving;

    assert.equal(state.editing.value, 72);
    assert.equal(state.edit.value.text, 'Serie B');
    assert.equal(state.editErrors.value.text, undefined);
    assert.equal(state.error.value, 'Revisa la serie A');
    assert.equal(state.busy.value, false);
    assert.equal(calls.length, 1);
});

test('a successful save reloads the series without closing a reopened editor for that series', async () => {
    const { state, first, pending, calls } = setup();
    const saving = state.saveEdit(first);
    state.startEdit(first);
    state.edit.value.text = 'Borrador nuevo';
    pending.resolve({});
    await saving;

    assert.equal(state.editing.value, 71);
    assert.equal(state.edit.value.text, 'Borrador nuevo');
    assert.match(state.message.value, /Serie actualizada/);
    assert.deepEqual(calls.at(-1), ['reload', { preserveScroll: true, only: ['series'] }]);
});

test('a series validation error remains attached to its unchanged editor', async () => {
    const { state, first, pending } = setup();
    const saving = state.saveEdit(first);
    pending.reject(new HttpError('Hora inválida', 422, { message: 'Revisa los datos', errors: { time_local: ['Hora inválida'] } }));
    await saving;

    assert.equal(state.editing.value, 71);
    assert.equal(state.editErrors.value.time_local, 'Hora inválida');
});
