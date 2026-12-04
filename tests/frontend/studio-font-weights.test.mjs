const uuid = id => `01938900-0000-7000-8000-${String(id).padStart(12, '0')}`;
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createStudioFontRegistry, resolveStudioFont, usedStudioFonts } from '../../resources/js/Studio/fonts.js';

const font = (id, weight, attributes = {}) => ({
    id: uuid(id), family: 'Atlas', weight, style: 'normal', status: 'ready', sha256: 'a'.repeat(64),
    mime: 'font/woff2', format: 'woff2', size: 20, file_url: `/fonts/${id}`, ...attributes,
});

const resolution = JSON.parse(readFileSync(new URL('../Fixtures/studio/font-resolution.json', import.meta.url), 'utf8'));
for (const { name, style, id } of resolution.cases) {
    test(`shared studio font resolution: ${name}`, () => {
        assert.equal(resolveStudioFont(style, resolution.fonts)?.id ?? null, id);
    });
}

test('family weights use the closest ready file, with heavier ties and explicit ID precedence', () => {
    const light = font(1, 300);
    const heavy = font(2, 700);
    const italic = font(3, 700, { style: 'italic' });
    const archived = font(4, 500, { archived_at: '2026-12-03' });
    const bold = font(5, 800);
    const duplicate = font(6, 300);
    const catalog = [duplicate, bold, archived, italic, heavy, light];
    const registry = createStudioFontRegistry(catalog);
    const text = { type: 'text', fontFamily: 'Atlas' };
    const elements = [
        { ...text, fontWeight: 300 }, { ...text, fontWeight: 500 }, { ...text, fontWeight: 800 },
        { ...text, fontWeight: 700, fontStyle: 'italic' }, { ...text, fontWeight: 800, font_id: '01938900-0000-7000-8000-000000000004' },
    ];
    assert.deepEqual(usedStudioFonts([{ type: 'group', elements }], catalog).map(entry => entry.id), [1, 2, 5, 3, 4].map(uuid));
    assert.deepEqual(registry.style({ ...text, fontFamily: 'Arial' }), { fontFamily: 'Arial', fontWeight: 400, fontStyle: 'normal' });
});

test('private text requests synthetic bold when only a lighter face resolves', () => {
    const registry = createStudioFontRegistry([font(1, 400)]);
    for (const element of [
        { type: 'text', fontFamily: 'Atlas', fontWeight: 700 },
        { type: 'text', fontFamily: 'Atlas', fontWeight: 700, font_id: '01938900-0000-7000-8000-000000000001' },
        { type: 'chart', chart: { style: { fontFamily: 'Atlas', fontWeight: 700 } } },
    ]) {
        assert.deepEqual(registry.style(element), { fontFamily: 'StudioFont_01938900000070008000000000000001_aaaaaaaaaaaaaaaa', fontWeight: 700, fontStyle: 'normal' });
    }
});

test('private text loads each selected WOFF2 with its registered FontFace weight', async () => {
    const originals = { document: globalThis.document, fetch: globalThis.fetch, FontFace: globalThis.FontFace };
    const faces = [];
    globalThis.document = { fonts: { add: face => faces.push(face), delete() {} } };
    globalThis.fetch = async url => {
        const bytes = new Uint8Array(20);
        bytes.set([119, 79, 70, 50, Number(url.split('/').at(-1))]);
        return new Response(bytes);
    };
    globalThis.FontFace = class {
        constructor(family, bytes, descriptors) {
            this.family = family;
            this.file = new Uint8Array(bytes)[4];
            this.weight = descriptors.weight;
        }
        async load() { this.status = 'loaded'; return this; }
    };
    const registry = createStudioFontRegistry([font(1, 300), font(2, 800)]);
    try {
        await registry.ensure([300, 800].map(fontWeight => ({ type: 'text', fontFamily: 'Atlas', fontWeight })));
        assert.deepEqual(faces.map(({ file, weight }) => [file, weight]).sort(), [[1, '300'], [2, '800']]);
    } finally {
        registry.dispose();
        for (const [key, value] of Object.entries(originals)) {
            if (value === undefined) delete globalThis[key];
            else globalThis[key] = value;
        }
    }
});
