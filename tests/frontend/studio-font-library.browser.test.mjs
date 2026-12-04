import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { chromium } from 'playwright';
import catalog from '../../resources/js/Studio/font-library.json' with { type: 'json' };
import { blankDocument, newElement } from '../../resources/js/Studio/document.js';
import { studioFontFamily } from '../../resources/js/Studio/fonts.js';
import { createFromTemplate } from '../../resources/js/Studio/templates.js';
import fontRoles from '../Fixtures/studio/template-font-roles.json' with { type: 'json' };
import { STUDIO_RENDER_ORIGIN } from '../../scripts/studio/render-input.mjs';
import { openStudioRenderer } from '../../scripts/studio/static-renderer.mjs';

test('the renderer uses the library at Inter 400 and the brand file for an exact or explicit Inter 700', async () => {
    // A distinguishable private fixture exercises the actual WOFF2 loading and rendered font alias.
    const body = await readFile(new URL('../Fixtures/fonts/SpaceGrotesk-700.woff2', import.meta.url));
    const font = {
        ...fontRoles.privateFonts.find(({ family }) => family === 'Inter'),
        id: '01938900-0000-7000-8000-000000000003',
        file_url: `${STUDIO_RENDER_ORIGIN}/fonts/01938900-0000-7000-8000-000000000003`,
        size: body.length,
        mime: 'font/woff2',
        format: 'woff2',
        sha256: createHash('sha256').update(body).digest('hex'),
    };
    const renderer = await openStudioRenderer(new Map([[font.file_url, { body, mime: font.mime }]]));
    try {
        for (const key of ['neon-feed', 'versus-feed']) {
            const document = createFromTemplate(key, { ...fontRoles.kit, font_ids: [null, font.id] }, [font]);
            const [page] = document.pages;
            const support = page.elements.find(({ name }) => name === 'Apoyo');
            page.elements = [support];
            const input = { document, pageIds: [page.id], format: 'png' };
            const [bundled] = await renderer.render(input);
            const [regular] = await renderer.render({ ...input, fonts: [font] });
            assert.equal(regular.data, bundled.data, key);

            page.elements = [
                { ...support, id: `${support.id}_bold`, fontWeight: 700 },
                { ...support, id: `${support.id}_explicit`, y: support.y + 100, font_id: font.id },
                support,
            ];
            const [svg] = await renderer.render({ ...input, fonts: [font], format: 'svg' });
            const markup = Buffer.from(svg.data, 'base64').toString();
            assert.equal(markup.split(`font-family="${studioFontFamily(font)}"`).length - 1, 2, key);
            assert.match(
                markup,
                /font-family="StudioFont_OFL_inter" font-size="[^"]+" font-style="normal" font-weight="400"/,
            );
        }
    } finally {
        await renderer.close();
    }
});

test(
    'every bundled Latin face changes the raster glyphs and embeds its exact WOFF2 in server SVG',
    { timeout: 120000 },
    async () => {
        const renderer = await openStudioRenderer();
        try {
            const document = blankDocument(640, 80 * catalog.length);
            const page = document.pages[0];
            page.elements = catalog.map(({ family, weights, files }, index) =>
                newElement('text', {
                    text: '¡Mañana, acción! 12 MmW',
                    x: 8,
                    y: index * 80 + 4,
                    width: 624,
                    height: 70,
                    fontSize: 45,
                    fontFamily: family,
                    fontWeight: Math.min(weights.at(-1), 700),
                    fontStyle: files.italic ? 'italic' : 'normal',
                }),
            );
            const input = { document, pageIds: [page.id] };
            const [svg] = await renderer.render({ ...input, format: 'svg' });
            const markup = Buffer.from(svg.data, 'base64').toString();
            for (const [index, font] of catalog.entries()) {
                const style = page.elements[index].fontStyle;
                const bytes = await readFile(
                    new URL(`../../node_modules/${font.package}/files/${font.files[style]}`, import.meta.url),
                );
                const alias = `StudioFont_OFL_${font.package.split('/')[1]}`;
                assert.ok(markup.includes(`font-family="${alias}"`), font.family);
                assert.ok(
                    markup.includes(
                        `font-family:"${alias}";src:url("data:font/woff2;base64,${bytes.toString('base64')}`,
                    ) && markup.includes(`font-style:${style};font-weight:${font.weights.join(' ')};`),
                    font.family,
                );
            }
            const [bundled] = await renderer.render({ ...input, format: 'png' });
            page.elements.forEach((element) => {
                element.fontFamily = 'Arial';
            });
            const [fallback] = await renderer.render({ ...input, format: 'png' });
            const browser = await chromium.launch({ headless: true });
            try {
                const analysis = await browser.newPage();
                const rows = await analysis.evaluate(
                    async ([first, second]) => {
                        async function pixels(data) {
                            const bytes = Uint8Array.from(atob(data), (byte) => byte.charCodeAt(0));
                            const bitmap = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
                            const context = new OffscreenCanvas(bitmap.width, bitmap.height).getContext('2d');
                            context.drawImage(bitmap, 0, 0);
                            bitmap.close();
                            return context.getImageData(0, 0, context.canvas.width, context.canvas.height);
                        }
                        const [actual, reserva] = await Promise.all([pixels(first), pixels(second)]);
                        const differences = Array(actual.height / 80).fill(0);
                        for (let i = 0; i < actual.data.length; i += 4) {
                            if (Math.abs(actual.data[i] - reserva.data[i]) > 12)
                                differences[Math.floor(i / (actual.width * 4 * 80))]++;
                        }
                        return differences;
                    },
                    [bundled.data, fallback.data],
                );
                catalog.forEach((font, index) =>
                    assert.ok(rows[index] > 50, `${font.family}: ${rows[index]} píxeles distintos`),
                );
            } finally {
                await browser.close();
            }
        } finally {
            await renderer.close();
        }
    },
);
