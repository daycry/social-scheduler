import { Textbox } from 'fabric';
import { setStudioFontLibraryUrls } from '../../../resources/js/Studio/font-library.js';
import { studioFontFamily } from '../../../resources/js/Studio/fonts.js';
import { renderStudioFrame } from '../../../resources/js/Studio/frame-renderer.js';
import { createFromTemplate, STUDIO_TEMPLATES } from '../../../resources/js/Studio/templates.js';

type TestFont = { size: number; sha256: string; file_url: string };

export async function checkTemplateRender(fixture: TestFont, fontUrls: Record<string, string>) {
    setStudioFontLibraryUrls(fontUrls);
    const font = {
        ...fixture,
        id: '01938900-0000-7000-8000-000000000017',
        family: 'Space Grotesk de marca',
        status: 'ready',
        format: 'woff2',
        mime: 'font/woff2',
        style: 'normal',
        weight: 400,
    };
    const family = studioFontFamily(font);
    const kit = { palette: ['#172238ff', '#d86e', '#fff7e7'], fonts: [font.family], font_ids: [font.id] };
    const failures: string[] = [];
    let renderedPages = 0;
    let brandTexts = 0;

    for (const { key } of STUDIO_TEMPLATES) {
        const design = createFromTemplate(key, kit, [font]);
        for (const [index, page] of design.pages.entries()) {
            const label = `${key}/${index + 1}`;
            try {
                const scene = await renderStudioFrame(design, page.id, 0, [], [font], {
                    settled: true,
                    renderScale: 0.25,
                });
                try {
                    const objects = scene.canvas.getObjects();
                    if (objects.length !== page.elements.length) failures.push(`${label}: faltan capas`);
                    for (const [layerIndex, layer] of page.elements.entries()) {
                        if (layer.type !== 'text') continue;
                        const object = objects[layerIndex];
                        const field = `${label}/${layer.name} «${layer.text}»`;
                        if (!(object instanceof Textbox) || object.text !== layer.text) {
                            failures.push(`${field}: falta el texto`);
                            continue;
                        }
                        if (layer.fontFamily === font.family) {
                            if (object.fontFamily !== family) failures.push(`${field}: falta la cara privada`);
                            brandTexts++;
                        }
                        const lineWidth = Math.max(...object.textLines.map((_, line) => object.getLineWidth(line)));
                        if (Math.max(lineWidth, object.width) > layer.width + 1 || object.height > layer.height + 1) {
                            failures.push(`${field}: desborda la caja de ${layer.width}×${layer.height}`);
                        }
                    }
                    renderedPages++;
                } finally {
                    await scene.dispose();
                }
            } catch (error) {
                failures.push(`${label}: ${String(error)}`);
            }
        }
    }

    return { templates: STUDIO_TEMPLATES.length, renderedPages, brandTexts, failures };
}
