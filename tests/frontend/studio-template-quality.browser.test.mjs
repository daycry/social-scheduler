import assert from 'node:assert/strict';
import test from 'node:test';
import { build } from 'vite';
import { openStudioRenderer } from '../../scripts/studio/static-renderer.mjs';
import { templateSheetDesigns } from '../../scripts/studio/template-sheet.mjs';

const kits = { default: {}, dark: { palette: ['#0b0f14', '#ff3d81', '#f4f1ea'] } };

// Fixed legacy exceptions for T-25. Each row specifies a template, page, check and 1-based layer indices.
const legacyGeometry = [
    ['aurora-launch', 1, 'overflow', [5, 6]],
    ['bold-statement', 1, 'overflow', [3, 5]],
    ['minimal-quote', 1, 'overflow', [2]],
    ['organic-note', 1, 'overflow', [5, 6]],
    ['studio-offer', 1, 'overflow', [2]],
    ['social-announcement', 1, 'overflow', [3, 7]],
    ['story-editorial', 1, 'overflow', [5, 6]],
    ['story-editorial', 1, 'safeZone', [1, 5, 6, 7]],
    ['story-launch', 1, 'overflow', [4]],
    ['story-launch', 1, 'safeZone', [3, 8]],
    ['story-event', 1, 'overflow', [2, 6]],
    ['story-event', 1, 'safeZone', [1, 8]],
    ['portrait-spotlight', 1, 'overflow', [4, 6]],
    ['carousel-story', 1, 'overflow', [2, 4]],
    ['deck-cover', 1, 'overflow', [4]],
    ['deck-agenda', 1, 'overflow', [2]],
    ['deck-agenda', 1, 'safeZone', [5]],
    ['video-title', 1, 'overflow', [3]],
    ['bulletin-schedule', 1, 'safeZone', [4, 7]],
    ['event-live', 1, 'safeZone', [3, 6]],
    ['launch-first-look', 1, 'safeZone', [7]],
    ['list-content', 1, 'safeZone', [1, 12]],
    ['comparison-studio', 1, 'safeZone', [1, 9]],
    ['carousel-questions', 1, 'safeZone', [1]],
    ['carousel-questions', 2, 'safeZone', [1]],
    ['tip-light', 1, 'safeZone', [1, 5]],
];
const legacyContrast = {
    default: [
        'minimal-quote/1/1',
        'organic-note/1/7',
        'social-announcement/1/5',
        'story-launch/1/5',
        'story-launch/1/8',
        'carousel-story/3/2',
        'deck-cover/1/4',
        'deck-agenda/3/2',
    ],
    dark: [
        'aurora-launch/1/6',
        'aurora-launch/1/9',
        'minimal-quote/1/1',
        'organic-note/1/7',
        'studio-offer/1/7',
        'social-announcement/1/5',
        'story-launch/1/5',
        'story-launch/1/8',
        'portrait-spotlight/1/4',
    ],
};
const knownIssues = new Set([
    ...legacyGeometry.flatMap(([template, page, check, layers]) =>
        layers.flatMap((layer) => Object.keys(kits).map((kit) => `${kit} ${template}/${page}/${layer}/${check}`)),
    ),
    ...Object.entries(legacyContrast).flatMap(([kit, layers]) => layers.map((layer) => `${kit} ${layer}/contrast`)),
]);

test('all Studio template pages render and meet text quality with both kits', { timeout: 600000 }, async () => {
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
                    const issues = await page.evaluate((input) => globalThis.StudioTemplateQuality.inspect(input), {
                        document,
                        pageId: source.id,
                        safeZone: template.safeZone,
                        fontUrls: renderer.fontUrls,
                        png: files[index].data,
                    });
                    for (const { layer, check, detail } of issues) {
                        const key = `${kitName} ${template.key}/${index + 1}/${layer}/${check}`;
                        if (!knownIssues.has(key)) failures.push(`${key}: ${detail}`);
                    }
                }
            }
        }
        assert.deepEqual(failures, []);
    } finally {
        await renderer.close();
    }
});
