import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { applyTheme } from '../../resources/js/Studio/template-catalog/theme.js';
import { STUDIO_TEMPLATES, compileStudioTemplate } from '../../resources/js/Studio/templates.js';

const fixture = new URL('../../tests/Fixtures/studio/template-themes.json', import.meta.url);

/** Una línea por color o fuente que sigue un rol de tema, con el valor que ha recibido. */
export function themeLines({ pages }) {
    const value = (role) =>
        typeof role.value === 'string' ? role.value : `${role.value.family}|${role.value.weight}|${role.value.size}`;
    const lines = (node, place) =>
        Object.entries(node.theme ?? {}).map(([path, role]) => `${place}.${path}=${value(role)}`);
    return pages.flatMap((page, index) => [
        ...lines(page, index),
        ...page.elements.flatMap((element, position) => lines(element, `${index}.${position}`)),
    ]);
}

/** Huella de cada plantilla con cada kit de la muestra. El editor y el servidor deben llegar a la misma. */
export function themeDigests({ kits, private_fonts: privateFonts }) {
    return Object.fromEntries(
        Object.entries(kits).map(([name, kit]) => [
            name,
            Object.fromEntries(
                STUDIO_TEMPLATES.map(({ key }) => {
                    const { document, keptFonts } = applyTheme(compileStudioTemplate(key).document, kit, privateFonts);
                    const digest = createHash('sha1').update(themeLines(document).join('\n')).digest('hex');
                    return [key, `${digest.slice(0, 12)} ${keptFonts}`];
                }),
            ),
        ]),
    );
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const data = JSON.parse(readFileSync(fixture, 'utf8'));
    writeFileSync(fixture, JSON.stringify({ ...data, digests: themeDigests(data) }, null, 4) + '\n');
}
