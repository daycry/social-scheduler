import { newElement } from '../document.js';
import { studioFontLibraryFamily } from '../font-library.js';

const bold = 800;
const placeholder = '#000000';
const readable = 4.5;
const visible = 2;

export const ink = { slot: 'ink' };
export const accent = { slot: 'accent' };
export const paper = { slot: 'paper' };
export const pop = { slot: 'pop' };
export const card = { slot: 'card' };
export const block = { slot: 'block' };
export const white = '#ffffff';
export const transparent = '#00000000';

const surfaceName = (surface) => surface.slot ?? surface;

/** Una figura que debe distinguirse del fondo donde va, sea cual sea la paleta de la marca. */
export const figure = (color, surface) => ({ ...color, on: surfaceName(surface), min: visible });
export const translucent = (color, alpha) => ({ ...color, alpha });

export const linear = (from, to, angle) => ({
    type: 'linear',
    angle,
    stops: [
        { offset: 0, color: from },
        { offset: 1, color: to },
    ],
});

export const shadow = (color, blur, offsetY = 0, offsetX = 0) => ({ color, blur, offsetX, offsetY });
export const lift = [shadow('#18132126', 36, 18), shadow('#18132116', 10, 4)];

const isRole = (value) => typeof value === 'object' && ('slot' in value || 'on' in value);

/** Cambia cada color de tema por un valor provisional y anota su papel en la capa. applyTheme pone el color definitivo. */
function anchorColors(node, properties) {
    const theme = {};
    const visit = (value, path) => {
        if (value === null || typeof value !== 'object') return value;
        if (isRole(value)) {
            theme[path.join('.')] = { ...value, value: placeholder };
            return placeholder;
        }
        if (Array.isArray(value)) return value.map((item, index) => visit(item, [...path, index]));
        return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, visit(item, [...path, key])]));
    };
    for (const property of properties) if (property in node) node[property] = visit(node[property], [property]);
    return Object.keys(theme).length ? { ...node, theme: { ...node.theme, ...theme } } : node;
}

const entrances = {
    Titular: ['slide_up', 0],
    Apoyo: ['fade', 0.15],
    'Llamada a la acción': ['fade', 0.3],
};

// Fabric coloca la línea base a 0,88 em del borde superior; las mayúsculas y cifras quedan centradas a 0,52 em.
export const centeredTop = (center, fontSize) => Math.round(center - fontSize * 0.52);

export function composition(document, family, motion, nextId) {
    return (name, background = paper) => {
        const page = {
            ...anchorColors({ id: nextId('page'), name, background }, ['background']),
            duration: 5,
            elements: [],
        };
        document.pages.push(page);
        const add = (type, name, [x, y, width, height], fill, props) =>
            page.elements.push(
                anchorColors(newElement(type, { id: nextId(type), name, x, y, width, height, fill, ...props }), [
                    'fill',
                    'stroke',
                    'shadow',
                ]),
            );

        return {
            rect: (name, box, fill, props) => add('rect', name, box, fill, props),
            ellipse: (name, box, fill, props) => add('ellipse', name, box, fill, props),
            path: (name, box, path, fill, props = {}) =>
                add('path', name, box, fill, { path, stroke: '', strokeWidth: 0, ...props }),
            /** `crop` es [x, y, ancho] en píxeles de la foto; el alto sale de la proporción del marco. */
            photo(name, source, [x, y, width, height], [cropX, cropY, cropWidth], props) {
                const scale = width / cropWidth;
                add('image', name, [x, y, cropWidth, height / scale], white, {
                    template_photo: source,
                    cropX,
                    cropY,
                    scaleX: scale,
                    scaleY: scale,
                    ...props,
                });
            },
            text(name, value, [x, y, width, fontSize], options = {}) {
                const {
                    role = 'text',
                    surface = background,
                    color = ink,
                    lineHeight = 1.1,
                    fontWeight = role === 'display' ? family.weight : 400,
                    ...props
                } = options;
                const lines = value.split('\n').length;
                // Fabric aplica un multiplicador de fuente al interlineado y a la primera línea.
                const height = Math.ceil(fontSize * 1.13 * (1 + (lines - 1) * lineHeight)) + 4;
                const animation = motion && entrances[name];
                const font = { family: family.fonts[role], weight: fontWeight, size: fontSize };
                // Los titulares de un solo grosor ya pesan mucho: su equivalente en la fuente de la marca es una negrita.
                const single = role === 'display' && studioFontLibraryFamily(font.family).weights.length === 1;
                const wanted = single ? bold : fontWeight;
                const base = typeof color === 'string' ? { color } : color;
                add(
                    'text',
                    name,
                    [x, y, width, height],
                    { ...base, on: surfaceName(surface), min: readable },
                    {
                        text: value,
                        fontSize,
                        fontFamily: font.family,
                        fontWeight,
                        lineHeight,
                        ...props,
                        theme: { font: { role, ...font, weight: wanted, value: font } },
                        ...(animation && {
                            animation: {
                                in: { type: animation[0], delay: animation[1], duration: 0.55, easing: 'ease_out' },
                            },
                        }),
                    },
                );
            },
        };
    };
}

/** Llamada a la acción con forma de botón y el texto centrado dentro. */
export function button(draw, [x, y, width, height], value, fontSize) {
    draw.rect('Botón', [x, y, width, height], accent, { radius: height / 2 });
    draw.text('Llamada a la acción', value, [x + 24, centeredTop(y + height / 2, fontSize), width - 48, fontSize], {
        ...caps,
        ...centered,
        surface: accent,
    });
}

/**
 * Elementos gráficos reutilizables con coordenadas locales.
 * El texto y el encuadre de cada familia se deciden en su composición.
 */
export function arrow(draw, [x, y, width, height], color) {
    const path = [
        ['M', 0, height / 2],
        ['L', width, height / 2],
        ['M', width - height / 2, 0],
        ['L', width, height / 2],
        ['L', width - height / 2, height],
    ];
    draw.path('Flecha', [x, y, width, height], path, transparent, { stroke: color, strokeWidth: 6 });
}

export function starPath(points, inset, size) {
    const center = size / 2;
    return [
        ...Array.from({ length: points * 2 }, (_, index) => {
            const angle = (index * Math.PI) / points - Math.PI / 2;
            const radius = index % 2 === 0 ? center : center * inset;
            return [index === 0 ? 'M' : 'L', center + radius * Math.cos(angle), center + radius * Math.sin(angle)];
        }),
        ['Z'],
    ];
}

export const display = { role: 'display' };
export const caps = { fontWeight: 700, charSpacing: 110 };
export const centered = { textAlign: 'center' };
export const right = { textAlign: 'right' };
