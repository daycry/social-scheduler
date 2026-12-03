import catalog from './font-library.json' with { type: 'json' };
import { STUDIO_FONT_WEIGHTS } from './font-weights.js';

const categories = {
    sans: 'Sans',
    display: 'Display',
    condensada: 'Condensadas',
    serif: 'Serif',
    manuscrita: 'Manuscritas',
    mono: 'Monoespaciadas',
};
const retiredFamilies = new Set(['georgia', 'verdana', 'trebuchet ms', 'times new roman']);
const byFamily = new Map(catalog.map((font) => [font.family.toLowerCase(), font]));
export const studioFontLibraryFamily = (family) => byFamily.get(family?.trim().toLowerCase());
let urls = {};

export function setStudioFontLibraryUrls(assets) {
    urls = assets;
}

export function studioFontLibraryUrl(file) {
    return urls[file];
}

export function libraryFontFace({ fontFamily, fontStyle = 'normal' }) {
    const font = studioFontLibraryFamily(fontFamily);
    if (!font) return;
    const style = Object.hasOwn(font.files, fontStyle) ? fontStyle : 'normal';
    const { package: name, files, weights } = font;
    return { file: files[style], family: `StudioFont_OFL_${name.split('/')[1]}`, style, weights };
}

export function studioFontWeightChoices(family, current = 400, privateWeights = []) {
    const font = studioFontLibraryFamily(family);
    if (!font)
        return privateWeights.length
            ? [...new Set([...privateWeights, current])].sort((a, b) => a - b)
            : STUDIO_FONT_WEIGHTS;
    const [min, max = min] = font.weights;
    const available = STUDIO_FONT_WEIGHTS.filter((weight) => weight >= min && weight <= max);
    if (font.weights.length === 1 && min < 700) available.push(700); // Chromium can synthesize bold.
    return [...new Set([...available, ...privateWeights, current])].sort((a, b) => a - b);
}

export function studioFontGroups(brandFamilies, current) {
    const names = [...new Set(brandFamilies)].sort();
    const groups = [{ label: 'Sistema', families: names.includes('Arial') ? [] : ['Arial'] }];
    for (const [category, label] of Object.entries(categories)) {
        groups.push({
            label,
            families: catalog
                .filter((font) => font.category === category && !names.includes(font.family))
                .map((font) => font.family),
        });
    }
    groups.push({ label: 'Familias de esta marca', families: names });
    if (
        current &&
        !retiredFamilies.has(current.toLowerCase()) &&
        !/^StudioFont_/i.test(current) &&
        !groups.some((group) => group.families.includes(current))
    )
        groups.push({ label: 'Familia actual', families: [current] });
    return groups.filter((group) => group.families.length);
}
