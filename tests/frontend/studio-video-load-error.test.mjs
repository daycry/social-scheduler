import assert from 'node:assert/strict';
import test from 'node:test';
import { elementToFabric } from '../../resources/js/Studio/canvas.js';

const id = '019c0000-0000-7000-8000-000000000001';

test('un vídeo sin nombre que no carga rechaza y nombra el recurso', { timeout: 5000 }, async () => {
    const previous = globalThis.document;
    globalThis.document = {
        createElement: () =>
            Object.assign(new EventTarget(), {
                load() {
                    this.dispatchEvent(new Event('error'));
                },
                pause() {},
                removeAttribute() {},
            }),
    };
    try {
        const element = { id: 'clip', type: 'video', asset_id: id, x: 0, y: 0, width: 100, height: 100 };
        const assets = [{ id, kind: 'video', status: 'listo', preview_url: '/clip.mp4' }];
        await assert.rejects(elementToFabric(element, { assets }), {
            name: 'StudioDocumentError',
            message: `No se pudo cargar el vídeo ${id}.`,
        });
    } finally {
        if (previous === undefined) delete globalThis.document;
        else globalThis.document = previous;
    }
});
