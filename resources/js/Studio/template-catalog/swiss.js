import { accent, caps, display, figure, ink, paper, pop, right } from './composition.js';

// Twelve columns between the two outer margins, 76 px each at 1080.
const column = (index) => 84 + 76 * index;
const swissLayouts = {
    square: {
        label: [column(0), 90, 560, 32],
        title: [column(0) - 6, 150, 610, 196],
        support: [column(0), 700, 560, 54],
        action: [column(0), 946, 560, 32],
        rule: [column(0), 640, 560, 6],
        block: [700, 0, 380, 1080],
        number: [724, 710, 284, 255],
        onBlock: false,
    },
    feed: {
        label: [column(0), 96, 912, 33],
        title: [column(0) - 6, 158, 918, 268],
        block: [0, 760, 1080, 590],
        number: [column(6), 788, 456, 405],
        rule: [column(0), 860, 380, 6],
        support: [column(0), 900, 420, 58],
        action: [column(0), 1220, 912, 35],
        onBlock: true,
    },
    story: {
        label: [column(0) + 6, 254, 900, 40],
        title: [column(0), 304, 906, 270],
        block: [0, 900, 1080, 1020],
        number: [column(6), 928, 450, 400],
        rule: [column(0) + 6, 1010, 380, 6],
        support: [column(0) + 6, 1050, 420, 64],
        action: [column(0) + 6, 1500, 900, 40],
        onBlock: true,
    },
};

function swiss(page, format) {
    const layout = swissLayouts[format];
    const draw = page('Suizo');
    const surface = layout.onBlock ? accent : paper;
    draw.rect('Bloque de color', layout.block, accent);
    draw.rect('Filete de retícula', layout.rule, figure(pop, surface));
    draw.text('Antetítulo', 'NOTAS DE TRABAJO', layout.label, caps);
    draw.text('Titular', 'Ideas\nclaras', layout.title, { ...display, charSpacing: -55, lineHeight: 0.84 });
    draw.text('Número', '01', layout.number, {
        ...display,
        textAlign: layout.onBlock ? 'right' : 'center',
        surface: accent,
        charSpacing: -55,
    });
    draw.text('Apoyo', 'Una idea\npor página.', layout.support, { surface, lineHeight: 1.12 });
    draw.text('Llamada a la acción', 'PASA A LA ACCIÓN', layout.action, { ...caps, surface });
}

const deckColumn = (index) => 108 + 142 * index;

function deckCover(page, agenda = false) {
    const draw = page('Portada');
    draw.rect('Bloque de color', [deckColumn(9), 0, 534, 1080], accent);
    draw.rect('Filete de cabecera', [deckColumn(0), 187, 1136, 6], ink);
    draw.rect('Filete de pie', [deckColumn(0), 832, 1136, 6], ink);
    draw.text('Antetítulo', agenda ? 'SESIÓN DE EQUIPO' : 'PRESENTACIÓN', [deckColumn(0), 104, 1000, 37], caps);
    draw.text('Titular', agenda ? 'Lo que\nsigue' : 'Ideas\nclaras', [deckColumn(0) - 8, 226, 1140, 288], {
        ...display,
        lineHeight: 0.84,
        charSpacing: -55,
    });
    draw.text('Apoyo', agenda ? 'Una hora para decidir.' : 'Un punto de partida común.', [
        deckColumn(0),
        880,
        1136,
        58,
    ]);
    draw.text('Número de sesión', '01', [deckColumn(9) + 24, 628, 402, 330], {
        ...display,
        ...right,
        surface: accent,
        charSpacing: -55,
    });
}

function deckAgenda(page) {
    deckCover(page, true);
    const draw = page('Agenda');
    draw.rect('Bloque de agenda', [deckColumn(6), 0, 960, 1080], accent);
    draw.rect('Filete de cabecera', [deckColumn(0), 187, 710, 6], ink);
    draw.text('Progreso', '02 / 03', [deckColumn(0), 104, 700, 40], caps);
    draw.text('Titular', 'La\nagenda', [deckColumn(0) - 8, 226, 800, 210], {
        ...display,
        lineHeight: 0.84,
        charSpacing: -55,
    });
    draw.text('Apoyo', '60 minutos, tres bloques.', [deckColumn(0), 880, 760, 52]);
    const rows = [
        ['10′', 'Contexto'],
        ['35′', 'Propuestas'],
        ['15′', 'Decisión'],
    ];
    for (const [index, [time, topic]] of rows.entries()) {
        const row = 187 + index * 250;
        draw.rect('Filete de agenda', [deckColumn(7), row, 710, 6], figure(ink, accent));
        draw.text('Tema ' + (index + 1), topic, [deckColumn(7), row + 34, 530, 80], {
            ...display,
            surface: accent,
            charSpacing: -40,
        });
        draw.text('Tiempo ' + (index + 1), time, [deckColumn(7) + 540, row + 34, 170, 80], {
            ...right,
            surface: accent,
        });
    }

    const close = page('Cierre', ink);
    const onDark = { surface: ink, color: paper };
    close.rect('Bloque de color', [0, 800, 1920, 280], paper);
    close.rect('Filete de cierre', [deckColumn(0), 187, 1704, 6], figure(accent, ink));
    close.text('Progreso', '03 / 03', [deckColumn(0), 104, 800, 40], { ...caps, ...onDark });
    close.text('Titular', 'En\nmarcha', [deckColumn(0) - 8, 226, 1712, 270], {
        ...display,
        ...onDark,
        lineHeight: 0.84,
        charSpacing: -55,
    });
    close.text('Apoyo', 'Acordemos el primer paso.', [deckColumn(0), 900, 1430, 64], { surface: paper });
}

export const swissFamily = {
    key: 'suizo',
    family: 'Suizo',
    category: 'Portadas y presentaciones',
    description: 'Tipografía pesada y un número gigante sobre un bloque de color.',
    palette: ['#171717', '#ff533f', '#fffdf5', '#171717'],
    fonts: { display: 'Inter', text: 'Inter' },
    weight: 900,
    compose: swiss,
};

export const deckVariants = [
    { key: 'suizo-portada', name: 'Portada suiza', label: 'Portada', pages: 1, compose: (page) => deckCover(page) },
    { key: 'suizo-agenda', name: 'Agenda suiza', label: 'Agenda', pages: 3, compose: deckAgenda },
];
