import assert from 'node:assert/strict';
import test from 'node:test';
import { build } from 'vite';
import { openStudioRenderer } from '../../scripts/studio/static-renderer.mjs';
import { templateSheetDesigns } from '../../scripts/studio/template-sheet.mjs';
import { isNeutral, luminance } from '../../resources/js/Studio/template-catalog/palette.js';
import paletteFixtures from '../Fixtures/studio-template-palettes.json' with { type: 'json' };

const kits = {
    default: {},
    dark: { palette: ['#20182c', '#d75787', '#292333', '#ffc64a'], fonts: ['Space Grotesk', 'Inter'] },
    light: { palette: ['#fceadc', '#ffc691', '#fbf7f0', '#324ea1'], fonts: ['Unbounded', 'DM Sans'] },
    aipocalipsis: { palette: paletteFixtures.cases.aipocalipsis.palette },
    // Un solo color de marca y fuentes anchas o manuscritas: los casos que más encogen los textos.
    navy: { palette: ['#0b3d91'], fonts: ['Montserrat', 'Montserrat'] },
    yellow: { palette: ['#ffe600'], fonts: ['Caveat', 'JetBrains Mono'] },
    wide: { palette: ['#7c3aed', '#111827', '#ffffff'], fonts: ['Unbounded', 'Unbounded'] },
};

test('a kit only replaces full-page backgrounds with neutrals or its dark ink and Neón stays dark', () => {
    const originals = new Map(templateSheetDesigns().map(({ template, document }) => [template.key, document]));
    for (const [kitName, kit] of Object.entries(kits)) {
        for (const { template, document } of templateSheetDesigns(undefined, kit)) {
            for (const [index, { background }] of document.pages.entries()) {
                const label = `${kitName} ${template.key}/${index + 1}`;
                const original = originals.get(template.key).pages[index].background;
                if (template.family === 'Neón') {
                    assert.ok(
                        background.stops.every(({ color }) => luminance(color) < 0.1),
                        label,
                    );
                }
                if (typeof background === 'string' && background !== original) {
                    assert.ok(isNeutral(background) || luminance(background) < 0.1, `${label}: fondo vivo ${background}`);
                }
            }
        }
    }
});

test(
    'all Studio template pages render and meet text quality with six brand kits and the default palette',
    { timeout: 600000 },
    async () => {
        const renderer = await openStudioRenderer();
        try {
            const bundle = await build({
                configFile: false,
                publicDir: false,
                logLevel: 'silent',
                build: {
                    write: false,
                    lib: {
                        entry: 'tests/frontend/studio-template-quality-entry.mjs',
                        name: 'StudioTemplateQuality',
                        formats: ['iife'],
                    },
                },
            });
            const page = await renderer.context.newPage();
            await page.goto(renderer.origin);
            await page.addScriptTag({ content: (Array.isArray(bundle) ? bundle[0] : bundle).output[0].code });
            const failures = [];
            for (const [kitName, kit] of Object.entries(kits)) {
                for (const { template, document } of templateSheetDesigns(undefined, kit)) {
                    assert.ok(template.safeZone, `${template.key}: falta la zona segura del preset`);
                    assert.equal(document.pages.length, template.pages, template.key);
                    const pageIds = document.pages.map((source) => source.id);
                    const files = await renderer.render({ document, pageIds, format: 'png' });
                    assert.equal(files.length, pageIds.length, template.key);
                    for (const [index, source] of document.pages.entries()) {
                        assert.equal(
                            Buffer.from(files[index].data, 'base64').subarray(0, 8).toString('hex'),
                            '89504e470d0a1a0a',
                            template.key,
                        );
                        const { failures: issues, measured } = await page.evaluate(
                            (input) => globalThis.StudioTemplateQuality.inspect(input),
                            {
                                document,
                                pageId: source.id,
                                safeZone: template.safeZone,
                                fontUrls: renderer.fontUrls,
                                png: files[index].data,
                                allowedTextOverlaps: template.allowedTextOverlaps?.[index + 1],
                            },
                        );
                        for (const { layer, check, detail } of issues) {
                            const key = `${kitName} ${template.key}/${index + 1}/${layer}/${check}`;
                            failures.push(`${key}: ${detail}`);
                        }
                        if (template.key === 'dato-historia') {
                            const title = measured.find(({ name }) => name === 'Titular').boxes;
                            const number = measured.find(({ name }) => name === 'Cifra').boxes;
                            const gap =
                                Math.min(...number.map(({ top }) => top)) -
                                Math.max(...title.map(({ bottom }) => bottom));
                            if (gap < 48)
                                failures.push(`${kitName} dato-historia: ${gap.toFixed(1)} px entre Titular y Cifra`);
                        }
                    }
                }
            }
            assert.deepEqual(failures, []);
        } finally {
            await renderer.close();
        }
    },
);
