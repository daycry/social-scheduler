import { accent, arrow, caps, centered, display, ink, lift, linear, paper, pop, white } from './composition.js';

const listLayouts = {
    square: {
        title: [84, 130, 908, 151],
        support: [90, 484, 900, 45],
        action: [90, 934, 900, 33],
        cards: [
            [84, 560],
            [398, 560],
            [712, 560],
        ],
        size: [284, 312],
    },
    feed: {
        title: [84, 140, 910, 161],
        support: [90, 516, 900, 45],
        action: [90, 1214, 880, 33],
        cards: [
            [84, 594],
            [132, 805],
            [180, 1016],
        ],
        size: [816, 174],
    },
    story: {
        title: [90, 319, 900, 190],
        support: [90, 1400, 900, 58],
        action: [90, 1522, 900, 40],
        cards: [
            [90, 754],
            [90, 952],
            [90, 1150],
        ],
        size: [900, 186],
    },
};

function list(page, format) {
    const layout = listLayouts[format];
    const draw = page('Lista con ritmo');
    const columns = format === 'square';
    const story = format === 'story';
    const [width, height] = layout.size;
    for (const [index, [x, y]] of layout.cards.entries()) {
        draw.rect('Tarjeta de paso', [x, y, width, height], white, { radius: 18, shadow: lift });
        draw.rect('Marca de paso', [x + 24, y + 23, columns ? 236 : 8, columns ? 4 : height - 46], pop);
        draw.text(
            'Número de paso',
            `0${index + 1}`,
            [x + 36, y + (story ? 18 : columns ? 54 : 26), columns ? 218 : 208, story ? 132 : columns ? 104 : 97],
            {
                ...display,
                surface: white,
                color: accent,
                requireDisplay: true,
                charSpacing: -42,
            },
        );
        draw.text(
            'Paso ' + (index + 1),
            ['Prioriza', 'Agrupa', 'Revisa'][index],
            columns ? [x + 34, y + 230, 216, 40] : [x + 284, y + 53, width - 318, story ? 64 : 51],
            { surface: white, fontWeight: 700 },
        );
    }
    if (story) draw.text('Antetítulo', 'GUÍA PRÁCTICA', [90, 254, 900, 40], caps);
    draw.text('Titular', story ? 'Tres\npasos' : 'Tres pasos', layout.title, {
        ...display,
        lineHeight: 0.87,
        charSpacing: -76,
    });
    draw.text('Apoyo', story ? 'Ordena tu semana.' : 'Para ordenar tu semana.', layout.support);
    draw.text('Llamada a la acción', 'PRUÉBALO EL LUNES', layout.action, { ...caps, color: accent });
}

const pollLayouts = {
    square: {
        title: [82, 96, 912, 154],
        support: [88, 484, 904, 42],
        edge: [790, 499],
        bottom: 1080,
        first: [88, 552, 420, 116],
        second: [550, 783, 446, 122],
        badge: [453, 559, 174, 174],
        action: [89, 936, 820, 32],
    },
    feed: {
        title: [82, 143, 914, 171],
        support: [88, 573, 900, 46],
        edge: [982, 629],
        bottom: 1350,
        first: [87, 665, 420, 128],
        second: [556, 971, 440, 130],
        badge: [464, 703, 184, 184],
        action: [88, 1195, 800, 35],
    },
    story: {
        title: [90, 330, 900, 192],
        support: [90, 1400, 900, 58],
        edge: [1120, 802],
        bottom: 1920,
        first: [90, 805, 426, 180],
        second: [464, 1050, 526, 180],
        badge: [462, 809, 236, 236],
        action: [90, 1522, 900, 40],
    },
};

function poll(page, format) {
    const layout = pollLayouts[format];
    const draw = page('¿Cuál gana?');
    const story = format === 'story';
    const [left, right] = layout.edge;
    draw.path(
        'Diagonal',
        [0, right, 1080, layout.bottom - right],
        [
            ['M', 0, left - right],
            ['L', 1080, 0],
            ['L', 1080, layout.bottom - right],
            ['L', 0, layout.bottom - right],
            ['Z'],
        ],
        ink,
    );
    const [x, y, size] = layout.badge;
    draw.ellipse('Insignia del duelo', layout.badge, accent, { shadow: lift });
    draw.text('Insignia VS', 'VS', [x + 15, y + (story ? 58 : 38), size - 30, story ? 116 : 82], {
        ...display,
        ...centered,
        surface: accent,
        requireDisplay: true,
    });
    if (story) draw.text('Antetítulo', 'MAR O MONTAÑA', [90, 254, 900, 40], caps);
    draw.text('Titular', '¿Cuál gana?', layout.title, { ...display, charSpacing: -35 });
    draw.text('Apoyo', 'Elige tu pausa ideal.', layout.support, story ? { surface: ink, color: white } : {});
    draw.text('Opción A', 'MAR', layout.first, { ...display, requireDisplay: true, color: accent });
    draw.text('Opción B', 'MONTE', layout.second, {
        ...display,
        requireDisplay: true,
        surface: ink,
        color: pop,
        textAlign: 'right',
    });
    draw.text('Llamada a la acción', 'VOTA TU FAVORITA', layout.action, { ...caps, surface: ink, color: white });
}

const comparisonLayouts = {
    square: {
        title: [84, 90, 912, 140],
        support: [88, 444, 904, 42],
        panels: [
            [86, 530, 390, 370],
            [604, 530, 390, 370],
        ],
        arrow: [495, 692, 90, 46],
        action: [86, 943, 860, 32],
    },
    feed: {
        title: [84, 118, 912, 145],
        support: [88, 487, 904, 45],
        panels: [
            [86, 565, 405, 420],
            [602, 635, 392, 490],
        ],
        arrow: [492, 724, 106, 52],
        action: [89, 1215, 890, 34],
    },
    story: {
        title: [90, 330, 900, 180],
        support: [90, 1400, 900, 58],
        panels: [
            [90, 790, 392, 532],
            [598, 850, 392, 532],
        ],
        arrow: [501, 990, 78, 42],
        action: [90, 1522, 900, 40],
    },
};

function comparison(page, format) {
    const layout = comparisonLayouts[format];
    const draw = page('Antes y después');
    const story = format === 'story';
    for (const [index, [x, y, w, h]] of layout.panels.entries()) {
        const after = index === 1;
        const name = after ? 'Después' : 'Antes';
        draw.rect(
            `Panel ${name.toLowerCase()}`,
            [x, y, w, h],
            after ? linear(pop, accent, 35) : linear(paper, accent, 140),
            { shadow: lift },
        );
        // El gesto representa los mismos tres objetos en desorden y luego ordenados.
        const objects = after
            ? [
                  [0.56, 0.45, 0],
                  [0.56, 0.61, 0],
                  [0.56, 0.77, 0],
              ]
            : [
                  [0.44, 0.44, -15],
                  [0.56, 0.61, 12],
                  [0.29, 0.76, -8],
              ];
        for (const [left, top, rotation] of objects) {
            draw.rect('Objeto de la mesa', [x + w * left - 60, y + h * top - 15, 120, 32], after ? white : ink, {
                rotation,
                radius: 4,
                opacity: 0.8,
            });
        }
        draw.rect('Etiqueta girada', [x + 23, y + 31, story ? 254 : 220, story ? 76 : 65], white, {
            rotation: after ? 4 : -5,
        });
        draw.text(name, name.toUpperCase(), [x + 43, y + 42, story ? 232 : 188, story ? 38 : 32], {
            ...caps,
            surface: white,
            rotation: after ? 4 : -5,
        });
    }
    arrow(draw, layout.arrow, ink);
    if (story) draw.text('Antetítulo', 'ORDEN EN CASA', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Mesa lista', layout.title, { ...display, charSpacing: -45 });
    draw.text('Apoyo', 'Un cambio en tres gestos.', layout.support);
    draw.text('Llamada a la acción', 'DESLIZA PARA VER EL CAMBIO', layout.action, { ...caps, color: accent });
}

const eventLayouts = {
    square: {
        title: [82, 95, 916, 159],
        support: [86, 489, 896, 43],
        ticket: [86, 550, 908, 380],
        action: [86, 949, 850, 32],
    },
    feed: {
        title: [82, 155, 916, 181],
        support: [86, 607, 896, 45],
        ticket: [86, 689, 908, 478],
        action: [86, 1202, 850, 35],
    },
    story: {
        title: [90, 330, 900, 190],
        support: [90, 1400, 900, 58],
        ticket: [90, 817, 900, 520],
        action: [90, 1522, 900, 40],
    },
};

function event(page, format) {
    const layout = eventLayouts[format];
    const draw = page('Cartel de evento');
    const story = format === 'story';
    const [x, y, w, h] = layout.ticket;
    const middle = h / 2;
    const divider = story ? 422 : 360;
    const detailsX = x + divider + 50;
    draw.path(
        'Entrada con muescas',
        layout.ticket,
        [
            ['M', 0, 0],
            ['L', w, 0],
            ['L', w, middle - 42],
            ['Q', w - 84, middle, w, middle + 42],
            ['L', w, h],
            ['L', 0, h],
            ['L', 0, middle + 42],
            ['Q', 84, middle, 0, middle - 42],
            ['Z'],
        ],
        accent,
        { shadow: lift },
    );
    for (let offset = 32; offset < h - 26; offset += 26) {
        draw.rect('Perforación', [x + divider, y + offset, 3, 10], white, { opacity: 0.6 });
    }
    const onTicket = { surface: accent };
    draw.text('Día', '24', [x + 55, y + 31, story ? 345 : 280, story ? 290 : 206], {
        ...display,
        ...onTicket,
        requireDisplay: true,
    });
    draw.text('Fecha', 'OCTUBRE', [x + 63, y + h - 97, 260, 39], { ...caps, ...onTicket });
    draw.text('Hora', '18:30 H', [detailsX, y + 70, story ? 378 : 418, 42], { ...caps, ...onTicket });
    draw.text('Lugar', 'SALA NORTE', [detailsX, y + middle - 22, story ? 358 : 428, 43], { ...caps, ...onTicket });
    draw.text('Acceso', 'ENTRADA LIBRE', [detailsX, y + h - 93, story ? 378 : 428, story ? 38 : 32], onTicket);
    if (story) draw.text('Antetítulo', 'ENCUENTRO DE OCTUBRE', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Patio vivo', layout.title, { ...display, charSpacing: -43 });
    draw.text('Apoyo', 'Una tarde de ideas.', layout.support);
    draw.text('Llamada a la acción', 'RESERVA TU PLAZA', layout.action, { ...caps, color: accent });
}

export const socialFamilies = [
    {
        key: 'lista',
        family: 'Lista con ritmo',
        category: 'Consejos',
        description: 'Pasos breves en tarjetas con numeración de impacto.',
        palette: ['#28233b', '#553497', '#eee8fa', '#8054c4'],
        fonts: { display: 'Montserrat', text: 'Inter' },
        weight: 800,
        compose: list,
    },
    {
        key: 'versus',
        family: '¿Cuál gana?',
        category: 'Encuestas',
        description: 'Una diagonal enfrenta dos opciones alrededor de una insignia.',
        palette: ['#1b243e', '#e69d4c', '#f4eddf', '#f5bc68'],
        fonts: { display: 'Bebas Neue', text: 'Inter' },
        weight: 400,
        compose: poll,
    },
    {
        key: 'antes-despues',
        family: 'Antes y después',
        category: 'Transformaciones',
        description: 'Dos estados de una misma escena unidos por una flecha.',
        palette: ['#173047', '#698da7', '#e8f3f5', '#a8dadd'],
        fonts: { display: 'Space Grotesk', text: 'Inter' },
        weight: 700,
        compose: comparison,
    },
    {
        key: 'evento',
        family: 'Cartel de evento',
        category: 'Eventos',
        description: 'Un cartel tipográfico con fecha y una entrada troquelada.',
        palette: ['#273026', '#284e3e', '#f5ebd2', '#8d472e'],
        fonts: { display: 'DM Serif Display', text: 'JetBrains Mono' },
        weight: 400,
        compose: event,
    },
];
