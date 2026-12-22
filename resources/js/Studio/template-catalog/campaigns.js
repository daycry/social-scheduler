import {
    accent,
    arrow,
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
    starPath,
} from './composition.js';

const offerLayouts = {
    square: {
        photo: [540, 0, 540, 1080],
        crop: [150, 0, 384],
        title: [80, 74, 440, 138],
        support: [84, 420, 420, 42],
        copy: 'Hecha a mano,\nedición corta.',
        old: [84, 560, 420, 72],
        price: [78, 660, 440, 220],
        action: [84, 910, 420, 86],
        actionSize: 32,
        seal: [890, 184, 270],
    },
    feed: {
        photo: [0, 0, 1080, 650],
        crop: [0, 150, 768],
        title: [80, 682, 560, 172],
        support: [84, 1078, 912, 46],
        copy: 'Hecha a mano, edición corta.',
        old: [668, 738, 328, 80],
        price: [662, 842, 338, 200],
        action: [84, 1164, 912, 98],
        actionSize: 35,
        seal: [850, 560, 280],
    },
    story: {
        photo: [0, 0, 1080, 860],
        crop: [0, 100, 768],
        label: [90, 906, 700, 40],
        title: [86, 962, 560, 176],
        support: [90, 1378, 900, 56],
        copy: 'Hecha a mano, edición corta.',
        old: [668, 1018, 322, 84],
        price: [662, 1128, 332, 200],
        action: [90, 1470, 900, 110],
        actionSize: 40,
        seal: [850, 790, 330],
    },
};

function offer(page, format) {
    const layout = offerLayouts[format];
    const draw = page('Oferta');
    const [centerX, centerY, size] = layout.seal;
    const rotation = -12;
    const angle = (rotation * Math.PI) / 180;
    const [cos, sin] = [Math.cos(angle), Math.sin(angle)];
    const rotated = (dx, dy) => [centerX + dx * cos - dy * sin, centerY + dx * sin + dy * cos];
    const discountSize = Math.round(size * 0.27);
    draw.photo('Foto de producto', 'stoneware-cup', layout.photo, layout.crop);
    draw.path('Sello de descuento', [...rotated(-size / 2, -size / 2), size, size], starPath(14, 0.82, size), accent, {
        rotation,
        shadow: lift,
    });
    if (layout.label) draw.text('Antetítulo', 'EDICIÓN LIMITADA', layout.label, caps);
    draw.text('Titular', 'Taza\nde gres', layout.title, { ...display, lineHeight: 0.94, charSpacing: -10 });
    draw.text('Apoyo', layout.copy, layout.support, { lineHeight: 1.12 });
    const [oldX, oldY, , oldSize] = layout.old;
    draw.text('Precio anterior', '24 €', layout.old, display);
    draw.rect('Tachado', [oldX - 6, oldY + oldSize * 0.5, oldSize * 1.62 + 12, 7], figure(accent, paper));
    draw.text('Precio', '18 €', layout.price, { ...display, color: accent });
    draw.text('Descuento', '−25 %', [...rotated(24 - size / 2, -discountSize * 0.55), size - 48, discountSize], {
        ...display,
        ...centered,
        surface: accent,
        rotation,
    });
    button(draw, layout.action, 'PIDE LA TUYA', layout.actionSize);
}

const reviewLayouts = {
    square: {
        backdrop: 560,
        title: [80, 72, 916, 130],
        card: [84, 368, 912, 540],
        inset: 56,
        stars: 46,
        quote: 52,
        avatar: 104,
        name: 42,
        action: [84, 948, 912, 32],
    },
    feed: {
        backdrop: 760,
        title: [80, 82, 916, 184],
        card: [84, 510, 912, 640],
        inset: 64,
        stars: 60,
        quote: 66,
        avatar: 124,
        name: 46,
        action: [84, 1212, 912, 35],
    },
    story: {
        backdrop: 1060,
        title: [86, 312, 904, 204],
        card: [90, 760, 900, 690],
        inset: 64,
        stars: 72,
        quote: 72,
        avatar: 132,
        name: 48,
        action: [90, 1518, 900, 40],
    },
};

function review(page, format) {
    const layout = reviewLayouts[format];
    const draw = page('Reseña');
    const { inset, stars, avatar } = layout;
    const [x, y, width, height] = layout.card;
    const left = x + inset;
    const authorMiddle = y + height - inset - avatar / 2;
    draw.rect('Fondo del testimonio', [0, 0, 1080, layout.backdrop], pop);
    draw.rect('Tarjeta del testimonio', layout.card, card, { radius: 36, shadow: lift });
    for (let i = 0; i < 5; i++) {
        draw.path(
            'Estrella de valoración',
            [left + i * (stars + 14), y + inset, stars, stars],
            starPath(5, 0.47, stars),
            figure(accent, card),
        );
    }
    draw.ellipse('Avatar', [left, authorMiddle - avatar / 2, avatar, avatar], accent);
    const initials = Math.round(avatar * 0.32);
    draw.text('Iniciales', 'MC', [left + 6, centeredTop(authorMiddle, initials), avatar - 12, initials], {
        ...display,
        ...centered,
        surface: accent,
    });
    const nameX = left + avatar + 28;
    draw.text(
        'Firma',
        'Mara Cruz',
        [nameX, centeredTop(authorMiddle, layout.name), x + width - inset - nameX, layout.name],
        {
            ...display,
            surface: card,
        },
    );
    if (format === 'story') draw.text('Antetítulo', 'TESTIMONIO', [90, 254, 900, 40], { ...caps, surface: pop });
    draw.text('Titular', 'Volvería\nya', layout.title, {
        ...display,
        surface: pop,
        lineHeight: 0.86,
        charSpacing: -40,
    });
    draw.text(
        'Apoyo',
        '«Me atendieron\ncon calma. Todo\nquedó claro.»',
        [left, y + inset + stars + 24, width - inset * 2, layout.quote],
        {
            fontStyle: 'italic',
            surface: card,
            lineHeight: 1.08,
        },
    );
    draw.text('Llamada a la acción', 'LEE MÁS RESEÑAS', layout.action, { ...caps, color: accent });
}

const covers = {
    square: {
        label: [84, 86, 912, 32],
        title: [80, 128, 916, 174],
        support: [84, 506, 912, 44],
        photo: [0, 584, 1080, 316],
        crop: [0, 130, 768],
        bar: [0, 900, 1080, 180],
        middle: 980,
        actionSize: 32,
    },
    feed: {
        label: [84, 92, 912, 33],
        title: [80, 136, 916, 214],
        support: [84, 600, 912, 48],
        photo: [0, 690, 1080, 480],
        crop: [0, 60, 768],
        bar: [0, 1170, 1080, 180],
        middle: 1248,
        actionSize: 35,
    },
    story: {
        label: [90, 254, 900, 40],
        title: [86, 308, 904, 222],
        support: [90, 784, 900, 58],
        photo: [0, 890, 1080, 590],
        crop: [0, 60, 768],
        bar: [0, 1480, 1080, 440],
        middle: 1545,
        actionSize: 40,
    },
};
// El carrusel reserva 90 px a la derecha para la página siguiente.
covers.carousel = {
    ...covers.feed,
    label: [90, 92, 900, 33],
    title: [86, 136, 904, 214],
    support: [90, 600, 900, 48],
};

function educationCover(page, format) {
    const layout = covers[format];
    const draw = page('Portada');
    const { middle } = layout;
    const [margin] = layout.label;
    const steps = format === 'carousel' || format === 'story';
    draw.photo('Foto de la guía', 'desk-before', layout.photo, layout.crop);
    draw.rect('Barra de avance', layout.bar, accent);
    arrow(draw, [960 - margin, middle - 24, 120, 48], figure(paper, accent));
    if (steps) draw.text('Progreso', 'GUÍA / 1 DE 3', layout.label, caps);
    else draw.text('Antetítulo', 'GUÍA DE FOTOGRAFÍA', layout.label, caps);
    draw.text('Titular', 'Cuida\ntu luz', layout.title, { ...display, lineHeight: 0.88, charSpacing: -40 });
    draw.text('Apoyo', 'Fotos más claras en casa.', layout.support);
    const action = { carousel: 'DESLIZA PARA SEGUIR', story: 'TOCA PARA SEGUIR' }[format] ?? 'GUARDA LA IDEA';
    draw.text('Llamada a la acción', action, [margin, centeredTop(middle, layout.actionSize), 740, layout.actionSize], {
        ...caps,
        surface: accent,
        color: paper,
    });
}

function educationProgress(draw, story, done, text, surface) {
    const y = story ? 254 : 92;
    const ruleY = y + 72;
    const margin = 90;
    const width = 1080 - margin * 2;
    draw.rect('Línea de progreso', [margin, ruleY, width, 8], surface === ink ? paper : ink, {
        opacity: 0.25,
        radius: 4,
    });
    draw.rect('Progreso completado', [margin, ruleY, width * done, 8], figure(accent, surface), { radius: 4 });
    draw.text('Progreso', text, [margin, y, width, story ? 40 : 36], {
        ...caps,
        surface,
        color: surface === ink ? paper : ink,
    });
}

function educationStep(page, story) {
    const draw = page('Interior');
    const margin = 90;
    const width = 1080 - margin * 2;
    educationProgress(draw, story, 2 / 3, '02 / 03', paper);
    draw.text('Titular', 'Usa la\nventana', [margin - 4, story ? 352 : 192, width + 4, story ? 200 : 184], {
        ...display,
        lineHeight: 0.88,
        charSpacing: -40,
    });
    const top = story ? 800 : 606;
    const photoHeight = story ? 380 : 330;
    const boxHeight = story ? 250 : 210;
    draw.photo('Foto del paso', 'desk-after', [margin, top, width, photoHeight], [0, story ? 120 : 100, 768]);
    draw.rect('Fondo del consejo', [margin, top + photoHeight, width, boxHeight], card);
    draw.rect('Marca del consejo', [margin, top + photoHeight, 14, boxHeight], figure(accent, card));
    const size = story ? 58 : 50;
    draw.text(
        'Apoyo',
        'Colócate de lado.\nGira hasta ver el relieve.',
        [margin + 56, Math.round(top + photoHeight + boxHeight / 2 - size * 1.24), width - 90, size],
        {
            surface: card,
            lineHeight: 1.12,
        },
    );
    draw.text(
        'Llamada a la acción',
        story ? 'TOCA PARA SEGUIR' : 'DESLIZA PARA SEGUIR',
        [margin, story ? 1500 : 1212, width, story ? 40 : 35],
        {
            ...caps,
            color: accent,
        },
    );
}

function educationClose(page, story) {
    const draw = page('Cierre', ink);
    const margin = 90;
    const onDark = { surface: ink, color: paper };
    educationProgress(draw, story, 1, '03 / 03', ink);
    const [x, top, width, height, notch] = story ? [650, 820, 340, 500, 120] : [670, 640, 320, 470, 112];
    draw.path(
        'Marcador de guardado',
        [x, top, width, height],
        [['M', 0, 0], ['L', width, 0], ['L', width, height], ['L', width / 2, height - notch], ['L', 0, height], ['Z']],
        figure(accent, ink),
    );
    draw.text('Titular', 'Prueba\ntu luz', [margin - 4, story ? 352 : 192, 904, story ? 216 : 208], {
        ...display,
        ...onDark,
        lineHeight: 0.88,
        charSpacing: -40,
    });
    draw.text('Apoyo', 'La próxima\nfoto es tuya.', [margin, story ? 1160 : 978, 540, story ? 64 : 56], {
        ...onDark,
        lineHeight: 1.12,
    });
    draw.text('Llamada a la acción', 'GUARDA Y COMPARTE', [margin, story ? 1500 : 1212, 900, story ? 40 : 35], {
        ...caps,
        surface: ink,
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
        description: 'Foto de producto, precio rebajado con el anterior tachado y sello de descuento.',
        palette: ['#30211e', '#e26a4b', '#ffedca', '#ad4432'],
        fonts: { display: 'Anton', text: 'Inter' },
        weight: 400,
        compose: offer,
    },
    {
        key: 'resena',
        family: 'Reseña',
        category: 'Comunidad',
        description: 'Una tarjeta de testimonio con cinco estrellas y avatar con iniciales.',
        palette: ['#25241c', '#9d4b28', '#f4e8d2', '#edbd64'],
        fonts: { display: 'DM Sans', text: 'Lora' },
        weight: 700,
        compose: review,
    },
    {
        key: 'educativo',
        family: 'Guía educativa',
        category: 'Consejos y guías',
        description: 'Una guía de fotografía con fotos reemplazables, paso, progreso y cierre para guardar.',
        palette: ['#193445', '#14687a', '#f3f4e2', '#a8d7c4'],
        fonts: { display: 'Space Grotesk', text: 'Inter' },
        weight: 700,
        compose: education,
    },
];
