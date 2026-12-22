import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import crypto from 'node:crypto';
import { spawn } from 'node:child_process';
import { PDFDocument } from 'pdf-lib';
import { chromium } from 'playwright';
import { stageRenderResources } from './support/render-resources.mjs';
import { blankDocument, newElement, duplicatePage } from '../../resources/js/Studio/document.js';

const base = path.resolve('storage/app/private/studio-exports/1/1');
async function render(document, format, pageIds, assets = [], fonts = [], options = {}) {
    const directory = path.join(base, crypto.randomUUID());
    assert.ok(directory.startsWith(`${base}${path.sep}`));
    const input = { document, format, pageIds, assets: await stageRenderResources(directory, 'asset', assets),
        fonts: await stageRenderResources(directory, 'font', fonts), ...options };
    let stdout = '', stderr = '';
    const child = spawn(process.execPath, ['scripts/studio/render.mjs', directory], { cwd: process.cwd(), stdio: ['pipe', 'pipe', 'pipe'] });
    child.stdout.on('data', value => { stdout += value; });
    child.stderr.on('data', value => { stderr += value; });
    child.stdin.end(JSON.stringify(input));
    try {
        const code = await new Promise((resolve, reject) => { child.on('error', reject); child.on('close', resolve); });
        assert.equal(code, 0, stderr);
        const manifest = JSON.parse(stdout);
        const files = await Promise.all(manifest.files.map(async file => ({ ...file, bytes: await fs.readFile(path.join(directory, file.name)) })));
        return files;
    } finally {
        // Scope is the generated UUID directory under the test's fixed base.
        assert.equal(path.dirname(directory), base);
        await fs.rm(directory, { recursive: true, force: true });
    }
}

test('isolated server browser creates real PNG pages, SVG text and ordered multipage PDF', { timeout: 120000 }, async () => {
    const document = blankDocument(320, 240);
    document.pages[0].background = '#ff0000';
    document.pages[0].elements.push(newElement('text', { text: 'Hola <marca>', x: 10, y: 10, width: 280, height: 60, fontSize: 24 }));
    const second = duplicatePage(document.pages[0]);
    second.background = '#0000ff';
    document.pages.push(second);
    const order = [second.id, document.pages[0].id];
    const images = await render(document, 'png', order);
    assert.equal(images.length, 2);
    for (const file of images) {
        assert.equal(file.bytes.subarray(0, 8).toString('hex'), '89504e470d0a1a0a');
        assert.equal(file.bytes.readUInt32BE(16), 320);
        assert.equal(file.bytes.readUInt32BE(20), 240);
    }
    assert.notDeepEqual(images[0].bytes, images[1].bytes, 'Different backgrounds must render different pixels');
    const svg = (await render(document, 'svg', [document.pages[0].id]))[0].bytes.toString();
    assert.match(svg, /<svg/);
    assert.match(svg, /Hola &lt;marca&gt;/);
    assert.doesNotMatch(svg, /(?:href|src)=["']https?:/);
    const pdfBytes = (await render(document, 'pdf', order))[0].bytes;
    assert.equal(pdfBytes.subarray(0, 5).toString(), '%PDF-');
    assert.equal((await PDFDocument.load(pdfBytes)).getPageCount(), 2);
});

test('server render can load a registered private image without a cookie or external network', { timeout: 45000 }, async () => {
    const document = blankDocument(120, 120);
    document.pages[0].background = '#0000ff';
    document.pages[0].elements.push(newElement('image', { asset_id: '01938900-0000-7000-8000-000000000042', x: 10, y: 10, width: 1, height: 1, scaleX: 100, scaleY: 100 }));
    const files = await render(document, 'png', [document.pages[0].id], [{ id: '01938900-0000-7000-8000-000000000042', kind: 'image', mime: 'image/png', width: 1, height: 1,
        data: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/nDkAAAAASUVORK5CYII=', 'base64') }]);
    assert.equal(files.length, 1);
    assert.equal(files[0].bytes.readUInt32BE(16), 120);
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const pixels = await page.evaluate(async data => {
            const bitmap = await createImageBitmap(await fetch(`data:image/png;base64,${data}`).then(response => response.blob()));
            const canvas = new OffscreenCanvas(120, 120); const context = canvas.getContext('2d'); context.drawImage(bitmap, 0, 0);
            return { center: [...context.getImageData(60, 60, 1, 1).data], outside: [...context.getImageData(1, 1, 1, 1).data] };
        }, files[0].bytes.toString('base64'));
        assert.deepEqual(pixels.center, [255, 255, 255, 255]);
        assert.deepEqual(pixels.outside, [0, 0, 255, 255]);
    } finally { await browser.close(); }
});

test('isolated server renderer honors page frame times and does not load inactive media', { timeout: 45000 }, async () => {
    const document = blankDocument(100, 100);
    document.schema_version = 2; document.timeline = { fps: 30, audio_tracks: [] };
    document.pages[0].duration = 4;
    document.pages[0].elements = [newElement('rect', { id: 'red', x: 0, y: 0, width: 60, height: 60, fill: '#ff0000', timing: { start: 1, duration: 1 } }),
        newElement('video', { id: 'future', asset_id: '01938900-0000-7000-8000-000000000999', x: 0, y: 0, width: 60, height: 60, timing: { start: 3, duration: 1 } })];
    const images = [];
    for (const time of [0, 1.5, 2]) images.push((await render(document, 'png', [document.pages[0].id], [], [], { frame_times: [{ page_id: document.pages[0].id, time }] }))[0].bytes.toString('base64'));
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const pixels = await page.evaluate(async images => {
            const output = [];
            for (const data of images) {
                const bitmap = await createImageBitmap(await fetch(`data:image/png;base64,${data}`).then(response => response.blob()));
                try { const canvas = document.createElement('canvas'); canvas.width = canvas.height = 100; const context = canvas.getContext('2d');
                    context.drawImage(bitmap, 0, 0); output.push([...context.getImageData(10, 10, 1, 1).data]); }
                finally { bitmap.close(); }
            }
            return output;
        }, images);
        assert.deepEqual(pixels, [[255, 255, 255, 255], [255, 0, 0, 255], [255, 255, 255, 255]]);
    } finally { await browser.close(); }
});

test('isolated server browser renders packaged private WOFF2 and embeds its exact bytes in portable SVG', { timeout: 120000 }, async () => {
    const bytes = await fs.readFile('tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2');
    const font = { id: '01938900-0000-7000-8000-000000000017', brand_id: '01938900-0000-7000-8000-000000000001', name: 'Space Grotesk', family: 'Space Grotesk', weight: 400, style: 'normal', format: 'woff2', mime: 'font/woff2', size: bytes.length, sha256: crypto.createHash('sha256').update(bytes).digest('hex'), status: 'ready', data: bytes, file_url: `data:font/woff2;base64,${bytes.toString('base64')}` };
    const document = blankDocument(400, 160);
    document.pages[0].elements = [newElement('text', { x: 10, y: 10, width: 380, height: 120, text: 'Marca 123 MmW', fontFamily: 'Arial', fontSize: 48, fill: '#111111' })];
    const [fallback] = await render(document, 'png', [document.pages[0].id]);
    Object.assign(document.pages[0].elements[0], { font_id: font.id, fontFamily: font.family });
    const [explicit] = await render(document, 'png', [document.pages[0].id], [], [font]);
    assert.notDeepEqual(explicit.bytes, fallback.bytes);
    const [svg] = await render(document, 'svg', [document.pages[0].id], [], [font]);
    assert.ok(svg.bytes.toString().includes(font.file_url));
    assert.ok(svg.bytes.toString().includes('@font-face'));
    assert.equal(svg.bytes.toString().includes('studio-renderer.invalid/fonts'), false);
    await assert.rejects(render(document, 'png', [document.pages[0].id], [], [{ ...font, sha256: '0'.repeat(64) }]), /hash|identidad|fuente/i);
});

test('isolated server renderer uses both private family weights in PNG and SVG', { timeout: 120000 }, async () => {
    // The catalog can override the native weight on import. Use two static files with visibly different outlines.
    const fonts = await Promise.all([[300, 300], [800, 700]].map(async ([weight, nativeWeight], index) => {
        const bytes = await fs.readFile(`tests/Fixtures/fonts/SpaceGrotesk-${nativeWeight}.woff2`);
        return { id: `01938900-0000-7000-8000-${String(index + 17).padStart(12, '0')}`, family: 'Atlas', weight, style: 'normal',
            format: 'woff2', mime: 'font/woff2', size: bytes.length, sha256: crypto.createHash('sha256').update(bytes).digest('hex'),
            status: 'ready', data: bytes, file_url: `data:font/woff2;base64,${bytes.toString('base64')}` };
    }));
    assert.notEqual(fonts[0].sha256, fonts[1].sha256);
    const document = blankDocument(400, 100);
    const regular = document.pages[0];
    regular.elements = [newElement('text', { text: 'Marca 123 MmW', x: 10, y: 10, width: 380, height: 70,
        fontFamily: 'Atlas', fontWeight: 300, fontSize: 48 })];
    const heavy = duplicatePage(regular);
    heavy.elements[0].fontWeight = 800;
    document.pages.push(heavy);
    const pageIds = document.pages.map(page => page.id);
    const automatic = await render(document, 'png', pageIds, [], fonts);
    const svgs = await render(document, 'svg', pageIds, [], fonts);
    for (const [index, font] of fonts.entries()) {
        const svg = svgs[index].bytes.toString();
        assert.ok(svg.includes(`font-family="StudioFont_${font.id.replaceAll('-', '')}_${font.sha256.slice(0, 16)}"`));
        assert.ok(svg.includes(font.file_url));
        document.pages[index].elements[0].font_id = font.id;
    }
    const pinned = await render(document, 'png', pageIds, [], fonts);
    assert.deepEqual(automatic.map(file => file.bytes), pinned.map(file => file.bytes));

    heavy.elements[0].font_id = fonts[0].id;
    heavy.elements[0].fontWeight = 700;
    const [synthetic] = await render(document, 'png', [heavy.id], [], [fonts[0]]);
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const ink = await page.evaluate(async images => Promise.all(images.map(async data => {
            const bitmap = await createImageBitmap(await fetch(`data:image/png;base64,${data}`).then(response => response.blob()));
            try {
                const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
                const context = canvas.getContext('2d');
                context.drawImage(bitmap, 0, 0);
                const pixels = context.getImageData(0, 0, bitmap.width, bitmap.height).data;
                let darkness = 0;
                for (let i = 0; i < pixels.length; i += 4) darkness += 255 - pixels[i];
                return darkness;
            } finally { bitmap.close(); }
        })), [...automatic, synthetic].map(file => file.bytes.toString('base64')));
        assert.ok(ink[0] > 0, 'the light face must be visible');
        assert.ok(ink[1] > ink[0], 'the two registered faces must produce different pixels');
        assert.ok(ink[2] > ink[0], 'Chromium must synthesize bold when the requested weight exceeds the face');
    } finally { await browser.close(); }
});
