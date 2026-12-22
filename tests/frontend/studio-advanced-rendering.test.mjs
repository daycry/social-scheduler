import test, { before, after } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import crypto from 'node:crypto';
import { chromium } from 'playwright';
import { build } from 'vite';
import { blankDocument, newElement } from '../../resources/js/Studio/document.js';

let browser;
let page;
let font;
const origin = 'http://studio-testing.invalid';
const resources = new Map();
before(async () => {
    const bytes = await fs.readFile('tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2');
    font = { id: '01938900-0000-7000-8000-000000000017', brand_id: '01938900-0000-7000-8000-000000000001', name: 'Marca Privada', family: 'Marca Privada', weight: 400, style: 'normal', format: 'woff2', mime: 'font/woff2', size: bytes.length, sha256: crypto.createHash('sha256').update(bytes).digest('hex'), status: 'ready', file_url: `${origin}/fonts/17` };
    resources.set(font.file_url, { mime: font.mime, bytes });
    browser = await chromium.launch({ headless: true });
    const context = await browser.newContext({ serviceWorkers: 'block' });
    await context.route('**/*', route => {
        if (route.request().url() === `${origin}/`) return route.fulfill({ contentType: 'text/html', body: '<!doctype html><html><head><meta charset="utf-8"></head><body></body></html>' });
        const item = resources.get(route.request().url());
        if (!item || route.request().method() !== 'GET') return route.abort();
        return route.fulfill({ contentType: item.mime, body: item.bytes });
    });
    page = await context.newPage();
    await page.goto(`${origin}/`);
    await page.addScriptTag({ path: path.resolve('public/build/studio-renderer.js') });
    const bundle = await build({ configFile: false, publicDir: false, logLevel: 'silent', build: { write: false, lib: { entry: 'resources/js/Studio/canvas.js', name: 'StudioCanvas', formats: ['iife'] } } });
    await page.addScriptTag({ content: (Array.isArray(bundle) ? bundle[0] : bundle).output[0].code });
    const image = await page.evaluate(() => {
        const canvas = document.createElement('canvas'); canvas.width = 64; canvas.height = 64;
        const context = canvas.getContext('2d');
        context.fillStyle = '#c85028'; context.fillRect(0, 0, 64, 64);
        context.fillStyle = '#2846b4'; context.fillRect(32, 0, 32, 64);
        return canvas.toDataURL('image/png').split(',')[1];
    });
    resources.set(`${origin}/assets/1`, { mime: 'image/png', bytes: Buffer.from(image, 'base64') });
});
after(async () => { await browser?.close(); });

async function render(document, options = {}) {
    return page.evaluate(async input => {
        const [file] = await globalThis.renderStudioFiles({ document: input.document, assets: [{ id: '01938900-0000-7000-8000-000000000001', width: 64, height: 64, status: 'listo', kind: 'image', studio_url: `${location.origin}/assets/1` }], fonts: input.fonts, format: input.format ?? 'png', transparent: input.transparent ?? true });
        if (file.mime === 'image/svg+xml') return atob(file.data);
        const bitmap = await createImageBitmap(await fetch(`data:${file.mime};base64,${file.data}`).then(response => response.blob()));
        const canvas = new OffscreenCanvas(bitmap.width, bitmap.height); const context = canvas.getContext('2d'); context.drawImage(bitmap, 0, 0);
        return { width: bitmap.width, height: bitmap.height, pixels: [...context.getImageData(0, 0, bitmap.width, bitmap.height).data] };
    }, { document, fonts: options.fonts ?? [], format: options.format, transparent: options.transparent });
}
const pixel = (image, x, y) => image.pixels.slice((y * image.width + x) * 4, (y * image.width + x) * 4 + 4);

async function editorPixels(design, edits = []) {
    return page.evaluate(async ({ design, edits }) => {
        const element = document.createElement('canvas');
        document.body.append(element);
        const assets = [{ id: '01938900-0000-7000-8000-000000000001', width: 64, height: 64, status: 'listo', kind: 'image', studio_url: `${location.origin}/assets/1` }];
        const editor = await StudioCanvas.createStudioCanvas(element, { document: design, assets });
        try {
            for (const [id, patch] of edits) {
                editor.select(id);
                await editor.updateSelection(patch);
            }
            editor.canvas.discardActiveObject();
            editor.canvas.renderAll();
            const { width, height } = editor.canvas.getElement();
            const pixels = Array.from(editor.canvas.getElement().getContext('2d').getImageData(0, 0, width, height).data);
            return { width, height, pixels, elements: editor.serializePage() };
        } finally {
            await editor.destroy();
            element.remove();
        }
    }, { design, edits });
}

test('group and nested group top-left align in the editor, static export and the AV frame renderer', async () => {
    const design = blankDocument(240, 100);
    design.schema_version = 2;
    design.timeline = { fps: 30, audio_tracks: [] };
    const red = newElement('rect', { x: 0, y: 0, width: 20, height: 20, fill: '#ff0000' });
    const inner = newElement('group', { x: 10, y: 5, width: 20, height: 20, elements: [red] });
    design.pages[0].elements = [newElement('group', { x: 80, y: 20, width: 100, height: 60, elements: [inner] })];
    const editor = await editorPixels(design);
    assert.deepEqual(editor.elements[0].elements[0].elements[0].x, 0);
    const exported = await render(design, { transparent: false });

    await page.addScriptTag({ path: path.resolve('public/build/studio-project-renderer.js') });
    const audiovisual = await page.evaluate(async documentData => {
        try {
            await globalThis.prepareStudioProject({ document: documentData });
            await globalThis.paintStudioProjectFrame(10);
            const output = document.querySelector('#studio-project-output');
            return { width: output.width, pixels: Array.from(output.getContext('2d').getImageData(0, 0, output.width, output.height).data) };
        } finally {
            await globalThis.disposeStudioProject();
        }
    }, design);
    for (const output of [editor, exported, audiovisual]) {
        assert.deepEqual(pixel(output, 90, 25), [255, 0, 0, 255]);
        assert.deepEqual(pixel(output, 89, 25), [255, 255, 255, 255]);
        assert.deepEqual(pixel(output, 110, 25), [255, 255, 255, 255]);
        assert.deepEqual(pixel(output, 140, 50), [255, 255, 255, 255]);
    }
});

test('local path masks clip image and shape pixels, and the presets cut the corners', async () => {
    const design = blankDocument(192, 128);
    const mask = { type: 'path', d: 'M6 4 H30 L6 24 Z' };
    design.pages[0].elements = [
        newElement('image', { id: 'photo', asset_id: '01938900-0000-7000-8000-000000000001', x: 0, y: 0, width: 64, height: 64, mask }),
        newElement('rect', { id: 'rect', x: 64, y: 0, width: 64, height: 64, fill: '#ff0000', mask }),
        ...[{ type: 'star', points: 5, innerRadius: 0.4 }, { type: 'polygon', sides: 6 }, { type: 'heart' }].map(
            (preset, index) => newElement('rect', { x: 64 * index, y: 64, width: 64, height: 64, fill: '#ff0000', mask: preset }),
        ),
    ];
    const editor = await editorPixels(design);
    const exported = await render(design, { transparent: false });
    for (const output of [editor, exported]) {
        assert.deepEqual(pixel(output, 10, 8), [200, 80, 40, 255]);
        assert.deepEqual(pixel(output, 74, 8), [255, 0, 0, 255]);
        for (const [x, y] of [[3, 10], [38, 32], [102, 32], [1, 65], [65, 65], [129, 65]]) {
            assert.deepEqual(pixel(output, x, y), [255, 255, 255, 255]);
        }
        for (const x of [32, 96, 160]) assert.deepEqual(pixel(output, x, 96), [255, 0, 0, 255]);
    }
    const cleared = await editorPixels(design, [['photo', { mask: null }]]);
    assert.deepEqual(pixel(cleared, 1, 1), [200, 80, 40, 255]);
    assert.equal(Object.hasOwn(cleared.elements[0], 'mask'), false);
});

test('perspective deforms images, editable text and rectangles with matching editor and export pixels', async () => {
    const design = blankDocument(240, 180);
    const perspective = { rotateX: 18, rotateY: 45 };
    design.pages[0].elements = [
        newElement('image', { id: 'photo', asset_id: '01938900-0000-7000-8000-000000000001', x: 12, y: 6, width: 64, height: 64, scaleX: 1.2, skewX: 8, mask: { type: 'ellipse' } }),
        newElement('text', { id: 'text', x: 94, y: 6, width: 130, fontSize: 28, text: 'Misma luz', fill: '#000000', skewY: 7 }),
        newElement('rect', { id: 'rect', x: 10, y: 80, width: 120, height: 80, fill: '#ff0000' }),
    ];
    const flat = await render(design, { transparent: false });
    const editor = await editorPixels(design, design.pages[0].elements.map(layer => [layer.id, { perspective }]));
    for (const layer of design.pages[0].elements) layer.perspective = perspective;
    const output = await render(design, { transparent: false });
    const regionDiff = (a, b, x, y, width, height, channelDelta) => {
        let changed = 0;
        for (let row = y; row < y + height; row++) {
            for (let col = x; col < x + width; col++) {
                if (pixel(a, col, row).some((value, channel) => Math.abs(value - pixel(b, col, row)[channel]) > channelDelta)) changed++;
            }
        }
        return changed;
    };
    for (const region of [[0, 0, 94, 80], [95, 0, 145, 80], [0, 80, 145, 100]]) {
        assert.ok(regionDiff(flat, output, ...region, 12) > 40, 'projection must change the visible geometry');
    }
    assert.ok(regionDiff(editor, output, 0, 0, design.width, design.height, 12) < design.width * design.height * 0.01);
    assert.deepEqual(editor.elements.map(layer => layer.perspective), [perspective, perspective, perspective]);
    assert.equal(editor.elements[0].skewX, 8);
    assert.equal(editor.elements[1].skewY, 7);
    const svg = await render(design, { format: 'svg', transparent: false });
    assert.equal(svg.match(/data:image\/png;base64,/g)?.length, 3);
});

test('editor switches private family weights and keeps the requested weight in the document', async () => {
    const light = { ...font, weight: 300 };
    const heavy = { ...font, id: '01938900-0000-7000-8000-000000000018', weight: 800, file_url: `${origin}/fonts/18` };
    resources.set(heavy.file_url, resources.get(light.file_url));
    const design = blankDocument(400, 200);
    design.pages[0].elements = [newElement('text', { fontFamily: font.family, fontWeight: 300 })];
    const result = await page.evaluate(async ({ design, fonts }) => {
        const element = document.createElement('canvas'); document.body.append(element);
        const editor = await StudioCanvas.createStudioCanvas(element, { document: design, fonts });
        const renderWeight = () => {
            const object = editor.canvas.getObjects()[0];
            const face = [...document.fonts].find(face => face.family === object.fontFamily);
            return { family: object.fontFamily, weight: object.fontWeight, descriptor: face?.weight };
        };
        try {
            const first = renderWeight();
            editor.select(design.pages[0].elements[0].id);
            await editor.updateSelection({ fontWeight: 800 });
            const second = renderWeight();
            await editor.updateSelection({ fontWeight: 700 });
            return { first, second, nearest: renderWeight(), saved: editor.selection()[0] };
        } finally { await editor.destroy(); element.remove(); }
    }, { design, fonts: [light, heavy] });
    assert.deepEqual(result.first, { family: `StudioFont_01938900000070008000000000000017_${font.sha256.slice(0, 16)}`, weight: 300, descriptor: '300' });
    assert.deepEqual(result.second, { family: `StudioFont_01938900000070008000000000000018_${font.sha256.slice(0, 16)}`, weight: 800, descriptor: '800' });
    assert.deepEqual(result.nearest, result.second);
    assert.equal(result.saved.fontWeight, 700);
    assert.equal(result.saved.fontFamily, font.family);
    assert.equal(Object.hasOwn(result.saved, 'font_id'), false);
});

test('real private WOFF2 changes raster glyphs and portable SVG embeds the exact font bytes', async () => {
    const document = blankDocument(400, 160);
    document.pages[0].elements = [newElement('text', { x: 10, y: 10, width: 380, height: 120, text: 'Marca 123 MmW', fontFamily: 'Marca Privada', fontSize: 48, fill: '#111111' })];
    const fallback = await render(document);
    document.pages[0].elements[0].font_id = font.id;
    const explicit = await render(document, { fonts: [font] });
    assert.notDeepEqual(explicit.pixels, fallback.pixels, 'explicit bytes must replace the system fallback, not merely register an unused face');
    const svg = await render(document, { fonts: [font], format: 'svg' });
    assert.match(svg, /@font-face/);
    assert.ok(svg.includes(`StudioFont_${font.id.replaceAll('-', '')}_${font.sha256.slice(0, 16)}`));
    assert.ok(svg.includes('data:font/woff2;base64,'));
    assert.equal(svg.includes('/fonts/17'), false);
});

test('ellipse and rounded rectangle masks remove corner pixels while retaining central subject pixels', async () => {
    const document = blankDocument(64, 64);
    const layer = newElement('image', { asset_id: '01938900-0000-7000-8000-000000000001', x: 0, y: 0, width: 64, height: 64 });
    document.pages[0].elements = [layer];
    const full = await render(document);
    assert.equal(pixel(full, 1, 1)[3], 255);
    for (const mask of [{ type: 'ellipse' }, { type: 'rounded_rect', radius: 20 }]) {
        layer.mask = mask;
        const output = await render(document);
        assert.equal(pixel(output, 1, 1)[3], 0, mask.type);
        assert.equal(pixel(output, 32, 32)[3], 255, mask.type);
        assert.deepEqual(pixel(output, 24, 32), pixel(full, 24, 32), mask.type);
    }
});

test('a radial background is bright at its centre and fades towards the corners', async () => {
    const document = blankDocument(100, 100);
    document.pages[0].background = { type: 'radial', cx: 0.5, cy: 0.5, r: 0.5, stops: [{ offset: 0, color: '#00c9a7' }, { offset: 1, color: '#04060f' }] };
    const output = await render(document, { transparent: false });
    assert.ok(pixel(output, 50, 50)[1] > 180, 'centre is teal');
    assert.ok(pixel(output, 1, 1)[1] < 20, 'corner is the dark stop');
    assert.ok(pixel(output, 50, 75)[1] < pixel(output, 50, 60)[1], 'colour fades with distance');
    document.pages[0].background.cx = 0;
    const moved = await render(document, { transparent: false });
    assert.ok(pixel(moved, 1, 50)[1] > 180, 'the centre follows cx');
    const svg = await render(document, { format: 'svg', transparent: false });
    assert.match(svg, /<radialGradient/);
});

test('stacked shadows reach further than one, keep their order and never draw the object twice', async () => {
    const document = blankDocument(200, 200);
    document.pages[0].background = '#000000';
    const frame = newElement('rect', { x: 70, y: 70, width: 60, height: 60, fill: '#00000000', stroke: '#00ff88', strokeWidth: 4, radius: 0,
        shadow: { color: '#00ff88', blur: 8, offsetX: 0, offsetY: 0 } });
    document.pages[0].elements = [frame];
    const single = await render(document);
    frame.shadow = [{ color: '#00ff88', blur: 8, offsetX: 0, offsetY: 0 }, { color: '#00ff88', blur: 60, offsetX: 0, offsetY: 0 }];
    const stacked = await render(document);
    assert.ok(pixel(stacked, 40, 100)[1] > pixel(single, 40, 100)[1] + 10, 'the wide glow reaches 30px outside the frame');

    const translucent = newElement('rect', { x: 20, y: 20, width: 40, height: 40, fill: '#ffffff80', strokeWidth: 0,
        shadow: { color: '#ff0000', blur: 0, offsetX: 100, offsetY: 0 } });
    document.pages[0].elements = [translucent];
    const once = await render(document);
    translucent.shadow = [{ color: '#ff0000', blur: 0, offsetX: 100, offsetY: 0 }, { color: '#0000ff', blur: 0, offsetX: 0, offsetY: 100 }];
    const twice = await render(document);
    assert.deepEqual(pixel(twice, 40, 40), pixel(once, 40, 40), 'the translucent fill is composited exactly once');
    assert.ok(pixel(twice, 140, 40)[0] > 200 && pixel(twice, 40, 140)[2] > 200, 'each layer lands at its own offset');

    const svg = await render(document, { format: 'svg' });
    const filter = svg.match(/<filter[\s\S]*?<\/filter>/)[0];
    assert.equal(filter.match(/<feGaussianBlur/g).length, 2);
    assert.equal(filter.match(/<feMergeNode/g).length, 3);
});

test('editor round-trips radial fills and stacked shadows without losing precision', async () => {
    const element = { id: 'neon', type: 'rect', name: 'Neón', x: 10, y: 20, width: 300, height: 120, radius: 12, stroke: '#00c9a7', strokeWidth: 4,
        fill: { type: 'radial', cx: 0.3, cy: 0.6, r: 1.2, stops: [{ offset: 0, color: '#00d4ff' }, { offset: 1, color: '#7b5ea7' }] },
        shadow: [{ color: '#00ff88cc', blur: 24, offsetX: 0, offsetY: 0 }, { color: '#00ff8866', blur: 80, offsetX: 0, offsetY: 0 }] };
    const output = await page.evaluate(async input => {
        const stacked = StudioCanvas.studioObjectToElement(await StudioCanvas.elementToFabric(input));
        const single = StudioCanvas.studioObjectToElement(await StudioCanvas.elementToFabric({ ...input, shadow: input.shadow[0] }));
        return { stacked, single };
    }, element);
    assert.deepEqual(output.stacked.fill, element.fill);
    assert.deepEqual(output.stacked.shadow, element.shadow);
    assert.deepEqual(output.single.shadow, element.shadow[0]);
});

test('crop origins outside the actual raster reject while legacy oversized frames still render', async () => {
    const document = blankDocument(64, 64);
    document.pages[0].elements = [newElement('image', { asset_id: '01938900-0000-7000-8000-000000000001', x: 0, y: 0, width: 120, height: 120, cropX: 64 })];
    await assert.rejects(render(document), /recorte|crop/i);
    document.pages[0].elements[0].cropX = 0;
    const legacy = await render(document);
    assert.equal(pixel(legacy, 24, 32)[3], 255);
});

test('editor awaits real fonts, preserves masked transforms through copy and releases its private faces', async () => {
    const output = await page.evaluate(async font => {
        const element = document.createElement('canvas'); document.body.append(element);
        const documentData = { schema_version: 1, width: 300, height: 200, pages: [{ id: 'one', name: 'One', background: '#ffffff', duration: 5, elements: [] }] };
        const editor = await StudioCanvas.createStudioCanvas(element, { document: documentData, fonts: [font], assets: [{ id: '01938900-0000-7000-8000-000000000001', width: 64, height: 64, status: 'listo', kind: 'image', studio_url: `${location.origin}/assets/1` }] });
        try {
            await editor.addText('Private', { fontFamily: font.family, font_id: font.id });
            const privateSelection = editor.selection()[0];
            let rejected = false;
            try { await editor.updateSelection({ font_id: '01938900-0000-7000-8000-000000000999' }); } catch { rejected = true; }
            await editor.updateSelection({ font_id: null, fontFamily: 'Arial' });
            const localSelection = editor.selection()[0];
            await editor.addAsset({ id: '01938900-0000-7000-8000-000000000001', kind: 'image', width: 64, height: 64, studio_url: `${location.origin}/assets/1` }, { x: 5, y: 7, width: 64, height: 64, rotation: 20, scaleX: 1.2, mask: { type: 'ellipse' } });
            const copied = editor.copy();
            await editor.paste();
            const pasted = editor.selection()[0];
            return { privateSelection, localSelection, rejected, copied, pasted };
        } finally { await editor.destroy(); element.remove(); }
    }, font);
    assert.equal(output.privateSelection.font_id, font.id);
    assert.equal(output.privateSelection.fontFamily, font.family);
    assert.equal(output.rejected, true);
    assert.equal(Object.hasOwn(output.localSelection, 'font_id'), false);
    assert.deepEqual(output.pasted.mask, { type: 'ellipse' });
    assert.equal(output.pasted.rotation, output.copied[0].rotation);
    assert.equal(output.pasted.scaleX, output.copied[0].scaleX);
    const retained = await page.evaluate(() => [...document.fonts].filter(face => face.family.startsWith('StudioFont_')).length);
    assert.equal(retained, 0);
});

test('crop and every supported filter change decoded output pixels rather than only document metadata', async () => {
    const document = blankDocument(64, 64);
    const layer = newElement('image', { asset_id: '01938900-0000-7000-8000-000000000001', x: 0, y: 0, width: 64, height: 64 });
    document.pages[0].elements = [layer];
    const original = await render(document);
    for (const filters of [{ brightness: 0.2 }, { contrast: 0.4 }, { saturation: -0.7 }, { blur: 0.2 }, { grayscale: true }, { sepia: true }, { invert: true }]) {
        layer.filters = filters;
        const output = await render(document);
        assert.notDeepEqual(output.pixels, original.pixels, Object.keys(filters)[0]);
    }
    layer.filters = {};
    layer.cropX = 32; layer.width = 32;
    const cropped = await render(document);
    assert.deepEqual(pixel(cropped, 10, 10).slice(0, 3), pixel(original, 42, 10).slice(0, 3));
    assert.equal(pixel(cropped, 40, 10)[3], 0);
});

test('el lienzo conserva los roles de tema al abrir, editar, duplicar y guardar una plantilla', async () => {
    const { createFromTemplate } = await import('../../resources/js/Studio/templates.js');
    const design = createFromTemplate('editorial-feed');
    // Esta página no sirve las fuentes de la biblioteca.
    for (const element of design.pages[0].elements) if (element.type === 'text') element.fontFamily = 'Arial';
    const saved = await page.evaluate(async design => {
        const element = document.createElement('canvas');
        document.body.append(element);
        const editor = await StudioCanvas.createStudioCanvas(element, { document: design, assets: [] });
        try {
            editor.select(design.pages[0].elements.find(({ name }) => name === 'Titular').id);
            await editor.updateSelection({ x: 100 });
            await editor.duplicate();
            return editor.serializePage();
        } finally { await editor.destroy(); element.remove(); }
    }, design);
    const themes = elements => elements.map(({ name, theme }) => [name, theme]);
    const original = themes(design.pages[0].elements);
    assert.deepEqual(themes(saved).slice(0, -1), original);
    assert.deepEqual(themes(saved).at(-1), original.find(([name]) => name === 'Titular'));
});
