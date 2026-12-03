import {
    accent,
    arrow,
    caps,
    centered,
    display,
    ink,
    lift,
    linear,
    paper,
    pop,
    starPath,
    white,
} from './composition.js';

const offerLayouts = {
    square: {
        title: [84, 84, 908, 160],
        support: [89, 462, 895, 43],
        old: [90, 529, 400, 68],
        price: [82, 620, 616, 234],
        seal: [706, 514, 284],
        action: [88, 938, 880, 33],
        rule: 909,
    },
    feed: {
        title: [84, 136, 908, 174],
        support: [89, 551, 895, 46],
        old: [92, 628, 425, 76],
        price: [82, 735, 640, 262],
        seal: [682, 673, 308],
        action: [88, 1200, 880, 35],
        rule: 1123,
    },
    story: {
        title: [90, 324, 900, 216],
        support: [90, 1400, 900, 58],
        old: [90, 838, 400, 86],
        price: [90, 955, 576, 348],
        seal: [650, 836, 340],
        action: [90, 1522, 900, 40],
        rule: 1360,
    },
};

function offer(page, format) {
    const layout = offerLayouts[format];
    const draw = page('Oferta');
    const [x, y, size] = layout.seal;
    const rotation = -12;
    const angle = (rotation * Math.PI) / 180;
    const center = size / 2;
    const cos = Math.cos(angle);
    const sin = Math.sin(angle);
    const rotatedPoint = (dx, dy) => [x + center + dx * cos - dy * sin, y + center + dx * sin + dy * cos];
    const discountSize = format === 'story' ? 72 : 64;
    draw.path('Sello de descuento', [...rotatedPoint(-center, -center), size, size], starPath(12, 0.77, size), accent, {
        rotation,
        shadow: lift,
    });
    draw.rect('Filete de oferta', [86, layout.rule, 908, 4], pop);
    if (format === 'story') draw.text('Antetítulo', 'EDICIÓN LIMITADA', [90, 254, 900, 40], caps);
    draw.text('Titular', format === 'story' ? 'Arte\nen casa' : 'Arte en casa', layout.title, {
        ...display,
        lineHeight: 0.92,
        charSpacing: -55,
    });
    draw.text('Apoyo', 'Láminas de edición corta.', layout.support);
    const [oldX, oldY, , oldSize] = layout.old;
    draw.text('Precio anterior', '24 €', layout.old, { ...display, requireDisplay: true });
    draw.rect('Tachado', [oldX - 3, oldY + oldSize * 0.51, oldSize * 1.8 + 4, 5], accent);
    draw.text('Precio', '18 €', layout.price, { ...display, requireDisplay: true, charSpacing: -36 });
    draw.text('Descuento', '−25 %', [...rotatedPoint(38 - center, -discountSize * 0.52), size - 76, discountSize], {
        ...display,
        ...centered,
        surface: accent,
        rotation,
        requireDisplay: true,
    });
    draw.text('Llamada a la acción', 'ELIGE TU LÁMINA', layout.action, { ...caps, color: accent });
}

const reviewLayouts = {
    square: {
        title: [84, 94, 912, 140],
        card: [84, 455, 912, 445],
        inset: 52,
        stars: 53,
        support: [136, 605, 804, 46],
        avatar: [137, 764, 91],
        signature: [254, 784, 600, 39],
        action: [86, 949, 860, 32],
    },
    feed: {
        title: [84, 136, 912, 147],
        card: [84, 519, 912, 560],
        inset: 60,
        stars: 61,
        support: [144, 688, 800, 51],
        avatar: [729, 880, 97],
        signature: [145, 905, 554, 40],
        action: [86, 1196, 860, 35],
    },
    story: {
        title: [90, 330, 900, 162],
        card: [90, 748, 900, 685],
        inset: 56,
        stars: 88,
        support: [146, 1040, 788, 60],
        avatar: [146, 1260, 116],
        signature: [290, 1288, 620, 48],
        action: [90, 1522, 900, 40],
    },
};

function review(page, format) {
    const layout = reviewLayouts[format];
    const draw = page('Reseña');
    const story = format === 'story';
    const [x, y] = layout.card;
    draw.rect('Tarjeta del testimonio', layout.card, white, { radius: 32, shadow: lift });
    for (let i = 0; i < 5; i++) {
        draw.path(
            'Estrella de valoración',
            [x + layout.inset + i * (layout.stars + 18), y + 71, layout.stars, layout.stars],
            starPath(5, 0.47, layout.stars),
            accent,
        );
    }
    const [ax, ay, size] = layout.avatar;
    draw.ellipse('Avatar', [ax, ay, size, size], pop);
    draw.text('Iniciales', 'MC', [ax + 8, ay + (story ? 36 : 22), size - 16, story ? 42 : 33], {
        ...display,
        ...centered,
        surface: pop,
    });
    if (story) draw.text('Antetítulo', 'TESTIMONIO', [90, 254, 900, 40], caps);
    draw.text('Titular', 'Volvería ya', layout.title, { ...display, charSpacing: -49 });
    const quote = story
        ? '«Me atendieron\ncon calma. Todo\nquedó claro.»'
        : '«Me atendieron con calma.\nTodo quedó claro.»';
    draw.text('Apoyo', quote, layout.support, {
        fontStyle: 'italic',
        surface: white,
    });
    draw.text('Firma', 'Mara Cruz', layout.signature, { ...display, surface: white });
    draw.text('Llamada a la acción', 'LEE MÁS RESEÑAS', layout.action, { ...caps, color: accent });
}

const covers = {
    square: {
        label: [88, 95, 850, 32],
        title: [84, 244, 908, 154],
        support: [89, 688, 900, 45],
        action: [88, 929, 570, 32],
        arrow: [785, 902, 208, 54],
        block: [746, 846, 334, 234],
    },
    feed: {
        label: [88, 113, 850, 33],
        title: [84, 322, 908, 172],
        support: [89, 859, 900, 48],
        action: [88, 1172, 530, 34],
        arrow: [789, 1142, 197, 58],
        block: [736, 1066, 344, 284],
    },
    carousel: {
        label: [88, 110, 850, 33],
        title: [84, 307, 900, 170],
        support: [89, 829, 900, 48],
        action: [88, 1174, 540, 34],
        arrow: [770, 1140, 212, 56],
        block: [724, 1060, 356, 290],
    },
    story: {
        label: [90, 254, 900, 40],
        title: [90, 330, 900, 216],
        support: [90, 1400, 900, 58],
        action: [90, 1522, 900, 40],
        arrow: [467, 894, 146, 303],
        block: [0, 822, 1080, 456],
    },
};

function educationCover(page, format) {
    const layout = covers[format];
    const draw = page('Portada');
    draw.rect('Bloque de avance', layout.block, accent);
    arrow(draw, layout.arrow, { readable: { surface: accent, color: white } }, format === 'story');
    if (format === 'carousel' || format === 'story') {
        draw.text('Progreso', 'GUÍA / 1 DE 3', layout.label, caps);
    } else {
        draw.text('Antetítulo', 'GUÍA DE FOTOGRAFÍA', layout.label, caps);
    }
    draw.text('Titular', 'Cuida\ntu luz', layout.title, { ...display, lineHeight: 0.9, charSpacing: -48 });
    draw.text('Apoyo', 'Fotos más claras en casa.', layout.support);
    const action = {
        square: 'GUARDA LA IDEA',
        feed: 'GUARDA LA IDEA',
        carousel: 'DESLIZA PARA SEGUIR',
        story: 'TOCA PARA SEGUIR',
    }[format];
    draw.text('Llamada a la acción', action, layout.action, { ...caps, color: accent });
}

function educationStep(page, story) {
    const draw = page('Interior');
    const y = story ? 254 : 113;
    const ruleY = y + (story ? 65 : 83);
    draw.rect('Línea de progreso', [88, ruleY, 900, 4], ink);
    draw.rect('Progreso completado', [88, ruleY, 600, 4], accent);
    draw.text('Progreso', '02 / 03', [88, y, 890, story ? 40 : 36], caps);
    draw.text('Titular', 'Usa la\nventana', [84, story ? 355 : 271, 900, story ? 204 : 156], {
        ...display,
        lineHeight: 0.91,
        charSpacing: -50,
    });
    const boxTop = story ? 858 : 776;
    const boxHeight = story ? 595 : 263;
    draw.rect('Ficha del paso', [88, boxTop, 900, boxHeight], linear(accent, pop, 0));
    draw.rect('Fondo del consejo', [story ? 106 : 96, boxTop, story ? 882 : 892, boxHeight], white);
    if (story) {
        draw.text('Paso', 'PASO 02', [146, 934, 760, 72], { ...display, surface: white, color: accent });
        draw.rect('Filete del consejo', [146, 1073, 760, 4], pop);
    }
    draw.text(
        'Apoyo',
        'Colócate de lado.\nGira hasta ver el relieve.',
        [138, boxTop + (story ? 404 : 51), 801, story ? 56 : 49],
        {
            surface: white,
        },
    );
    draw.text(
        'Llamada a la acción',
        story ? 'TOCA PARA SEGUIR' : 'DESLIZA PARA SEGUIR',
        [88, story ? 1522 : 1190, 880, story ? 40 : 37],
        { ...caps, color: accent },
    );
}

function educationClose(page, story) {
    const draw = page('Cierre', ink);
    const y = story ? 254 : 111;
    const onDark = { color: white };
    draw.rect('Línea final', [88, y + (story ? 65 : 85), 900, 5], pop);
    const [x, top, width, height, notch] = story ? [674, 824, 310, 476, 108] : [866, 800, 122, 235, 44];
    draw.path(
        'Marcador de guardado',
        [x, top, width, height],
        [['M', 0, 0], ['L', width, 0], ['L', width, height], ['L', width / 2, height - notch], ['L', 0, height], ['Z']],
        accent,
    );
    draw.text('Progreso', '03 / 03', [88, y, 890, story ? 40 : 36], { ...caps, ...onDark });
    draw.text('Titular', 'Prueba\ntu luz', [84, story ? 355 : 300, 900, story ? 208 : 167], {
        ...display,
        ...onDark,
        lineHeight: 0.9,
        charSpacing: -53,
    });
    draw.text(
        'Apoyo',
        'La próxima foto es tuya.',
        [89, story ? 1400 : 837, story ? 900 : 746, story ? 58 : 48],
        onDark,
    );
    draw.text('Llamada a la acción', 'GUARDA Y COMPARTE', [89, story ? 1522 : 1190, 880, story ? 40 : 39], {
        ...caps,
        color: pop,
    });
}

function education(page, format) {
    educationCover(page, format);
    if (format === 'story' || format === 'carousel') {
        educationStep(page, format === 'story');
        educationClose(page, format === 'story');
    }
}

export const campaignFamilies = [
    {
        key: 'oferta',
        family: 'Oferta',
        category: 'Promociones',
        description: 'Un sello dentado acompaña al precio nuevo y al tachado.',
        palette: ['#30211e', '#e26a4b', '#ffedca', '#ad4432'],
        fonts: { display: 'Anton', text: 'Inter' },
        weight: 400,
        compose: offer,
    },
    {
        key: 'resena',
        family: 'Reseña',
        category: 'Testimonios',
        description: 'Una tarjeta de testimonio con cinco estrellas y avatar tipográfico.',
        palette: ['#25241c', '#9d4b28', '#f4e8d2', '#edbd64'],
        fonts: { display: 'DM Sans', text: 'Lora' },
        weight: 700,
        compose: review,
    },
    {
        key: 'educativo',
        family: 'Carrusel educativo',
        category: 'Guías',
        description: 'Una guía de fotografía con paso, progreso y cierre para guardar.',
        palette: ['#193445', '#14687a', '#f3f4e2', '#a8d7c4'],
        fonts: { display: 'Space Grotesk', text: 'Inter' },
        weight: 700,
        compose: education,
    },
];
