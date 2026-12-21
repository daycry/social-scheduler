import metrics from './font-metrics.json' with { type: 'json' };
import { studioFontLibraryFamily } from './font-library.js';

// StudioTextFit.php calcula lo mismo. Las dos versiones comparten font-metrics.json y tests/Fixtures/studio/text-fit.json.
const position = new Map([...metrics.chars].map((char, index) => [char, index]));
const usableWidth = 0.98;
const minimumRatio = 0.6;
const rounding = 0.001;

// Avances prudentes para una fuente propia de la marca, cuyo archivo no se mide.
function estimatedAdvance(char) {
    if (/[MWm@%]/.test(char)) return 1320;
    if (/[ilIjtf.,:! '′]/.test(char)) return 552;
    if (/[abdeghknopquvxyz]/.test(char)) return 876;
    return char === 'r' ? 684 : 972;
}

function advances({ family, weight, style }) {
    const styles = metrics.families[studioFontLibraryFamily(family)?.family];
    if (!styles) return estimatedAdvance;
    const byWeight = styles[style] ?? styles.normal;
    const weights = Object.keys(byWeight).map(Number);
    const widths = byWeight[weights.find((candidate) => candidate >= weight) ?? weights.at(-1)];
    return (char) => widths[position.get(char)] ?? estimatedAdvance(char);
}

const measured = (text, advance, charSpacing) => [...text].reduce((sum, char) => sum + advance(char) + charSpacing, 0);

/** Ancho de una línea en milésimas del cuerpo. La última letra no lleva espaciado. */
export const textWidth = (text, font, charSpacing = 0) => measured(text, advances(font), charSpacing) - charSpacing;

/** Líneas que ocupa el texto con los saltos automáticos incluidos, o Infinity si una palabra no cabe en la caja. */
export function textLines(text, width, font, size, charSpacing = 0) {
    const advance = advances(font);
    const limit = (width * usableWidth * 1000) / size + rounding + charSpacing;
    const measure = (word) => measured(word, advance, charSpacing);
    const space = measure(' ');
    let lines = 0;
    for (const paragraph of text.split('\n')) {
        let used = 0;
        lines++;
        for (const word of paragraph.split(' ')) {
            const length = measure(word);
            if (length > limit) return Infinity;
            if (used > 0 && used + space + length > limit) {
                lines++;
                used = length;
            } else {
                used += (used > 0 ? space : 0) + length;
            }
        }
    }
    return lines;
}

/** Mayor cuerpo con el que la fuente nueva ocupa las mismas líneas que la original, o null si no cabe ni en el mínimo. */
export function fittedFontSize(text, width, original, replacement, size, charSpacing = 0) {
    // El editor ensancha la caja hasta la palabra más larga: ese es el sitio que ya ocupaba el texto.
    const longest = Math.max(...text.split(/[ \n]/).map((word) => textWidth(word, original, charSpacing)));
    const room = Math.max(width, (longest * size) / 1000 / usableWidth);
    const lines = textLines(text, room, original, size, charSpacing);
    const step = Math.max(1, Math.floor(size / 60));
    for (let candidate = size; candidate >= size * minimumRatio; candidate -= step) {
        if (textLines(text, room, replacement, candidate, charSpacing) <= lines) return candidate;
    }
    return null;
}
