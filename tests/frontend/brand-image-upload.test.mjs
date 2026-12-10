import assert from 'node:assert/strict';
import test from 'node:test';
import { uploadMedia } from '../../resources/js/lib/http.js';
import { uploadBrandImage } from '../../resources/js/Pages/Brands/brandImageUpload.js';

function fixture(overrides = {}) {
    const calls = [];
    const options = {
        file: { type: 'image/png', size: 100 },
        mimes: ['image/png'],
        maxBytes: 100,
        maxPixels: 100,
        limitHint: 'Imagen fuera de límites.',
        decode: async () => ({ width: 10, height: 10, close: () => calls.push('close') }),
        upload: async () => {
            calls.push('upload');
            return { id: 'nueva' };
        },
        filterAsset: () => true,
        attach: async (id) => {
            calls.push(['attach', id]);
            return { id };
        },
        remove: async (id) => {
            calls.push(['remove', id]);
        },
        ...overrides,
    };
    return { calls, run: () => uploadBrandImage(options) };
}

test('valida MIME y bytes antes de decodificar o subir', async () => {
    for (const file of [
        { type: 'image/gif', size: 1 },
        { type: 'image/png', size: 101 },
    ]) {
        const { run, calls } = fixture({ file });
        await assert.rejects(run, /fuera de límites/);
        assert.deepEqual(calls, []);
    }
});

test('comprueba los píxeles antes de subir y libera el bitmap incluso en el límite', async () => {
    const { run, calls } = fixture({ maxPixels: 99 });
    await assert.rejects(run, /fuera de límites/);
    assert.deepEqual(calls, ['close']);
    const valid = fixture();
    assert.deepEqual(await valid.run(), { id: 'nueva' });
    assert.deepEqual(valid.calls, ['close', 'upload', ['attach', 'nueva']]);
});

test('un logotipo sin límite de píxeles usa los formatos de subida sin decodificar', async () => {
    const { run, calls } = fixture({
        maxPixels: undefined,
        file: { type: 'image/gif', size: 1 },
        mimes: ['image/gif'],
    });
    await run();
    assert.deepEqual(calls, ['upload', ['attach', 'nueva']]);
});

test('un rechazo tras subir borra únicamente el nuevo medio y comunica el error', async () => {
    for (const options of [
        { filterAsset: () => false },
        {
            attach: async () => {
                throw Error('Vínculo rechazado');
            },
        },
        {
            upload: async (_file, onInitiated) => {
                onInitiated('nueva');
                throw Error('Rechazada');
            },
        },
    ]) {
        const { run, calls } = fixture(options);
        await assert.rejects(run, /fuera de límites|Vínculo rechazado|Rechazada/);
        assert.deepEqual(calls.at(-1), ['remove', 'nueva']);
    }
});

test('si falla la limpieza muestra ambos motivos', async () => {
    const { run } = fixture({
        filterAsset: () => false,
        remove: async () => {
            throw Error('En uso');
        },
    });
    await assert.rejects(run, /fuera de límites.*En uso/s);
});

test('comunica el UUID reservado aunque el cierre rechace la subida sin devolver el medio', async () => {
    const allocated = [];
    const file = new File(['x'], 'foto.png', { type: 'image/png' });
    await assert.rejects(
        uploadMedia(file, {
            storeUrl: '/media',
            completeUrl: () => '/complete',
            onInitiated: (id) => allocated.push(id),
            fetchImpl: async (url) => {
                if (url === '/media')
                    return Response.json({
                        asset: { id: 'nueva' },
                        upload: { mode: 'single', url: 'https://storage.example.test/nueva' },
                    });
                if (url === '/complete') return new Response(JSON.stringify({ message: 'Rechazada' }), { status: 422 });
                return new Response(null, { status: 200 });
            },
        }),
        /Rechazada/,
    );
    assert.deepEqual(allocated, ['nueva']);
});

test('un fichero ilegible avisa en español antes de reservar un medio', async () => {
    const { run, calls } = fixture({
        decode: async () => {
            throw Error('Image decoding failed');
        },
    });
    await assert.rejects(run, /No se pudieron leer las dimensiones/);
    assert.deepEqual(calls, []);
});
