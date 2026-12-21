import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { applyTheme } from '../../resources/js/Studio/template-catalog/theme.js';
import { STUDIO_TEMPLATES, compileStudioTemplate, createFromTemplate } from '../../resources/js/Studio/templates.js';

const fixture = new URL('../../tests/Fixtures/studio/template-themes.json', import.meta.url);
const sha1 = (text) => createHash('sha1').update(text).digest('hex').slice(0, 12);

/** El documento completo en una forma única: sin identificadores, que son nuevos en cada copia, y con las claves en orden. */
function canonical(document) {
    return JSON.stringify(document, (key, value) => {
        if (key === 'id') return undefined;
        if (value === null || typeof value !== 'object' || Array.isArray(value)) return value;
        const names = Object.keys(value).sort();
        return names.length ? Object.fromEntries(names.map((name) => [name, value[name]])) : [];
    });
}

/**
 * Huella de lo que crea cada plantilla con cada kit. El editor y el servidor deben llegar a la misma.
 * `kits` tiene una por plantilla, con los textos que conservan su fuente; `samples`, una por kit con las de todas las plantillas.
 */
export function themeDigests({ kits, samples, private_fonts: privateFonts }) {
    const digest = (key, kit) => sha1(canonical(createFromTemplate(key, kit, privateFonts)));
    const keptFonts = (key, kit) => applyTheme(compileStudioTemplate(key).document, kit, privateFonts).keptFonts;
    return {
        kits: Object.fromEntries(
            Object.entries(kits).map(([name, kit]) => [
                name,
                Object.fromEntries(STUDIO_TEMPLATES.map(({ key }) => [key, `${digest(key, kit)} ${keptFonts(key, kit)}`])),
            ]),
        ),
        samples: samples.map((kit) => sha1(STUDIO_TEMPLATES.map(({ key }) => digest(key, kit)).join('\n'))),
    };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const data = JSON.parse(readFileSync(fixture, 'utf8'));
    writeFileSync(fixture, JSON.stringify({ ...data, digests: themeDigests(data) }, null, 4) + '\n');
}
