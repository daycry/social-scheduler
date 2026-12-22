import assert from 'node:assert/strict';
import test from 'node:test';
import { STUDIO_TEMPLATES, createFromTemplate } from '../../resources/js/Studio/templates.js';
import { contrast, expanded, mix } from '../../resources/js/Studio/template-catalog/palette.js';
import { textWidth } from '../../resources/js/Studio/text-fit.js';
import themes from '../Fixtures/studio/template-themes.json' with { type: 'json' };

const { kits, private_fonts: privateFonts } = themes;
const FIGURES = ['rect', 'ellipse', 'path'];
// Dibujos que pasan a propósito por debajo o por encima de un texto.
const DECORATION = ['Rejilla vertical', 'Rejilla horizontal', 'Halo', 'Tachado'];
const MARGIN = 72;
const GAP = 12;
const PADDING = 8;
const isPhoto = ({ type }) => type === 'image';
const isFigure = ({ type, name }) => FIGURES.includes(type) && !DECORATION.includes(name);
const colors = (paint) => (typeof paint === 'string' ? [paint] : paint.stops.map(({ color }) => color));
const transparent = (color) => expanded(color).slice(6) === '00';
const box = ({ x, y, width, height, scaleX, scaleY }) => ({
    left: x,
    top: y,
    right: x + width * scaleX,
    bottom: y + height * scaleY,
});
const corners = ({ left, top, right, bottom }) => [[left, top], [right, top], [right, bottom], [left, bottom]];
const grow = ({ left, top, right, bottom }, gap) => ({
    left: left - gap,
    top: top - gap,
    right: right + gap,
    bottom: bottom + gap,
});

/** Contorno de la figura: los trazos de rectas usan sus vértices y lo demás, su caja. */
function outline(layer) {
    if (layer.type !== 'path' || layer.path.some(([command]) => !['M', 'L', 'Z'].includes(command))) return corners(box(layer));
    const angle = (layer.rotation * Math.PI) / 180;
    return layer.path.filter(([command]) => command !== 'Z').map(([, px, py]) => {
        const [dx, dy] = [px * layer.scaleX, py * layer.scaleY];
        return [layer.x + dx * Math.cos(angle) - dy * Math.sin(angle), layer.y + dx * Math.sin(angle) + dy * Math.cos(angle)];
    });
}
const edges = (points) => points.map((point, index) => [point, points[(index + 1) % points.length]]);
const within = (points, [x, y]) => edges(points).reduce((inside, [[ax, ay], [bx, by]]) =>
    (ay > y) !== (by > y) && x < ((bx - ax) * (y - ay)) / (by - ay) + ax ? !inside : inside, false);
const side = ([ax, ay], [bx, by], [px, py]) => Math.sign((bx - ax) * (py - ay) - (by - ay) * (px - ax));
const cross = ([a, b], [c, d]) => side(a, b, c) !== side(a, b, d) && side(c, d, a) !== side(c, d, b);
const touches = (points, area) =>
    edges(points).some((edge) => edges(corners(area)).some((other) => cross(edge, other))) ||
    within(points, corners(area)[0]) || within(corners(area), points[0]);
const contains = (points, area) =>
    corners(area).every((corner) => within(points, corner)) &&
    !edges(points).some((edge) => edges(corners(area)).some((other) => cross(edge, other)));

/** Caja de la tinta: Fabric pone la línea base a 0,88 em y una mayúscula mide como mucho 0,86 em. */
function inkBox(layer) {
    const { text, x, y, width, fontSize, lineHeight, charSpacing, textAlign, rotation } = layer;
    if (rotation) return null;
    const font = { family: layer.fontFamily, weight: layer.fontWeight, style: layer.fontStyle };
    const lines = text.split('\n');
    const widest = Math.max(...lines.map((line) => textWidth(line, font, charSpacing))) * (fontSize / 1000);
    const left = textAlign === 'right' ? x + width - widest : textAlign === 'center' ? x + (width - widest) / 2 : x;
    const baseline = y + fontSize * 0.88 + (lines.length - 1) * fontSize * 1.13 * lineHeight;
    const descends = /[gjpqyç,;]/.test(lines.at(-1));
    return { left, right: left + widest, top: y + fontSize * 0.14, bottom: baseline + (descends ? fontSize * 0.2 : 0) };
}

/** Colores que hay debajo del centro de una capa, o null si es una foto. */
function backdrop(page, index) {
    const own = box(page.elements[index]);
    const center = [(own.left + own.right) / 2, (own.top + own.bottom) / 2];
    const below = page.elements.slice(0, index).findLast(
        (layer) => (isPhoto(layer) || (isFigure(layer) && layer.opacity === 1 && !transparent(colors(layer.fill)[0]))) &&
            within(outline(layer), center),
    );
    if (below) return isPhoto(below) ? null : colors(below.fill);
    return colors(page.background);
}

function pages(kit = {}) {
    return STUDIO_TEMPLATES.flatMap(({ key }) =>
        createFromTemplate(key, kit, privateFonts).pages.map((page, index) => ({ page, label: `${key}/${index + 1}` })));
}

test('ninguna figura se confunde con el fondo donde va con ningún kit', () => {
    const failures = [];
    for (const [kitName, kit] of Object.entries(kits)) {
        for (const { page, label } of pages(kit)) {
            for (const [index, layer] of page.elements.entries()) {
                const surface = isFigure(layer) && backdrop(page, index);
                if (!surface) continue;
                const paint = transparent(colors(layer.fill)[0]) ? layer.stroke : layer.fill;
                const worst = Math.min(...colors(paint).flatMap((color) =>
                    surface.map((under) => contrast(mix(under, color, layer.opacity), under))));
                // Una tarjeta se separa del papel también por la sombra o por su contenido.
                const minimum = layer.theme?.fill?.slot === 'card' ? 1.07 : layer.opacity < 1 ? 1.2 : 1.3;
                if (worst < minimum) failures.push(`${kitName} ${label}/${layer.name}: ${worst.toFixed(2)}:1`);
            }
        }
    }
    assert.deepEqual(failures, []);
});

test('las dos opciones del duelo se distinguen entre sí con cualquier kit', () => {
    for (const [name, kit] of Object.entries(kits)) {
        const { elements } = createFromTemplate('versus-feed', kit).pages[0];
        const [first, second] = ['A', 'B'].map((option) => elements.find((layer) => layer.name === `Fondo de la opción ${option}`).fill);
        assert.ok(contrast(first, second) >= 1.3, `${name}: ${first} y ${second}`);
    }
});

test('ninguna figura ni foto cruza un texto ni se le pega', () => {
    const failures = [];
    for (const [kitName, kit] of Object.entries(kits)) {
        for (const { page, label } of pages(kit)) {
            for (const [index, layer] of page.elements.entries()) {
                const ink = layer.type === 'text' && inkBox(layer);
                if (!ink) continue;
                const solid = (other) => isPhoto(other) || (isFigure(other) && other.opacity === 1);
                // Lo que queda debajo de la tarjeta o del botón que contiene el texto no se ve.
                const holder = page.elements.findLastIndex((other, position) =>
                    position < index && solid(other) && contains(outline(other), grow(ink, PADDING)));
                for (const [position, other] of page.elements.entries()) {
                    if (position <= holder || (!isFigure(other) && !isPhoto(other))) continue;
                    if (touches(outline(other), grow(ink, GAP))) failures.push(`${kitName} ${label}: ${other.name} ↔ ${layer.name}`);
                }
            }
        }
    }
    assert.deepEqual([...new Set(failures)], []);
});

test('las figuras y las fotos llegan al borde o respetan el margen de la página', () => {
    const failures = [];
    for (const { key, width } of STUDIO_TEMPLATES) {
        for (const [index, page] of createFromTemplate(key).pages.entries()) {
            for (const layer of page.elements) {
                if (!isFigure(layer) && !isPhoto(layer)) continue;
                const { left, right } = box(layer);
                const free = (distance) => distance > 0 && distance < MARGIN;
                // Un elemento rotado o dentro de una composición a sangre no define margen propio.
                if (layer.rotation || layer.name === 'Banderín') continue;
                if (free(left) || free(width - right)) {
                    failures.push(`${key}/${index + 1}/${layer.name}: ${Math.round(left)} · ${Math.round(width - right)}`);
                }
            }
        }
    }
    assert.deepEqual(failures, []);
});

test('la mayoría de los diseños ofrece una foto que el usuario puede cambiar', () => {
    const families = new Set(STUDIO_TEMPLATES.map(({ family }) => family));
    const illustrated = new Set(STUDIO_TEMPLATES.filter(({ key }) =>
        createFromTemplate(key).pages.some(({ elements }) => elements.some(isPhoto))).map(({ family }) => family));
    assert.deepEqual([...families].filter((family) => !illustrated.has(family)).sort(), [
        'Cartel de evento', 'El dato', 'Neón', 'Reseña', 'Suizo', '¿Cuál gana?',
    ].sort());
});
