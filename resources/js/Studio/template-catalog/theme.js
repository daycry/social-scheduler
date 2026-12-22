import { studioFontLibraryFamily } from '../font-library.js';
import { isActiveStudioFont } from '../fonts.js';
import { fittedFontSize } from '../text-fit.js';
import { brandPalette, contrast, expanded, mix } from './palette.js';

// StudioTemplateTheme.php aplica las mismas reglas. tests/Fixtures/studio/template-themes.json comprueba que coinciden.
const fontName = /^(?!StudioFont_)[\p{L}\p{N}][\p{L}\p{N} ._-]{0,99}(?![\s\S])/iu;
const mixSteps = 20;

/** Conserva el color si se distingue de su fondo. Los vivos se aclaran u oscurecen; la tinta cambia por otro color de la paleta. */
function legible(color, surface, minimum, slot, palette) {
    if (contrast(color, surface) >= minimum) return color;
    const target = contrast('#000000', surface) >= contrast('#ffffff', surface) ? '#000000' : '#ffffff';
    if (slot === 'accent' || slot === 'pop') {
        for (let step = 1; step < mixSteps; step++) {
            const shade = mix(color, target, step / mixSteps);
            if (contrast(shade, surface) >= minimum) return shade;
        }
        return target;
    }
    return [palette.ink, palette.paper].find((candidate) => contrast(candidate, surface) >= minimum) ?? target;
}

export function resolveColor({ slot, color, on, min, alpha }, palette) {
    const base = slot ? palette[slot] : color;
    const result = on ? legible(base, palette[on] ?? on, min, slot, palette) : base;
    return alpha ? '#' + expanded(result).slice(0, 6) + alpha : result;
}

function target(node, path) {
    const keys = path.split('.');
    const last = keys.pop();
    const owner = keys.reduce((value, key) => value?.[key], node);
    return owner && typeof owner === 'object' && Object.hasOwn(owner, last) ? [owner, last] : null;
}

/** Una capa retocada a mano ya no tiene el valor que puso el tema y conserva su color. */
function applyColors(node, palette) {
    for (const [path, role] of Object.entries(node.theme ?? {})) {
        if (path === 'font') continue;
        const place = target(node, path);
        if (!place || place[0][place[1]] !== role.value) continue;
        place[0][place[1]] = role.value = resolveColor(role, palette);
    }
}

function brandFont(role, fonts, activeFamilies) {
    const candidate = role === 'display' ? fonts[0] : (fonts[1] ?? fonts[0]);
    if (typeof candidate !== 'string' || !fontName.test(candidate)) return null;
    const bundled = studioFontLibraryFamily(candidate);
    if (bundled) return { family: bundled.family, weights: bundled.weights };
    return activeFamilies.has(candidate) ? { family: candidate, weights: [100, 900] } : null;
}

const nearestWeight = (weight, weights) =>
    weights?.length ? Math.min(weights.at(-1), Math.max(weights[0], weight)) : weight;

/** Devuelve true si la fuente de la marca no cabe y la capa conserva la de la plantilla. */
function applyFont(element, fonts, activeFamilies) {
    const role = element.theme?.font;
    if (!role || element.fontFamily !== role.value.family) return false;
    if (element.fontSize !== role.value.size) role.size = element.fontSize;
    if (element.fontWeight !== role.value.weight) role.weight = element.fontWeight;

    const style = element.fontStyle;
    // La fuente propia puede no tener el grosor que la plantilla pide a la de la marca.
    const own =
        element.fontFamily === role.family
            ? element.fontWeight
            : nearestWeight(role.weight, studioFontLibraryFamily(role.family)?.weights);
    let next = { family: role.family, weight: own, size: role.size };
    let kept = false;
    const brand = brandFont(role.role, fonts, activeFamilies);
    if (brand && brand.family !== role.family) {
        const weight = nearestWeight(role.weight, brand.weights);
        const size = fittedFontSize(
            element.text,
            element.width,
            { ...next, style },
            { family: brand.family, weight, style },
            role.size,
            element.charSpacing,
        );
        kept = size === null;
        if (!kept) next = { family: brand.family, weight, size };
    }
    if (next.family !== element.fontFamily) delete element.font_id;
    Object.assign(element, { fontFamily: next.family, fontWeight: next.weight, fontSize: next.size });
    role.value = next;
    return kept;
}

/** Aplica un kit sobre los roles del documento. `keptFonts` cuenta los textos donde la fuente de la marca no cabe. */
export function applyTheme(document, kit = {}, privateFonts = []) {
    const { palette: defaults, darkPaper } = document.theme;
    const palette = brandPalette(defaults, Array.isArray(kit?.palette) ? kit.palette : [], darkPaper);
    const fonts = Array.isArray(kit?.fonts) ? kit.fonts : [];
    const activeFamilies = new Set(privateFonts.filter(isActiveStudioFont).map(({ family }) => family));
    let keptFonts = 0;
    const visit = (elements) => {
        for (const element of elements) {
            applyColors(element, palette);
            if (applyFont(element, fonts, activeFamilies)) keptFonts++;
            if (element.type === 'group') visit(element.elements);
        }
    };
    for (const page of document.pages) {
        applyColors(page, palette);
        visit(page.elements);
    }
    return { document, keptFonts };
}
