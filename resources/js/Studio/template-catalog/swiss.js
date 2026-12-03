import { accent, caps, display, ink, paper, pop, white } from './composition.js';

// Twelve columns between the two outer margins, 76 px each at 1080.
const column = (index) => 84 + 76 * index;
const swissLayouts = {
    square: {
        title: [column(0), 255, 750, 170],
        label: [column(0), 92, 750, 32],
        support: [column(0), 750, 820, 44],
        action: [column(0), 936, 830, 32],
        block: [column(10), 0, 236, 653],
        rule: [column(0), 700, 912, 4],
        onBlock: false,
    },
    feed: {
        title: [column(0), 299, 910, 183],
        label: [column(0), 112, 750, 32],
        support: [column(3), 1010, 665, 46],
        action: [column(3), 1190, 667, 33],
        block: [0, 878, 1080, 472],
        rule: [column(3), 948, 684, 4],
        onBlock: true,
    },
    story: {
        title: [column(0), 330, 912, 220],
        label: [column(0), 254, 912, 40],
        support: [column(0), 1400, 912, 58],
        action: [column(0), 1522, 912, 40],
        block: [0, 850, 1080, 1070],
        rule: [column(0), 1274, 912, 4],
        onBlock: true,
    },
};

function swiss(page, format) {
    const layout = swissLayouts[format];
    const draw = page('Suizo');
    const footing = { surface: layout.onBlock ? accent : paper };
    draw.rect('Bloque de color', layout.block, accent);
    draw.rect('Filete de retícula', layout.rule, pop);
    draw.text('Antetítulo', 'NOTAS DE TRABAJO / 01', layout.label, caps);
    draw.text('Titular', 'Ideas\nclaras', layout.title, { ...display, charSpacing: -68, lineHeight: 0.88 });
    draw.text('Apoyo', 'Una idea por página.', layout.support, footing);
    draw.text('Llamada a la acción', 'PASA A LA ACCIÓN', layout.action, { ...caps, ...footing });
}

const deckColumn = (index) => 108 + 142 * index;

function deckCover(page, agenda = false) {
    const draw = page('Portada');
    draw.rect('Bloque de color', [deckColumn(9), 0, 534, 1080], accent);
    draw.rect('Filete de cabecera', [deckColumn(0), 187, 1136, 4], ink);
    draw.rect('Filete de pie', [deckColumn(0), 804, 1136, 4], ink);
    draw.text('Antetítulo', agenda ? 'SESIÓN DE EQUIPO' : 'PRESENTACIÓN / 01', [deckColumn(0), 104, 1000, 37], caps);
    draw.text('Titular', agenda ? 'Lo que\nsigue' : 'Ideas\nclaras', [deckColumn(0), 257, 1128, 226], {
        ...display,
        lineHeight: 0.87,
        charSpacing: -70,
    });
    draw.text('Apoyo', agenda ? 'Una hora para decidir.' : 'Un punto de partida común.', [
        deckColumn(0),
        864,
        1136,
        56,
    ]);
    draw.text('Número de sesión', agenda ? '01 / 03' : '01', [deckColumn(10), 875, 280, 42], {
        ...caps,
        surface: accent,
        textAlign: 'right',
    });
}

function deckAgenda(page) {
    deckCover(page, true);
    const draw = page('Agenda');
    draw.rect('Bloque de agenda', [deckColumn(6), 0, 960, 1080], accent);
    draw.rect('Filete de cabecera', [deckColumn(0), 211, 710, 4], ink);
    draw.text('Progreso', '02 / 03', [deckColumn(0), 108, 700, 40], caps);
    draw.text('Titular', 'La\nagenda', [deckColumn(0), 324, 784, 202], {
        ...display,
        lineHeight: 0.87,
        charSpacing: -65,
    });
    draw.text('Apoyo', '60 minutos, tres bloques.', [deckColumn(0), 895, 760, 48]);
    const rows = [
        ['10′', 'Contexto'],
        ['35′', 'Propuestas'],
        ['15′', 'Decisión'],
    ];
    for (const [index, [time, topic]] of rows.entries()) {
        const row = 211 + index * 257;
        draw.rect('Filete de agenda', [deckColumn(7), row, 710, 4], pop);
        draw.text('Tiempo ' + (index + 1), time, [deckColumn(7), row + 46, 145, 54], { ...display, surface: accent });
        draw.text('Tema ' + (index + 1), topic, [deckColumn(7) + 173, row + 36, 534, 68], {
            ...display,
            surface: accent,
            charSpacing: -40,
        });
    }

    const close = page('Cierre', ink);
    close.rect('Bloque de color', [0, 840, 1920, 240], accent);
    close.rect('Filete de cierre', [deckColumn(0), 209, 1704, 4], pop);
    close.text('Progreso', '03 / 03', [deckColumn(0), 111, 800, 40], { ...caps, color: white });
    close.text('Titular', 'En marcha', [deckColumn(0), 285, 1704, 221], { ...display, color: white, charSpacing: -69 });
    close.text('Apoyo', 'Acordemos el primer paso.', [deckColumn(0), 890, 1430, 58], { surface: accent });
}

export const swissFamily = {
    key: 'suizo',
    family: 'Suizo',
    category: 'Mensajes',
    description: 'Tipografía pesada con un bloque de color en una retícula de doce columnas.',
    palette: ['#171717', '#ff533f', '#fffdf5', '#171717'],
    fonts: { display: 'Inter', text: 'Inter' },
    weight: 900,
    compose: swiss,
};

export const deckVariants = [
    { key: 'suizo-portada', name: 'Portada suiza', pages: 1, compose: (page) => deckCover(page) },
    { key: 'suizo-agenda', name: 'Agenda suiza', pages: 3, compose: deckAgenda },
];
