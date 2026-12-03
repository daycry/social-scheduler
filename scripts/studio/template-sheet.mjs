import fs from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { parseArgs } from 'node:util';
import { STUDIO_TEMPLATES, createFromTemplate } from '../../resources/js/Studio/templates.js';
import { openStudioRenderer } from './static-renderer.mjs';

export function templateSheetDesigns(key, kit = {}) {
    const selection =
        key === undefined ? STUDIO_TEMPLATES : STUDIO_TEMPLATES.filter((template) => template.key === key);
    if (!selection.length) throw new Error(`Plantilla desconocida: ${key}`);
    return selection.map((template) => ({ template, document: createFromTemplate(template.key, kit) }));
}

async function writeContactSheet(directory, designs) {
    const renderer = await openStudioRenderer();
    try {
        const page = await renderer.context.newPage();
        await page.goto(renderer.origin);
        const count = designs.reduce((total, { document }) => total + document.pages.length, 0);
        await page.evaluate((count) => {
            const canvas = document.createElement('canvas');
            canvas.id = 'sheet';
            const columns = Math.min(5, count);
            canvas.width = columns * 260;
            canvas.height = Math.ceil(count / columns) * 260;
            document.body.append(canvas);
            const context = canvas.getContext('2d');
            context.fillStyle = '#e9e9ec';
            context.fillRect(0, 0, canvas.width, canvas.height);
        }, count);
        let next = 0;
        for (const { template, document } of designs) {
            const files = await renderer.render({
                document,
                pageIds: document.pages.map((source) => source.id),
                format: 'png',
            });
            await page.evaluate(
                async ({ thumbnails, start }) => {
                    const canvas = document.getElementById('sheet');
                    const context = canvas.getContext('2d');
                    context.font = '14px Arial';
                    context.fillStyle = '#18181b';
                    context.textAlign = 'center';
                    const columns = canvas.width / 260;
                    for (const [index, { data, label }] of thumbnails.entries()) {
                        const bytes = Uint8Array.from(atob(data), (byte) => byte.charCodeAt(0));
                        const image = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
                        try {
                            const x = ((start + index) % columns) * 260;
                            const y = Math.floor((start + index) / columns) * 260;
                            const scale = Math.min(240 / image.width, 220 / image.height);
                            const width = image.width * scale,
                                height = image.height * scale;
                            context.drawImage(image, x + (260 - width) / 2, y + 10 + (220 - height) / 2, width, height);
                            context.fillText(label, x + 130, y + 249, 246);
                        } finally {
                            image.close();
                        }
                    }
                },
                {
                    start: next,
                    thumbnails: files.map((file, index) => ({
                        data: file.data,
                        label: `${template.key} · ${index + 1}/${files.length}`,
                    })),
                },
            );
            next += files.length;
        }
        const image = await page.locator('#sheet').evaluate((canvas) => canvas.toDataURL('image/png').split(',')[1]);
        await fs.mkdir(directory, { recursive: true });
        const file = path.join(directory, 'template-sheet.png');
        await fs.writeFile(file, Buffer.from(image, 'base64'));
        return file;
    } finally {
        await renderer.close();
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const { positionals, values } = parseArgs({
        options: { key: { type: 'string' }, kit: { type: 'string' } },
        allowPositionals: true,
    });
    if (positionals.length !== 1)
        throw new Error('Uso: node scripts/studio/template-sheet.mjs <directorio> [--key clave] [--kit archivo.json]');
    const kit = values.kit ? JSON.parse(await fs.readFile(values.kit, 'utf8')) : {};
    if (!kit || typeof kit !== 'object' || Array.isArray(kit)) throw new Error('El kit debe ser un objeto JSON.');
    const file = await writeContactSheet(path.resolve(positionals[0]), templateSheetDesigns(values.key, kit));
    process.stdout.write(`${file}\n`);
}
