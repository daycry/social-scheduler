import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';
import { createStudioFontRegistry } from '../../resources/js/Studio/fonts.js';
import {
    setStudioFontLibraryUrls,
    studioFontGroups,
    studioFontWeightChoices,
} from '../../resources/js/Studio/font-library.js';

const root = new URL('../../', import.meta.url);
const catalog = new URL('resources/js/Studio/font-library.json', root);

test('family groups include brand overrides only once and omit retired system families', () => {
    const groups = studioFontGroups(['Atlas', 'Inter', 'Inter'], 'Georgia');
    assert.deepEqual(groups.find((group) => group.label === 'Familias de esta marca').families, ['Atlas', 'Inter']);
    const names = groups.flatMap((group) => group.families);
    assert.equal(names.filter((name) => name === 'Inter').length, 1);
    assert.ok(names.includes('Arial'));
    assert.ok(names.includes('Lora'));
    assert.ok(!names.includes('Georgia'));
    assert.deepEqual(studioFontWeightChoices('Lora', 300), [300, 400, 500, 600, 700]);
    assert.deepEqual(studioFontWeightChoices('Anton'), [400, 700]);
    assert.deepEqual(studioFontWeightChoices('Anton', 400, [500]), [400, 500, 700]);
    assert.deepEqual(studioFontWeightChoices('Inter', 400, [700]), [100, 200, 300, 400, 500, 600, 700, 800, 900]);
});

test('the Studio font library describes every bundled Latin WOFF2 and its real weight range', () => {
    assert.ok(existsSync(catalog), 'Studio has no bundled font catalog');
    const families = JSON.parse(readFileSync(catalog, 'utf8'));
    assert.deepEqual(families.map((font) => font.family).sort(), [
        'Anton',
        'Bebas Neue',
        'Caveat',
        'DM Sans',
        'DM Serif Display',
        'Fraunces',
        'Inter',
        'JetBrains Mono',
        'Lora',
        'Montserrat',
        'Playfair Display',
        'Space Grotesk',
        'Unbounded',
    ]);
    assert.deepEqual(
        new Set(families.map((font) => font.category)),
        new Set(['sans', 'display', 'condensada', 'serif', 'manuscrita', 'mono']),
    );
    for (const { package: name, files, weights } of families) {
        const directory = new URL(`node_modules/${name}/`, root);
        const metadata = JSON.parse(readFileSync(new URL('metadata.json', directory), 'utf8'));
        const css = readFileSync(new URL('index.css', directory), 'utf8');
        const range = css
            .match(/font-weight: ([\d ]+);/)[1]
            .split(' ')
            .map(Number);
        assert.deepEqual(weights, range, name);
        assert.deepEqual(Object.keys(files).sort(), metadata.styles.sort(), name);
        for (const file of Object.values(files)) {
            assert.match(file, /-latin-(?:wght|400)-(?:normal|italic)\.woff2$/);
            assert.equal(
                readFileSync(new URL(`files/${file}`, directory))
                    .subarray(0, 4)
                    .toString(),
                'wOF2',
            );
        }
    }
});

test('Fabric preserves library weights and prefers the private face at an exact weight', () => {
    const inter = { type: 'text', fontFamily: 'Inter', fontStyle: 'italic', fontWeight: 200 };
    const registry = createStudioFontRegistry();
    assert.deepEqual(registry.style(inter), {
        fontFamily: 'StudioFont_OFL_inter',
        fontStyle: 'italic',
        fontWeight: 200,
    });
    assert.equal(registry.style({ ...inter, fontFamily: 'Lora' }).fontWeight, 400);
    assert.equal(registry.style({ ...inter, fontFamily: 'Anton' }).fontWeight, 400);
    assert.equal(registry.style({ ...inter, fontFamily: 'Anton', fontWeight: 700 }).fontWeight, 700);
    const privateFont = {
        id: '01938900-0000-7000-8000-000000000008',
        family: 'Inter',
        status: 'ready',
        sha256: 'a'.repeat(64),
        weight: 400,
        style: 'normal',
        format: 'woff2',
        mime: 'font/woff2',
        size: 20,
        file_url: '/fonts/8',
    };
    const brandRegistry = createStudioFontRegistry([privateFont]);
    assert.deepEqual(brandRegistry.style(inter), registry.style(inter));
    assert.deepEqual(brandRegistry.style({ ...inter, fontWeight: 400 }), {
        fontFamily: 'StudioFont_01938900000070008000000000000008_aaaaaaaaaaaaaaaa',
        fontStyle: 'normal',
        fontWeight: 400,
    });
});

test('one library family registers both styles with WOFF2 bytes and a variable weight descriptor', async (t) => {
    const savedDocument = globalThis.document;
    const savedFontFace = globalThis.FontFace;
    const assets = ['normal', 'italic'].map((style) => [`inter-latin-wght-${style}.woff2`, `/${style}`]);
    const faces = new Set();
    globalThis.document = { fonts: faces };
    globalThis.FontFace = class {
        constructor(family, bytes, descriptors) {
            Object.assign(this, { family, bytes, ...descriptors });
        }
        async load() {
            this.status = 'loaded';
            return this;
        }
    };
    const fetch = t.mock.method(
        globalThis,
        'fetch',
        async (url) => new Response(Uint8Array.from([119, 79, 70, 50, url === '/normal' ? 1 : 2])),
    );
    setStudioFontLibraryUrls(Object.fromEntries(assets));
    const registry = createStudioFontRegistry();
    const layers = ['normal', 'italic', 'italic'].map((fontStyle) => ({
        type: 'text',
        fontFamily: 'Inter',
        fontStyle,
    }));
    try {
        await registry.ensure([{ type: 'group', elements: layers }]);
        assert.equal(fetch.mock.callCount(), 2);
        assert.deepEqual(
            [...faces].map((face) => [face.family, face.style, face.weight]),
            [
                ['StudioFont_OFL_inter', 'normal', '100 900'],
                ['StudioFont_OFL_inter', 'italic', '100 900'],
            ],
        );
        assert.deepEqual(
            registry.svgFaces().map((face) => new Uint8Array(face.bytes)[4]),
            [1, 2],
        );
        registry.releaseUnused(layers.slice(0, 1));
        assert.deepEqual(
            registry.svgFaces().map((face) => face.style),
            ['normal'],
        );
    } finally {
        registry.dispose();
        setStudioFontLibraryUrls({});
        if (savedDocument === undefined) delete globalThis.document;
        else globalThis.document = savedDocument;
        if (savedFontFace === undefined) delete globalThis.FontFace;
        else globalThis.FontFace = savedFontFace;
    }
});
