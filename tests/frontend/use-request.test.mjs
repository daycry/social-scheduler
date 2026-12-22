import test from 'node:test';
import assert from 'node:assert/strict';
import { ref } from 'vue';
import { HttpError } from '../../resources/js/lib/http.js';
import { useRequest } from '../../resources/js/Composables/useRequest.js';

test('una acción en curso marca la espera, borra el fallo anterior y no admite otra a la vez', async () => {
    const { busy, error, run } = useRequest();
    error.value = 'Fallo anterior';
    let finish;
    const first = run(() => new Promise((resolve) => { finish = resolve; }));
    assert.equal(busy.value, true);
    assert.equal(error.value, '');

    let repeated = false;
    assert.equal(await run(() => { repeated = true; }), false);
    assert.equal(repeated, false);

    finish();
    assert.equal(await first, true);
    assert.equal(busy.value, false);
});

test('un fallo deja su mensaje, avisa a la pantalla y libera la acción', async () => {
    const { busy, error, run } = useRequest();
    const failure = new HttpError('El diseño ha cambiado.', 409);
    const seen = [];
    assert.equal(await run(() => { throw failure; }, (reason) => seen.push([reason, busy.value])), false);
    assert.equal(error.value, 'El diseño ha cambiado.');
    assert.deepEqual(seen, [[failure, true]]);
    assert.equal(busy.value, false);
});

test('la pantalla puede cambiar el mensaje y compartir el aviso entre acciones', async () => {
    const error = ref('');
    const save = useRequest({ error });
    const load = useRequest({ error });
    await save.run(() => Promise.reject(new HttpError('Mensaje del servidor', 422)), () => { error.value = 'Revisa los campos.'; });
    assert.equal(load.error.value, 'Revisa los campos.');
    assert.notEqual(save.busy, load.busy);
    await load.run(async () => {});
    assert.equal(save.error.value, '');
});
