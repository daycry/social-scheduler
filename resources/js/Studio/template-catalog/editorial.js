import { accent, caps, display, fontRoom, ink, linear, paper, pop, shadow, white } from './composition.js';

const editorialLayouts = {
    square: {
        label: [84, 86, 540, 32],
        number: [770, 82, 226, 36],
        rule: 158,
        title: [78, 217, 922, 202],
        support: [84, 765, 800, 44],
        action: [84, 928, 650, 32],
        footer: 885,
    },
    feed: {
        label: [84, 100, 520, 32],
        number: [746, 95, 250, 40],
        rule: 185,
        title: [77, 322, 924, 220],
        support: [380, 953, 612, 44],
        action: [380, 1184, 600, 34],
        footer: 905,
    },
    story: {
        label: [90, 254, 900, 40],
        number: [90, 884, 900, 236],
        rule: 319,
        title: [90, 353, 900, 224],
        support: [90, 1400, 900, 58],
        action: [90, 1522, 900, 40],
        footer: 1215,
    },
};

function editorial(page, format) {
    const layout = editorialLayouts[format];
    const draw = page('Portada editorial');
    draw.rect('Filete de cabecera', [84, layout.rule, 912, 3], ink);
    draw.rect('Filete de pie', [84, layout.footer, 912, 3], ink);
    draw.rect('Marca de edición', [0, layout.rule, 48, 3], pop);
    draw.text('Antetítulo', 'CUADERNO ABIERTO', layout.label, caps);
    draw.text('Edición', 'N.º 04', layout.number, {
        ...display,
        textAlign: 'right',
        color: format === 'story' ? accent : ink,
    });
    draw.text('Titular', 'Otra\nmirada', layout.title, { ...display, lineHeight: 0.88, charSpacing: -47 });
    draw.text('Apoyo', 'Ideas para ver más.', layout.support);
    draw.text('Llamada a la acción', 'ABRE LA EDICIÓN', layout.action, { ...caps, color: accent });
}

const neonLayouts = {
    square: {
        size: [1080, 1080],
        center: [0.48, 0.46],
        edge: 82,
        label: [86, 98, 900, 32],
        title: [80, 298, 920, 164],
        support: [86, 754, 870, 46],
        action: [86, 911, 720, 32],
        trace: [84, 700, 160, 4],
        grid: 90,
    },
    feed: {
        size: [1080, 1350],
        center: [0.67, 0.48],
        edge: 82,
        label: [86, 116, 900, 32],
        title: [80, 401, 920, 176],
        support: [86, 1004, 850, 48],
        action: [670, 1184, 324, 32],
        trace: [86, 949, 908, 4],
        grid: 90,
    },
    story: {
        size: [1080, 1920],
        center: [0.5, 0.52],
        edge: 82,
        label: [90, 254, 900, 40],
        title: [90, 323, 900, 220],
        support: [90, 1400, 900, 58],
        action: [90, 1522, 900, 40],
        trace: [90, 1272, 230, 5],
        grid: 90,
    },
    landscape: {
        size: [1920, 1080],
        center: [0.62, 0.42],
        edge: 112,
        label: [116, 105, 1500, 36],
        title: [110, 329, 1700, 192],
        support: [118, 837, 950, 56],
        action: [1326, 881, 468, 36],
        trace: [118, 803, 1678, 4],
        grid: 104,
    },
};

const neonPaper = '#28213a';

function neon(page, format) {
    const layout = neonLayouts[format];
    const [width, height] = layout.size;
    const [cx, cy] = layout.center;
    const draw = page('Pulso solar', {
        type: 'radial',
        cx,
        cy,
        r: 0.73,
        stops: [
            { offset: 0, color: neonPaper },
            { offset: 1, color: '#090912' },
        ],
    });
    const { edge, grid } = layout;
    for (let x = edge; x <= width - edge + 4; x += grid) {
        draw.rect('Rejilla vertical', [x, 0, 2, height], white, { opacity: 0.08 });
    }
    for (let y = edge; y < height; y += grid) {
        draw.rect('Rejilla horizontal', [0, y, width, 2], white, { opacity: 0.08 });
    }
    if (format === 'story') {
        draw.ellipse('Halo exterior', [239, 804, 602, 392], '#00000000', {
            stroke: { alpha: accent, opacity: '90' },
            strokeWidth: 3,
            shadow: shadow(accent, 38),
        });
        draw.ellipse('Pulso de luz', [310, 849, 460, 302], '#00000000', {
            stroke: pop,
            strokeWidth: 5,
            shadow: [shadow(accent, 18), shadow(accent, 46)],
        });
    }
    draw.rect('Trazo de luz', layout.trace, pop);
    // La muestra incluye el punto más claro del degradado y el cruce de dos líneas de rejilla.
    const onGlow = { surface: '#494355', color: white };
    draw.text('Antetítulo', 'ESTRENO / TEMPORADA 02', layout.label, { ...caps, ...onGlow });
    draw.text('Titular', format === 'landscape' ? 'Pulso solar' : 'Pulso\nsolar', layout.title, {
        ...display,
        ...onGlow,
        lineHeight: 0.96,
        charSpacing: -40,
        shadow: [
            shadow({ alpha: accent, opacity: 'cc' }, 12),
            shadow({ alpha: accent, opacity: '90' }, 35),
            shadow({ alpha: accent, opacity: '58' }, 75),
        ],
    });
    draw.text('Apoyo', 'Una señal en la noche.', layout.support, onGlow);
    draw.text('Llamada a la acción', 'VER ESTRENO', layout.action, {
        ...caps,
        ...onGlow,
        color: pop,
        textAlign: format === 'feed' || format === 'landscape' ? 'right' : 'left',
    });
}

const quotes = {
    square: {
        mark: [84, 98, 294, 162],
        title: [90, 296, 906, 140],
        support: [94, 696, 800, 43],
        rule: [94, 814, 90, 4],
        signature: [212, 796, 750, 35],
        action: [94, 934, 840, 32],
    },
    feed: {
        mark: [690, 126, 294, 162],
        title: [90, 390, 906, 152],
        support: [94, 884, 850, 46],
        rule: [626, 1054, 370, 4],
        signature: [426, 1085, 570, 37],
        action: [94, 1210, 810, 32],
    },
    story: {
        mark: [90, 330, 294, 162],
        title: [90, 584, 900, 202],
        support: [90, 1400, 900, 58],
        rule: [90, 1158, 128, 4],
        signature: [248, 1128, 742, 46],
        action: [90, 1522, 900, 40],
    },
};

const comma = [
    ['M', 130, 0],
    ['L', 130, 26],
    ['C', 84, 37, 56, 71, 54, 91],
    ['L', 124, 91],
    ['L', 124, 162],
    ['L', 0, 162],
    ['L', 0, 113],
    ['C', 0, 49, 48, 12, 130, 0],
    ['Z'],
];

function quote(page, format) {
    const layout = quotes[format];
    const draw = page('Cita');
    const [x, y] = layout.mark;
    const scale = format === 'story' ? 1.28 : 1;
    for (const left of [x, x + 164 * scale]) {
        draw.path('Comilla de apertura', [left, y, 130, 162], comma, accent, { scaleX: scale, scaleY: scale });
    }
    draw.rect('Filete de firma', layout.rule, accent);
    if (format === 'story') draw.text('Antetítulo', 'CUADERNO DE NOTAS', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Mira dos\nveces', layout.title, {
        ...display,
        fontStyle: 'italic',
        lineHeight: 0.96,
        charSpacing: -30,
    });
    draw.text('Apoyo', 'Notas de un paseo.', layout.support);
    draw.text('Firma', 'ELENA VIDAL', layout.signature, { ...caps, textAlign: format === 'feed' ? 'right' : 'left' });
    draw.text('Llamada a la acción', 'GUARDA LA FRASE', layout.action, { ...caps, color: accent });
}

const stats = {
    square: {
        title: [86, 82, 910, 114],
        number: [84, 354, 396],
        unit: 112,
        track: [84, 830, 912, 20],
        support: [84, 870, 900, 42],
        source: [84, 956, 610, 32],
        action: [720, 956, 274, 32],
    },
    feed: {
        title: [86, 106, 910, 118],
        number: [84, 394, 420],
        unit: 120,
        track: [84, 907, 912, 24],
        support: [84, 978, 900, 47],
        source: [84, 1128, 900, 32],
        action: [84, 1212, 650, 34],
    },
    story: {
        title: [90, 323, 900, 180],
        number: [90, 773, 520],
        unit: 160,
        track: [90, 1302, 900, 20],
        support: [90, 1362, 900, 58],
        source: [90, 1455, 900, 40],
        action: [90, 1527, 900, 40],
    },
};

function statistic(page, format) {
    const layout = stats[format];
    const draw = page('El dato');
    const [x, y, width, height] = layout.track;
    const [numberX, numberY, numberSize] = layout.number;
    const numberRight = 724;
    const unitX = numberRight + numberSize * 0.04;
    // Fabric coloca la línea base de un Textbox a 1.13 × (1 − 0.222) em desde el borde superior.
    const unitY = numberY + (numberSize - layout.unit) * 1.13 * (1 - 0.222);
    const numberRoom = fontRoom('68', numberRight - numberX, numberSize, -32);
    const unitRoom = fontRoom('%', 990 - unitX, layout.unit);
    const room = Object.fromEntries(
        Object.entries(numberRoom).map(([profile, fits]) => [profile, fits && unitRoom[profile]]),
    );
    const figure = { ...display, requireDisplay: true, room, color: accent };
    draw.rect('Fondo del indicador', layout.track, ink, { opacity: 0.25 });
    draw.rect('Avance del 68 %', [x, y, width * 0.68, height], linear(accent, pop, 0));
    if (format === 'story') draw.text('Antetítulo', 'MOVILIDAD COTIDIANA', [90, 254, 900, 40], caps);
    draw.text('Titular', format === 'story' ? 'La bici\ngana' : 'La bici gana', layout.title, {
        ...display,
        fallbackRole: 'text',
        fontWeight: 800,
        lineHeight: 0.87,
        charSpacing: -30,
    });
    draw.text('Cifra', '68', [numberX, numberY, numberRight - numberX, numberSize], {
        ...figure,
        charSpacing: -32,
        textAlign: 'right',
    });
    draw.text('Unidad', '%', [unitX, unitY, 990 - unitX, layout.unit], {
        ...figure,
        textAlign: 'left',
    });
    draw.text('Apoyo', 'Elige pedalear al trabajo.', layout.support);
    draw.text('Fuente del dato', 'EJEMPLO · 120 RESPUESTAS', layout.source, caps);
    draw.text('Llamada a la acción', 'VER EL DATO', layout.action, {
        ...caps,
        textAlign: format === 'square' ? 'right' : 'left',
    });
}

export const editorialFamilies = [
    {
        key: 'editorial',
        family: 'Portada editorial',
        category: 'Anuncios',
        description: 'Una portada de revista con serif a gran escala y filetes de edición.',
        palette: ['#252017', '#8e431d', '#faf1dd', '#bd5b30'],
        fonts: { display: 'Fraunces', text: 'Inter' },
        weight: 800,
        compose: editorial,
    },
    {
        key: 'neon',
        family: 'Neón',
        category: 'Lanzamientos',
        description: 'Una señal luminosa sobre una rejilla nocturna.',
        palette: ['#170f25', '#b25dff', '#eae2f6', '#d2afff'],
        darkPaper: neonPaper,
        fonts: { display: 'Unbounded', text: 'Inter' },
        weight: 700,
        compose: neon,
    },
    {
        key: 'cita',
        family: 'Cita',
        category: 'Citas',
        description: 'Una cita en itálica con comillas dibujadas y firma.',
        palette: ['#261927', '#9d294b', '#f9ebee', '#9d294b'],
        fonts: { display: 'Playfair Display', text: 'Inter' },
        weight: 600,
        compose: quote,
    },
    {
        key: 'dato',
        family: 'El dato',
        category: 'Estadísticas',
        description: 'Una cifra condensada de gran escala con un indicador de progreso.',
        palette: ['#142c21', '#126040', '#edf4db', '#3d8854'],
        fonts: { display: 'Anton', text: 'DM Sans' },
        weight: 400,
        compose: statistic,
    },
];
