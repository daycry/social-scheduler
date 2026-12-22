import {
    accent,
    block,
    button,
    caps,
    card,
    centered,
    centeredTop,
    display,
    figure,
    ink,
    lift,
    paper,
    pop,
    transparent,
} from './composition.js';

const listLayouts = {
    square: {
        title: [80, 74, 590, 146],
        photo: [688, 84, 308, 308],
        support: [84, 412, 912, 44],
        cards: [84, 396, 708].map((x) => [x, 500, 288, 330]),
        action: [84, 912, 912, 33],
    },
    feed: {
        title: [80, 80, 570, 160],
        photo: [668, 92, 328, 328],
        support: [84, 462, 912, 48],
        cards: [566, 768, 970].map((y) => [84, y, 912, 178]),
        action: [84, 1212, 912, 35],
    },
    story: {
        title: [86, 312, 592, 190],
        photo: [700, 340, 290, 290],
        support: [90, 742, 900, 58],
        cards: [850, 1058, 1266].map((y) => [90, y, 900, 184]),
        action: [90, 1518, 900, 40],
    },
};

function list(page, format) {
    const layout = listLayouts[format];
    const draw = page('Lista con ritmo');
    const columns = format === 'square';
    draw.photo('Foto de la guía', 'desk-after', layout.photo, [0, 0, 768], {
        mask: { type: 'rounded_rect', radius: 74 },
    });
    for (const [index, box] of layout.cards.entries()) {
        const [x, y, width, height] = box;
        const middle = y + height / 2;
        draw.rect('Tarjeta de paso', box, card, { radius: 28, shadow: lift });
        draw.text(
            'Número de paso',
            `0${index + 1}`,
            columns ? [x + 32, y + 38, 224, 116] : [x + 40, centeredTop(middle, 120), 220, 120],
            { ...display, surface: card, color: accent, charSpacing: -40 },
        );
        draw.text(
            'Paso ' + (index + 1),
            ['Prioriza', 'Agrupa', 'Revisa'][index],
            columns ? [x + 34, y + 226, 224, 44] : [x + 290, centeredTop(middle, 62), width - 330, 62],
            { surface: card, fontWeight: 700 },
        );
    }
    if (format === 'story') draw.text('Antetítulo', 'GUÍA PRÁCTICA', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Tres\npasos', layout.title, { ...display, lineHeight: 0.86, charSpacing: -50 });
    draw.text('Apoyo', 'Para ordenar tu semana.', layout.support);
    draw.text('Llamada a la acción', 'PRUÉBALO EL LUNES', layout.action, { ...caps, color: accent });
}

const pollLayouts = {
    square: {
        title: [82, 72, 914, 156],
        panels: [404, 850],
        names: 120,
        support: [84, 884, 912, 44],
        action: [84, 966, 912, 32],
    },
    feed: {
        title: [82, 78, 914, 200],
        panels: [510, 1090],
        names: 150,
        support: [84, 1132, 912, 48],
        action: [84, 1222, 912, 35],
    },
    story: {
        title: [86, 312, 904, 222],
        panels: [780, 1350],
        names: 160,
        support: [90, 1396, 900, 58],
        action: [90, 1514, 900, 40],
    },
};

/** Olas en tres trazos para la primera opción. */
function waves(draw, [x, y, width], color) {
    const crest = width / 6;
    for (const row of [0, 1, 2]) {
        const path = [['M', 0, crest]];
        for (let step = 0; step < 3; step++) {
            const start = step * crest * 2;
            path.push(
                ['Q', start + crest / 2, 0, start + crest, crest],
                ['Q', start + crest * 1.5, crest * 2, start + crest * 2, crest],
            );
        }
        draw.path('Ola', [x, y + row * crest * 1.3, width, crest * 2], path, transparent, {
            stroke: color,
            strokeWidth: 12,
        });
    }
}

/** Dos cumbres con nieve para la segunda opción. */
function mountains(draw, [x, y, width], color, snow) {
    const height = width * 0.72;
    draw.path(
        'Montañas',
        [x, y, width, height],
        [
            ['M', 0, height],
            ['L', width * 0.38, 0],
            ['L', width * 0.6, height * 0.42],
            ['L', width * 0.72, height * 0.2],
            ['L', width, height],
            ['Z'],
        ],
        color,
    );
    draw.path(
        'Nieve',
        [x + width * 0.27, y, width * 0.22, height * 0.29],
        [
            ['M', 0, height * 0.29],
            ['L', width * 0.11, 0],
            ['L', width * 0.22, height * 0.21],
            ['L', width * 0.13, height * 0.17],
            ['Z'],
        ],
        snow,
    );
}

function poll(page, format) {
    const layout = pollLayouts[format];
    const draw = page('¿Cuál gana?');
    const [top, bottom] = layout.panels;
    const height = bottom - top;
    const slant = 70;
    const badge = format === 'square' ? 168 : 196;
    const middle = top + height * 0.44;
    const nameTop = bottom - layout.names * 1.13 - 14;
    draw.path(
        'Fondo de la opción A',
        [0, top, 540 + slant, height],
        [['M', 0, 0], ['L', 540 + slant, 0], ['L', 540 - slant, height], ['L', 0, height], ['Z']],
        accent,
    );
    draw.path(
        'Fondo de la opción B',
        [540 - slant, top, 540 + slant, height],
        [['M', slant * 2, 0], ['L', 540 + slant, 0], ['L', 540 + slant, height], ['L', 0, height], ['Z']],
        block,
    );
    const art = Math.min(300, height * 0.6);
    waves(draw, [84, top + 58, art], figure(ink, accent));
    mountains(draw, [996 - art, top + 58, art], figure(pop, block), figure(paper, block));
    draw.ellipse('Insignia del duelo', [540 - badge / 2, middle - badge / 2, badge, badge], paper, { shadow: lift });
    draw.text(
        'Insignia VS',
        'VS',
        [540 - badge / 2 + 10, centeredTop(middle, badge * 0.56), badge - 20, Math.round(badge * 0.56)],
        { ...display, ...centered },
    );
    if (format === 'story') draw.text('Antetítulo', 'MAR O MONTAÑA', [90, 254, 900, 40], caps);
    draw.text('Titular', '¿Cuál\ngana?', layout.title, { ...display, lineHeight: 0.84, charSpacing: -10 });
    draw.text('Opción A', 'MAR', [84, nameTop, 350, layout.names], { ...display, surface: accent });
    draw.text('Opción B', 'MONTE', [596, nameTop, 400, layout.names], {
        ...display,
        surface: block,
        color: pop,
        textAlign: 'right',
    });
    draw.text('Apoyo', 'Elige tu pausa ideal.', layout.support);
    draw.text('Llamada a la acción', 'VOTA TU FAVORITA', layout.action, { ...caps, color: accent });
}

const comparisonLayouts = {
    square: { title: [80, 72, 916, 142], photos: [388, 440], support: [84, 866, 912, 44], action: [84, 954, 912, 34] },
    feed: { title: [80, 78, 916, 190], photos: [502, 560], support: [84, 1106, 912, 50], action: [84, 1212, 912, 35] },
    story: {
        title: [86, 312, 904, 214],
        photos: [776, 560],
        support: [90, 1384, 900, 58],
        action: [90, 1512, 900, 40],
    },
};

function comparison(page, format) {
    const { title, photos, support, action } = comparisonLayouts[format];
    const draw = page('Antes y después');
    const story = format === 'story';
    const [top, height] = photos;
    const [margin, , total] = support;
    const gap = 24;
    const width = (total - gap) / 2;
    const cropWidth = Math.min(768, (768 * width) / height);
    const labelSize = story ? 38 : 32;
    if (story) draw.text('Antetítulo', 'ORDEN EN CASA', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Mesa\nlista', title, { ...display, lineHeight: 0.88, charSpacing: -40 });
    for (const [name, source, x, surface, color] of [
        ['Antes', 'desk-before', margin, paper, ink],
        ['Después', 'desk-after', margin + width + gap, accent, ink],
    ]) {
        const labelTop = top + height - 92;
        draw.photo('Foto · ' + name, source, [x, top, width, height], [(768 - cropWidth) / 2, 0, cropWidth], {
            mask: { type: 'rounded_rect', radius: (28 * cropWidth) / width },
        });
        draw.rect('Fondo de etiqueta · ' + name, [x + 24, labelTop, width - 48, 68], surface, { radius: 34 });
        draw.text(name, name.toUpperCase(), [x + 40, centeredTop(labelTop + 34, labelSize), width - 80, labelSize], {
            ...caps,
            ...centered,
            surface,
            color,
        });
    }
    draw.text('Apoyo', 'Un cambio en tres gestos.', support);
    draw.text('Llamada a la acción', 'GUARDA LA IDEA', action, { ...caps, color: accent });
}

const eventLayouts = {
    square: {
        bunting: 96,
        title: [80, 118, 916, 156],
        support: [84, 452, 912, 44],
        ticket: [84, 538, 912, 320],
        action: [84, 902, 912, 92],
    },
    feed: {
        bunting: 120,
        title: [80, 158, 916, 206],
        support: [84, 598, 912, 48],
        ticket: [84, 700, 912, 400],
        action: [84, 1158, 912, 100],
    },
    story: {
        bunting: 170,
        title: [86, 312, 904, 232],
        support: [90, 808, 900, 56],
        ticket: [90, 916, 900, 472],
        action: [90, 1460, 900, 116],
    },
};

function event(page, format) {
    const layout = eventLayouts[format];
    const draw = page('Cartel de evento');
    const story = format === 'story';
    const [x, y, w, h] = layout.ticket;
    const middle = h / 2;
    const divider = 372;
    const detailsX = x + divider + 52;
    const detailsWidth = w - divider - 116;
    for (let index = 0; index < 8; index++) {
        const [width, height] = [135, layout.bunting];
        draw.path(
            'Banderín',
            [index * width, 0, width, height],
            [['M', 0, 0], ['L', width, 0], ['L', width / 2, height], ['Z']],
            figure(index % 2 ? pop : accent, paper),
        );
    }
    draw.path(
        'Entrada con muescas',
        layout.ticket,
        [
            ['M', 0, 0],
            ['L', w, 0],
            ['L', w, middle - 38],
            ['Q', w - 60, middle, w, middle + 38],
            ['L', w, h],
            ['L', 0, h],
            ['L', 0, middle + 38],
            ['Q', 60, middle, 0, middle - 38],
            ['Z'],
        ],
        accent,
        { shadow: lift },
    );
    for (let offset = 28; offset < h - 26; offset += 26) {
        draw.rect('Perforación', [x + divider, y + offset, 3, 12], figure(paper, accent), { opacity: 0.6 });
    }
    const onTicket = { surface: accent, color: paper };
    const daySize = Math.min(224, Math.round(h * 0.52));
    const small = story ? 44 : 38;
    draw.text('Día', '24', [x + 60, centeredTop(y + h * 0.37, daySize), 290, daySize], { ...display, ...onTicket });
    draw.text('Fecha', 'OCTUBRE', [x + 62, centeredTop(y + h * 0.8, small), 296, small], {
        ...caps,
        ...onTicket,
        charSpacing: 60,
    });
    draw.text('Hora', '18:30', [detailsX, centeredTop(y + h * 0.27, h * 0.2), detailsWidth, Math.round(h * 0.2)], {
        ...onTicket,
        fontWeight: 700,
    });
    draw.text('Lugar', 'SALA NORTE', [detailsX, centeredTop(y + h * 0.55, small), detailsWidth, small], {
        ...caps,
        ...onTicket,
        charSpacing: 60,
    });
    draw.text('Acceso', 'Entrada libre', [detailsX, centeredTop(y + h * 0.75, small), detailsWidth, small], onTicket);
    if (story) draw.text('Antetítulo', 'ENCUENTRO DE OCTUBRE', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Patio\nvivo', layout.title, { ...display, lineHeight: 0.86, charSpacing: -20 });
    draw.text('Apoyo', 'Una tarde de ideas.', layout.support);
    button(draw, layout.action, 'RESERVA TU PLAZA', story ? 40 : 34);
}

export const socialFamilies = [
    {
        key: 'lista',
        family: 'Lista con ritmo',
        category: 'Consejos y guías',
        description: 'Tres pasos breves en tarjetas numeradas, con foto reemplazable.',
        palette: ['#28233b', '#553497', '#eee8fa', '#8054c4'],
        fonts: { display: 'Montserrat', text: 'Inter' },
        weight: 800,
        compose: list,
    },
    {
        key: 'versus',
        family: '¿Cuál gana?',
        category: 'Comunidad',
        description: 'Encuesta con dos opciones ilustradas que se enfrentan en diagonal.',
        palette: ['#1b243e', '#e69d4c', '#f4eddf', '#f5bc68'],
        fonts: { display: 'Bebas Neue', text: 'Inter' },
        weight: 400,
        compose: poll,
    },
    {
        key: 'antes-despues',
        family: 'Antes y después',
        category: 'Consejos y guías',
        description: 'Dos fotos reemplazables con el mismo encuadre y etiquetas editables.',
        palette: ['#173047', '#2f7d8c', '#e8f3f5', '#a8dadd'],
        fonts: { display: 'Space Grotesk', text: 'Inter' },
        weight: 700,
        compose: comparison,
    },
    {
        key: 'evento',
        family: 'Cartel de evento',
        category: 'Promociones',
        description: 'Un cartel con banderines, fecha y una entrada troquelada.',
        palette: ['#273026', '#284e3e', '#f5ebd2', '#c8643c'],
        fonts: { display: 'DM Serif Display', text: 'JetBrains Mono' },
        weight: 400,
        compose: event,
    },
];
