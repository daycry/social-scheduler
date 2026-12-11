import test from 'node:test';
import assert from 'node:assert/strict';
import { ref } from 'vue';
import { useEditorLibrary } from '../../resources/js/Studio/composables/useEditorLibrary.js';

test('aplicar el kit o restaurar una versión resuelve los nuevos archivos y conserva los de deshacer', async () => {
    const updates = [];
    let reads = 0;
    const library = useEditorLibrary({
        initialAssets: [{ id: 'anterior' }],
        initialFonts: [],
        error: ref(''),
        leftPanel: ref('assets'),
        isActive: () => true,
        getAdapter: () => ({ setAssets: (assets) => updates.push(assets.map((asset) => asset.id)) }),
        loadDesign: async () => {
            reads++;
            return { assets: [{ id: 'nuevo' }] };
        },
    });
    await library.ensureAssets({ pages: [{ elements: [{ asset_id: 'anterior' }] }] });
    assert.equal(reads, 0);
    await library.ensureAssets({ timeline: { audio_tracks: [{ asset_id: 'nuevo' }] } });
    assert.equal(reads, 1);
    assert.deepEqual(updates, [['nuevo', 'anterior']]);
});

test('recuperar la última revisión hidrata el lote recibido sin volver a consultar el diseño', async () => {
    const changes = [];
    const library = useEditorLibrary({
        initialAssets: [],
        initialFonts: [],
        isActive: () => true,
        getAdapter: () => ({ setAssets: (assets) => changes.push(assets.map((a) => a.id)) }),
        loadDesign: () => {
            throw Error('Lectura duplicada');
        },
    });
    const assets = [{ id: 'foto' }, { id: 'musica' }];
    await library.ensureAssets(
        { pages: [{ elements: [{ asset_id: 'foto' }] }], timeline: { audio_tracks: [{ asset_id: 'musica' }] } },
        assets,
    );
    assert.deepEqual(changes, [['foto', 'musica']]);
});
