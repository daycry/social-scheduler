import {
    accent,
    caps,
    display,
    figure,
    ink,
    linear,
    paper,
    pop,
    right,
    shadow,
    translucent,
    transparent,
    white,
} from './composition.js';

const editorialLayouts = {
    square: {
        label: [84, 82, 600, 32],
        number: [746, 78, 250, 36],
        rule: 140,
        title: [80, 150, 920, 188],
        photo: [84, 566, 912, 330],
        support: [84, 934, 510, 42],
        action: [610, 941, 386, 32],
    },
    feed: {
        label: [84, 86, 600, 32],
        number: [746, 82, 250, 38],
        rule: 148,
        title: [80, 162, 920, 232],
        photo: [84, 670, 912, 482],
        support: [84, 1196, 510, 46],
        action: [610, 1205, 386, 32],
    },
    story: {
        label: [90, 254, 560, 40],
        number: [690, 250, 300, 44],
        rule: 322,
        title: [86, 334, 904, 230],
        support: [90, 838, 900, 58],
        action: [90, 922, 900, 40],
        photo: [0, 1020, 1080, 900],
    },
};

function editorial(page, format) {
    const layout = editorialLayouts[format];
    const story = format === 'story';
    const draw = page('Portada editorial');
    const [x, , width] = story ? [90, 0, 900] : layout.photo;
    draw.photo('Foto de portada', 'stoneware-cup', layout.photo, story ? [0, 110, 768] : [0, 170, 768]);
    draw.rect('Filete de cabecera', [x, layout.rule, width, 4], ink);
    draw.text('Antetítulo', 'CUADERNO ABIERTO', layout.label, caps);
    draw.text('Edición', 'N.º 04', layout.number, { ...display, ...right, color: accent });
    draw.text('Titular', 'Otra\nmirada', layout.title, { ...display, lineHeight: 0.84, charSpacing: -30 });
    draw.text('Apoyo', 'Ideas para ver más.', layout.support);
    draw.text('Llamada a la acción', 'ABRE LA EDICIÓN', layout.action, {
        ...caps,
        color: accent,
        textAlign: story ? 'left' : 'right',
    });
}

const neonLayouts = {
    square: {
        size: [1080, 1080],
        edge: 90,
        sun: [800, 300, 170],
        label: [86, 92, 560, 32],
        title: [80, 470, 920, 180],
        support: [86, 928, 520, 44],
        action: [620, 936, 374, 32],
        trace: [86, 888, 908, 4],
    },
    feed: {
        size: [1080, 1350],
        edge: 90,
        sun: [770, 400, 215],
        label: [86, 100, 560, 32],
        title: [80, 690, 920, 188],
        support: [86, 1192, 520, 45],
        action: [620, 1200, 374, 32],
        trace: [86, 1140, 908, 4],
    },
    story: {
        size: [1080, 1920],
        edge: 90,
        sun: [540, 632, 196],
        label: [90, 254, 900, 40],
        title: [86, 890, 904, 220],
        support: [90, 1424, 900, 58],
        action: [90, 1518, 900, 40],
        trace: [90, 1390, 900, 5],
    },
    landscape: {
        size: [1920, 1080],
        edge: 96,
        sun: [1440, 440, 260],
        label: [116, 105, 900, 36],
        title: [108, 280, 1000, 230],
        support: [118, 916, 950, 56],
        action: [1326, 930, 468, 36],
        trace: [118, 872, 1678, 4],
    },
};

const neonPaper = '#28213a';

function neon(page, format) {
    const layout = neonLayouts[format];
    const [width, height] = layout.size;
    const [sunX, sunY, radius] = layout.sun;
    const draw = page('Pulso solar', {
        type: 'radial',
        cx: sunX / width,
        cy: sunY / height,
        r: 0.8,
        stops: [
            { offset: 0, color: neonPaper },
            { offset: 1, color: '#090912' },
        ],
    });
    const { edge } = layout;
    for (let x = edge; x <= width - edge + 4; x += edge) {
        draw.rect('Rejilla vertical', [x, 0, 2, height], white, { opacity: 0.07 });
    }
    for (let y = edge; y < height; y += edge) {
        draw.rect('Rejilla horizontal', [0, y, width, 2], white, { opacity: 0.07 });
    }
    for (const [scale, alpha] of [
        [1.52, '66'],
        [1.26, 'b3'],
    ]) {
        const ring = radius * scale;
        draw.ellipse('Halo', [sunX - ring, sunY - ring, ring * 2, ring * 2], transparent, {
            stroke: translucent(accent, alpha),
            strokeWidth: 3,
            shadow: shadow(accent, 30),
        });
    }
    draw.ellipse('Sol', [sunX - radius, sunY - radius, radius * 2, radius * 2], linear(pop, accent, 90), {
        shadow: [shadow(translucent(accent, 'cc'), 30), shadow(translucent(accent, '90'), 80)],
    });
    // Franjas del horizonte: cada una es más ancha que la anterior y solo cubre el sol.
    for (const [index, thickness] of [0.05, 0.075, 0.1, 0.13].entries()) {
        const y = radius * (0.12 + index * 0.23);
        const half = Math.sqrt(radius ** 2 - y ** 2) + 2;
        draw.rect('Franja del horizonte', [sunX - half, sunY + y, half * 2, radius * thickness], neonPaper);
    }
    draw.rect('Trazo de luz', layout.trace, figure(pop, neonPaper));
    // La muestra incluye el punto más claro del degradado y el cruce de dos líneas de rejilla.
    const onGlow = { surface: '#494355', color: white };
    draw.text('Antetítulo', 'ESTRENO / T. 02', layout.label, { ...caps, ...onGlow });
    draw.text('Titular', 'Pulso\nsolar', layout.title, {
        ...display,
        ...onGlow,
        lineHeight: 0.94,
        charSpacing: -30,
        shadow: [shadow(translucent(accent, 'cc'), 12), shadow(translucent(accent, '80'), 40)],
    });
    draw.text('Apoyo', 'Una señal en la noche.', layout.support, onGlow);
    draw.text('Llamada a la acción', 'VER ESTRENO', layout.action, {
        ...caps,
        ...onGlow,
        color: pop,
        textAlign: format === 'story' ? 'left' : 'right',
    });
}

const quotes = {
    square: {
        mark: [84, 84, 0.72],
        title: [80, 226, 916, 178],
        band: [0, 720, 1080, 360],
        photo: [84, 784, 150],
        signature: [266, 800, 640, 36],
        support: [266, 852, 640, 42],
        action: [84, 956, 912, 32],
    },
    feed: {
        mark: [84, 96, 0.95],
        title: [80, 296, 916, 212],
        band: [0, 880, 1080, 470],
        photo: [84, 958, 176],
        signature: [296, 984, 640, 40],
        support: [296, 1042, 640, 46],
        action: [84, 1220, 912, 34],
    },
    story: {
        mark: [90, 350, 1.1],
        title: [86, 572, 904, 220],
        band: [0, 1130, 1080, 790],
        photo: [90, 1206, 190],
        signature: [316, 1232, 674, 46],
        support: [316, 1296, 674, 56],
        action: [90, 1500, 900, 40],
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
    const [x, y, scale] = layout.mark;
    const [photoX, photoY, size] = layout.photo;
    const onBand = { surface: accent, color: paper };
    draw.rect('Banda de la firma', layout.band, accent);
    for (const left of [x, x + 164 * scale]) {
        draw.path('Comilla de apertura', [left, y, 130, 162], comma, figure(accent, paper), {
            scaleX: scale,
            scaleY: scale,
        });
    }
    draw.photo('Foto de la firma', 'stoneware-cup', [photoX, photoY, size, size], [70, 90, 600], {
        mask: { type: 'ellipse' },
    });
    if (format === 'story') draw.text('Antetítulo', 'CUADERNO DE NOTAS', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Mira dos\nveces', layout.title, {
        ...display,
        fontStyle: 'italic',
        lineHeight: 0.92,
        charSpacing: -20,
    });
    draw.text('Firma', 'ELENA VIDAL', layout.signature, { ...caps, ...onBand });
    draw.text('Apoyo', 'Ceramista en Taller Alba', layout.support, onBand);
    draw.text('Llamada a la acción', 'GUARDA LA FRASE', layout.action, { ...caps, ...onBand });
}

const stats = {
    square: {
        title: [82, 74, 914, 110],
        block: [0, 336, 1080, 470],
        number: [78, 371, 924, 350],
        track: [84, 726, 912, 28],
        support: [84, 838, 912, 46],
        source: [84, 940, 560, 32],
        action: [660, 940, 336, 32],
    },
    feed: {
        title: [82, 78, 914, 144],
        block: [0, 416, 1080, 551],
        number: [78, 465, 924, 395],
        track: [84, 873, 912, 34],
        support: [84, 1034, 912, 50],
        source: [84, 1196, 560, 32],
        action: [660, 1196, 336, 32],
    },
    story: {
        title: [86, 314, 904, 190],
        block: [0, 764, 1080, 531],
        number: [84, 814, 906, 385],
        track: [90, 1205, 900, 34],
        support: [90, 1346, 900, 58],
        source: [90, 1440, 900, 38],
        action: [90, 1518, 900, 40],
    },
};

function statistic(page, format) {
    const layout = stats[format];
    const draw = page('El dato');
    const [x, y, width, height] = layout.track;
    const radius = height / 2;
    draw.rect('Bloque del dato', layout.block, accent);
    draw.rect('Fondo del indicador', layout.track, figure(paper, accent), { opacity: 0.3, radius });
    draw.rect('Avance del 68 %', [x, y, width * 0.68, height], figure(paper, accent), { radius });
    if (format === 'story') draw.text('Antetítulo', 'MOVILIDAD COTIDIANA', [90, 254, 900, 40], caps);
    draw.text('Titular', 'La bici\ngana', layout.title, {
        role: 'text',
        fontWeight: 800,
        lineHeight: 0.88,
        charSpacing: -30,
    });
    draw.text('Cifra', '68 %', layout.number, { ...display, surface: accent, color: paper });
    draw.text('Apoyo', 'Elige pedalear al trabajo.', layout.support);
    draw.text('Fuente del dato', '120 RESPUESTAS', layout.source, caps);
    draw.text('Llamada a la acción', 'VER EL DATO', layout.action, {
        ...caps,
        color: accent,
        textAlign: format === 'story' ? 'left' : 'right',
    });
}

export const editorialFamilies = [
    {
        key: 'editorial',
        family: 'Portada editorial',
        category: 'Portadas y presentaciones',
        description: 'Una portada de revista con serif a gran escala y foto reemplazable.',
        palette: ['#252017', '#8e431d', '#faf1dd', '#bd5b30'],
        fonts: { display: 'Fraunces', text: 'Inter' },
        weight: 800,
        compose: editorial,
    },
    {
        key: 'neon',
        family: 'Neón',
        category: 'Promociones',
        description: 'Lanzamientos y estrenos con un sol luminoso sobre una rejilla nocturna.',
        palette: ['#170f25', '#b25dff', '#eae2f6', '#ff9ad5'],
        darkPaper: neonPaper,
        fonts: { display: 'Unbounded', text: 'Inter' },
        weight: 700,
        compose: neon,
    },
    {
        key: 'cita',
        family: 'Cita',
        category: 'Comunidad',
        description: 'Una frase en itálica con comillas dibujadas, retrato y firma.',
        palette: ['#261927', '#9d294b', '#f9ebee', '#d98aa0'],
        fonts: { display: 'Playfair Display', text: 'Inter' },
        weight: 600,
        compose: quote,
    },
    {
        key: 'dato',
        family: 'El dato',
        category: 'Datos e informes',
        description: 'Una cifra condensada de gran escala con un indicador de progreso.',
        palette: ['#142c21', '#126040', '#edf4db', '#3d8854'],
        fonts: { display: 'Anton', text: 'DM Sans' },
        weight: 400,
        compose: statistic,
    },
];
