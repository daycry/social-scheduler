import { studioFontLibraryFamily } from '../font-library.js';
import { isActiveStudioFont } from '../fonts.js';
import { brandPalette, expanded, luminance } from './palette.js';

const fontName = /^(?!StudioFont_)[\p{L}\p{N}][\p{L}\p{N} ._-]{0,99}(?![\s\S])/iu;

// Conserva la tinta de marca cuando alcanza el contraste de texto normal.
export function readableInk(background, preferred) {
    const bg = luminance(background) + 0.05;
    const ink = luminance(preferred) + 0.05;
    if (Math.max(bg, ink) / Math.min(bg, ink) >= 4.5) return preferred;
    return bg / 0.05 >= 1.05 / bg ? '#000000' : '#ffffff';
}

export function templateTheme(defaults, kit, privateFonts) {
    const colors = Array.isArray(kit?.palette) ? kit.palette : [];
    const palette = brandPalette(defaults.palette, colors, defaults.darkPaper);
    const activeFamilies = new Set(privateFonts.filter(isActiveStudioFont).map(({ family }) => family));
    return { palette, fonts: defaults.fonts, brandFonts: Array.isArray(kit?.fonts) ? kit.fonts : [], activeFamilies };
}

export function resolveStyle(expression, theme) {
    if (typeof expression === 'string') return expression;
    if (expression.slot) return theme.palette[expression.slot];
    if (expression.alpha) return '#' + expanded(resolveStyle(expression.alpha, theme)) + expression.opacity;
    if (expression.readable) {
        const { surface, color } = expression.readable;
        return readableInk(resolveStyle(surface, theme), resolveStyle(color, theme));
    }

    const { font: role, style, room, fallbackRole = role, requireDisplay } = expression;
    const fallback = theme.fonts[fallbackRole];
    const [display, text] = theme.brandFonts;
    const candidate = role === 'display' ? display : (text ?? display);
    if (typeof candidate !== 'string' || !fontName.test(candidate)) return fallback;

    const bundled = studioFontLibraryFamily(candidate);
    if (requireDisplay && bundled && !['display', 'condensada'].includes(bundled.category)) return fallback;
    const profile =
        bundled?.family === 'Unbounded'
            ? 'wide'
            : bundled?.category === 'condensada'
              ? 'condensed'
              : bundled?.category === 'mono'
                ? 'mono'
                : 'regular';
    if (bundled?.files[style] && room[profile]) return bundled.family;
    if (theme.activeFamilies.has(candidate) && room.private) return candidate;
    return fallback;
}

const isBinding = (value) => ['slot', 'alpha', 'readable', 'font'].some((key) => Object.hasOwn(value, key));

export function materialize(node, theme, record, path = []) {
    if (Array.isArray(node)) return node.map((item, index) => materialize(item, theme, record, [...path, index]));
    if (node === null || typeof node !== 'object') return node;
    if (isBinding(node)) {
        record?.(path, node);
        return resolveStyle(node, theme);
    }
    return Object.fromEntries(
        Object.entries(node).map(([key, value]) => [key, materialize(value, theme, record, [...path, key])]),
    );
}
