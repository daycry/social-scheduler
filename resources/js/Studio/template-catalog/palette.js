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
    return saturation < 0.25 || light > 0.9 || light < 0.04;
}

export function isNeutral(color) {
    const solid = opaque(color);
    return neutral(solid, luminance(solid));
}

// Keep StudioTemplatePalette.php in sync. Both runtimes use the same test fixtures.
export function brandPalette([defaultInk, defaultAccent, defaultPaper, defaultPop], colors = [], darkPaper = null) {
    const palette = colors.filter((color) => typeof color === 'string' && hex.test(color)).map(opaque);
    const paperFallback = darkPaper ?? defaultPaper;
    if (!palette.length) return { ink: defaultInk, accent: defaultAccent, paper: paperFallback, pop: defaultPop };

    const entries = palette.map((color) => {
        const light = luminance(color);
        return { color, light, neutral: neutral(color, light) };
    });
    const neutrals = entries.filter((entry) => entry.neutral).sort((a, b) => a.light - b.light);
    const darkest = neutrals[0];
    const lightest = neutrals.at(-1);
    const dark = darkPaper !== null || entries[0].light < darkLuminance;
    const lightPaper = lightest?.light >= darkLuminance ? lightest.color : paperFallback;
    const paper = darkPaper ?? (dark ? (darkest?.color ?? paperFallback) : lightPaper);
    const ink = dark ? (lightest?.color ?? '#ffffff') : (darkest?.color ?? defaultInk);

    const surface = luminance(paper) + 0.05;
    const ranked = entries
        .filter((entry) => !entry.neutral)
        .map(({ color, light }) => {
            const tone = light + 0.05;
            return { color, contrast: Math.max(tone, surface) / Math.min(tone, surface) };
        })
        .filter(({ contrast }) => contrast >= 3)
        .sort((a, b) => b.contrast - a.contrast);
    const accent = ranked[0]?.color ?? defaultAccent;
    const accentKey = expanded(accent).toLowerCase();
    const pop = ranked.find(({ color }) => expanded(color).toLowerCase() !== accentKey)?.color ?? accent;
    return { ink, accent, paper, pop };
}
