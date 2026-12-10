import { newElement } from '../document.js';

export const ink = { slot: 'ink' };
export const accent = { slot: 'accent' };
export const paper = { slot: 'paper' };
export const pop = { slot: 'pop' };
export const white = '#ffffff';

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

const entrances = {
    Titular: ['slide_up', 0],
    Apoyo: ['fade', 0.15],
    'Llamada a la acción': ['fade', 0.3],
};

export function fontRoom(value, width, fontSize, charSpacing = 0) {
    const lines = value.split('\n').map((line) => [...line.normalize('NFD').replace(/\p{Mark}/gu, '')]);
    const room = (advance) =>
        lines.every(
            (chars) =>
                (chars.reduce((sum, char) => sum + advance(char), 0) + ((chars.length - 1) * charSpacing) / 1000) *
                    fontSize <=
                width * 0.9,
        );
    // Conservative advances reserve the authored line breaks when a kit replaces a face.
    const regular = (char) => {
        if (/[MWm@%]/.test(char)) return 1.1;
        if (/[ilIjtf.,:! '′]/.test(char)) return 0.46;
        if (/[abdeghknopquvxyz]/.test(char)) return 0.73;
        if (char === 'r') return 0.57;
        return 0.81;
    };
    return {
        regular: room(regular),
        wide: room((char) => regular(char) * 1.18),
        mono: room(() => 0.63),
        condensed: room((char) => regular(char) * 0.72),
        private: room((char) => regular(char) * 1.25),
    };
}

export function composition(document, family, motion, nextId) {
    return (name, background = paper) => {
        const page = { id: nextId('page'), name, background, duration: 5, elements: [] };
        document.pages.push(page);
        const add = (type, name, [x, y, width, height], fill, props) =>
            page.elements.push(newElement(type, { id: nextId(type), name, x, y, width, height, fill, ...props }));

        return {
            rect: (name, box, fill, props) => add('rect', name, box, fill, props),
            photo: (name, source, x, y, size, [cropX, cropY, side] = [0, 0, 768]) => add('image', name, [x, y, side, side], '#ffffff', {
                template_photo: source, cropX, cropY, scaleX: size / side, scaleY: size / side,
            }),
            ellipse: (name, box, fill, props) => add('ellipse', name, box, fill, props),
            path: (name, box, path, fill, props = {}) =>
                add('path', name, box, fill, { path, stroke: '', strokeWidth: 0, ...props }),
            text(name, value, [x, y, width, fontSize], options = {}) {
                const {
                    role = 'text',
                    surface = background,
                    color = ink,
                    lineHeight = 1.02,
                    fallbackRole = role,
                    requireDisplay = false,
                    room = fontRoom(value, width, fontSize, options.charSpacing),
                    fontWeight = role === 'display' ? family.weight : 400,
                    ...props
                } = options;
                // Fabric aplica un multiplicador de fuente al interlineado y a la primera línea.
                const lines = Math.max(name === 'Titular' ? 2 : 1, value.split('\n').length);
                const height = Math.ceil(fontSize * 1.18 * (1 + (lines - 1) * lineHeight)) + 4;
                const animation = motion && entrances[name];
                add(
                    'text',
                    name,
                    [x, y, width, height],
                    { readable: { surface, color } },
                    {
                        text: value,
                        fontSize,
                        fontFamily: {
                            font: role,
                            style: props.fontStyle ?? 'normal',
                            room,
                            ...(fallbackRole !== role && { fallbackRole }),
                            ...(requireDisplay && { requireDisplay }),
                        },
                        fontWeight,
                        lineHeight,
                        ...props,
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

/**
 * Elementos gráficos reutilizables con coordenadas locales.
 * El texto y el encuadre de cada familia se deciden en su composición.
 */
export function arrow(draw, [x, y, width, height], color, vertical = false) {
    const path = vertical
        ? [
              ['M', width / 2, 0],
              ['L', width / 2, height],
              ['M', 0, height - width / 2],
              ['L', width / 2, height],
              ['L', width, height - width / 2],
          ]
        : [
              ['M', 0, height / 2],
              ['L', width, height / 2],
              ['M', width - height / 2, 0],
              ['L', width, height / 2],
              ['L', width - height / 2, height],
          ];
    draw.path('Flecha', [x, y, width, height], path, '#00000000', { stroke: color, strokeWidth: 6 });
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
