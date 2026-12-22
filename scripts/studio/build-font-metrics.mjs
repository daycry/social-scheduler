import { readFile, writeFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
import { chromium } from 'playwright';
import catalog from '../../resources/js/Studio/font-library.json' with { type: 'json' };
import { libraryFontFiles } from './library-font-files.mjs';

const range = (from, to) =>
    Array.from({ length: to - from + 1 }, (_, index) => String.fromCodePoint(from + index)).join('');
const chars = range(0x20, 0x7e) + range(0xa1, 0xac) + range(0xae, 0xff) + 'Œœ–—‘’“”•…′″€−';
const steps = [400, 700, 900];

/** Anchuras de avance en milésimas de em. El editor y el servidor las comparten para que cada texto acabe con el mismo cuerpo. */
export async function measureLibraryFonts() {
    const files = new Map((await libraryFontFiles()).map(({ name, file }) => [name, file]));
    const faces = [];
    for (const { family, weights, files: styles } of catalog) {
        const [min, max = min] = weights;
        for (const [style, name] of Object.entries(styles)) {
            faces.push({
                family,
                style,
                weights: [...new Set(steps.map((weight) => Math.min(max, Math.max(min, weight))))],
                range: `${min} ${max}`,
                data: (await readFile(files.get(name))).toString('base64'),
            });
        }
    }
    const browser = await chromium.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const measured = await page.evaluate(
            async ({ faces, chars }) => {
                const context = document.createElement('canvas').getContext('2d');
                const result = {};
                for (const [index, { family, style, weights, range, data }] of faces.entries()) {
                    const face = new FontFace(`Metric${index}`, `url(data:font/woff2;base64,${data})`, {
                        weight: range,
                    });
                    document.fonts.add(await face.load());
                    for (const weight of weights) {
                        context.font = `${weight} 1000px Metric${index}, Arial`;
                        ((result[family] ??= {})[style] ??= {})[weight] = [...chars].map((char) =>
                            Math.round(context.measureText(char).width),
                        );
                    }
                }
                return result;
            },
            { faces, chars },
        );
        return { chars, families: measured };
    } finally {
        await browser.close();
    }
}

export function serializeFontMetrics({ chars, families }) {
    const lines = Object.entries(families).map(
        ([family, styles]) => `        ${JSON.stringify(family)}: ${JSON.stringify(styles)}`,
    );
    return `{\n    "chars": ${JSON.stringify(chars)},\n    "families": {\n${lines.join(',\n')}\n    }\n}\n`;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    await writeFile(
        new URL('../../resources/js/Studio/font-metrics.json', import.meta.url),
        serializeFontMetrics(await measureLibraryFonts()),
    );
}
