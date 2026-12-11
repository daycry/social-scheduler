import test from 'node:test';
import assert from 'node:assert/strict';
import { uploadMedia, fieldErrorDetails } from '../../resources/js/lib/http.js';

for (const mode of ['local', 'single']) {
    test('reintentar el audio conserva la reserva y la transferencia ' + mode, async () => {
        const requests = [];
        const replies = [
            Response.json({
                asset: { id: 'audio' },
                upload: { mode, url: mode === 'local' ? '/bytes' : 'https://storage.invalid/signed' },
            }),
            ...(mode === 'single' ? [new Response(null, { status: 200 })] : []),
            Response.json({ message: 'Validación pendiente' }, { status: 503 }),
            Response.json({ asset: { id: 'audio', status: 'listo' } }),
        ];
        const options = {
            storeUrl: '/marca/resources/uploads?folder_id=carpeta',
            completeUrl: () => '/audio/complete',
            fetchImpl: async (url, init) => {
                requests.push({ url, ...init });
                return replies.shift();
            },
        };
        let resume;
        await assert.rejects(uploadMedia(new File(['tono'], 'voz.wav', { type: 'audio/wav' }), options), (error) => {
            resume = error.resume;
            return error.status === 503;
        });
        assert.equal((await resume()).id, 'audio');
        assert.equal(requests.filter((req) => req.method === 'PUT').length, 1);
        assert.equal(requests[0].url, options.storeUrl);
        assert.equal(requests[1].credentials, mode === 'local' ? 'same-origin' : 'omit');
        if (mode === 'single') assert.equal(requests[1].headers.has('X-XSRF-TOKEN'), false);
        assert.equal(requests.at(-1).url, '/audio/complete');
    });
}
test('el audio inválido conserva los detalles y libera la reserva sin proponer validar otra vez', async () => {
    const replies = [
        Response.json({ asset: { id: 'audio' }, upload: { mode: 'local', url: '/bytes' } }),
        Response.json({ errors: { file: ['Audio no válido.'] } }, { status: 422 }),
    ];
    await assert.rejects(
        uploadMedia(new File(['tono'], 'voz.wav', { type: 'audio/wav' }), {
            storeUrl: '/uploads',
            errorDetails: fieldErrorDetails,
            fetchImpl: async () => replies.shift(),
        }),
        (error) => error.message === 'Audio no válido.' && !error.resume,
    );
});
test('Studio media preparation preserves typed field details in the displayed message', async (t) => {
    const { StudioApiError, uploadStudioFile } = await import('../../resources/js/Studio/api.js');
    const previousRoute = globalThis.route;
    globalThis.route = () => '/media';
    t.after(() => {
        if (previousRoute === undefined) delete globalThis.route;
        else globalThis.route = previousRoute;
    });
    const errors = { name: ['Nombre no válido.'], mime: ['Formato no admitido.'] };
    t.mock.method(globalThis, 'fetch', async () =>
        Response.json({ message: 'Nombre no válido. (and 1 more)', errors }, { status: 422 }),
    );

    await assert.rejects(uploadStudioFile(new File(['data'], 'test.png', { type: 'image/png' })), (error) => {
        assert.ok(error instanceof StudioApiError);
        assert.equal(error.status, 422);
        assert.deepEqual(error.errors, errors);
        assert.equal(error.message, 'Nombre no válido. Formato no admitido.');
        return true;
    });
});

test('Studio media completion displays all validation details', async (t) => {
    const { StudioApiError, uploadStudioFile } = await import('../../resources/js/Studio/api.js');
    const previousRoute = globalThis.route;
    globalThis.route = (name, id) => (name === 'media.store' ? '/media' : '/media/' + id + '/complete');
    t.after(() => {
        if (previousRoute === undefined) delete globalThis.route;
        else globalThis.route = previousRoute;
    });
    const errors = { parts: ['Falta una parte.'], file: ['Formato no válido.'] };
    const replies = [
        Response.json({ asset: { id: 7 }, upload: { mode: 'single', url: 'https://storage.invalid/asset' } }),
        new Response(null, { status: 200 }),
        Response.json({ message: 'Falta una parte. (and 1 more)', errors }, { status: 422 }),
    ];
    t.mock.method(globalThis, 'fetch', async () => replies.shift());

    await assert.rejects(uploadStudioFile(new File(['data'], 'test.png', { type: 'image/png' })), (error) => {
        assert.ok(error instanceof StudioApiError);
        assert.equal(error.status, 422);
        assert.equal(error.message, 'Falta una parte. Formato no válido.');
        return true;
    });
    assert.equal(replies.length, 0);
});
