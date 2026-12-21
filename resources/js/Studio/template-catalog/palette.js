const hex = /^#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})(?![\s\S])/i;
const darkLuminance = 0.1;
const weights = [0.2126, 0.7152, 0.0722];

export function expanded(color) {
    const digits = color.slice(1);
    return digits.length <= 4 ? [...digits].map((digit) => digit.repeat(2)).join('') : digits;
}

function channels(color) {
    return expanded(color)
        .slice(0, 6)
        .match(/../g)
        .map((part) => parseInt(part, 16));
}

function opaque(color) {
    const digits = expanded(color);
    if (digits.length === 6) return color;
    if (digits.slice(6).toLowerCase() === 'ff') return '#' + digits.slice(0, 6);
    const alpha = parseInt(digits.slice(6), 16) / 255;
    return (
        '#' +
        channels(color)
            .map((channel) =>
                Math.round(channel * alpha + 255 * (1 - alpha))
                    .toString(16)
                    .padStart(2, '0'),
            )
            .join('')
    );
}

export function luminance(color) {
    return channels(color).reduce((sum, byte, index) => {
        const channel = byte / 255;
        const linear = channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
        return sum + weights[index] * linear;
    }, 0);
}

function neutral(color, light) {
    const rgb = channels(color);
    const max = Math.max(...rgb);
    const min = Math.min(...rgb);
    const saturation = max === min ? 0 : (max - min) / (255 - Math.abs(max + min - 255));
    // Un blanco roto tiene mucha saturación con muy poco color.
    return saturation < 0.25 || max - min < 26 || light > 0.9 || light < 0.04;
}

export function isNeutral(color) {
    const solid = opaque(color);
    return neutral(solid, luminance(solid));
}

export function contrast(first, second) {
    const [a, b] = [luminance(first) + 0.05, luminance(second) + 0.05];
    return Math.max(a, b) / Math.min(a, b);
}

export function mix(from, to, amount) {
    const target = channels(to);
    return (
        '#' +
        channels(from)
            .map((channel, index) =>
                Math.round(channel * (1 - amount) + target[index] * amount)
                    .toString(16)
                    .padStart(2, '0'),
            )
            .join('')
    );
}

/**
 * Las tarjetas son blancas salvo que desaparezcan sobre el papel; entonces se tiñen con la tinta.
 * `block` es un segundo bloque junto al acento: la tinta, o su versión aclarada si la marca usa el mismo color para ambos.
 */
function withSurfaces({ ink, accent, paper, pop }) {
    const dark = luminance(paper) < darkLuminance;
    const card = !dark && contrast('#ffffff', paper) >= 1.08 ? '#ffffff' : mix(paper, ink, dark ? 0.12 : 0.07);
    const block = contrast(ink, accent) >= 1.3 ? ink : mix(ink, paper, 0.25);
    return { ink, accent, paper, pop, card, block };
}

// Keep StudioTemplatePalette.php in sync. Both runtimes use the same test fixtures.
export function brandPalette([defaultInk, defaultAccent, defaultPaper, defaultPop], colors = [], darkPaper = null) {
    const palette = colors.filter((color) => typeof color === 'string' && hex.test(color)).map(opaque);
    if (!palette.length)
        return withSurfaces({
            ink: defaultInk,
            accent: defaultAccent,
            paper: darkPaper ?? defaultPaper,
            pop: defaultPop,
        });

    const entries = palette.map((color) => {
        const light = luminance(color);
        return { color, light, neutral: neutral(color, light) };
    });
    const byLight = entries.toSorted((a, b) => a.light - b.light);
    const neutrals = byLight.filter((entry) => entry.neutral);
    const darkest = neutrals[0];
    const lightest = neutrals.at(-1);
    // Solo un neutro oscuro sirve de papel. Un color de marca oscuro (azul marino, verde botella) pasa a ser la tinta.
    const dark = darkPaper !== null || (entries[0].neutral && entries[0].light < darkLuminance);
    const paper = darkPaper ?? (dark ? darkest.color : lightest?.light >= 0.5 ? lightest.color : defaultPaper);
    const brandInk = byLight[0].light < darkLuminance ? byLight[0].color : null;
    // Sobre cualquier papel se lee el blanco o el negro.
    const inks = [...(dark ? [lightest?.color] : [darkest?.color, brandInk, defaultInk]), '#000000', '#ffffff'];
    const ink = inks.find((color) => color && contrast(color, paper) >= 4.5);

    const vivid = entries
        .filter((entry) => !entry.neutral)
        .map(({ color }) => ({ color, contrast: contrast(color, paper) }))
        .sort((a, b) => b.contrast - a.contrast);
    // Un vivo claro (amarillo sobre blanco) sigue siendo el color de la marca si no hay otro que contraste más.
    const ranked = [3, 1.3]
        .map((minimum) => vivid.filter((entry) => entry.contrast >= minimum))
        .find((candidates) => candidates.length);
    const accent = ranked?.[0].color ?? (contrast(defaultAccent, paper) >= 3 ? defaultAccent : ink);
    const accentKey = expanded(accent).toLowerCase();
    const pop = ranked?.find(({ color }) => expanded(color).toLowerCase() !== accentKey)?.color ?? accent;
    return withSurfaces({ ink, accent, paper, pop });
}
