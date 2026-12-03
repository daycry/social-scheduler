import fs from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import catalog from '../../resources/js/Studio/font-library.json' with { type: 'json' };

// Neither the document nor a URL can supply filesystem paths. Expose only exact catalog files.
export async function libraryFontFiles() {
    const root = await fs.realpath(fileURLToPath(new URL('../../node_modules/', import.meta.url)));
    const faces = catalog.flatMap((font) => Object.values(font.files).map((name) => ({ package: font.package, name })));
    return Promise.all(
        faces.map(async ({ package: packageName, name }) => {
            const file = path.join(root, packageName, 'files', name);
            const real = await fs.realpath(file);
            const sameFile = process.platform === 'win32' ? real.toLowerCase() === file.toLowerCase() : real === file;
            if (!sameFile) throw new Error(`La fuente del Estudio no admite enlaces externos: ${name}.`);
            const stat = await fs.stat(file);
            if (!stat.isFile() || stat.size < 4 || stat.size > 8 * 1024 ** 2)
                throw new Error(`Archivo de fuente del Estudio no válido: ${name}.`);
            return { name, file, size: stat.size, mime: 'font/woff2' };
        }),
    );
}
