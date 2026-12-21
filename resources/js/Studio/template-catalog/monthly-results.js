import { accent, caps, card, display, figure, ink, paper } from './composition.js';

const bars = [0.42, 0.5, 0.47, 0.62, 0.78, 1];

function compose(page) {
    const cover = page('Portada');
    cover.text('Periodo', 'NOVIEMBRE 2026', [90, 92, 900, 36], caps);
    cover.rect('Filete de portada', [90, 156, 900, 6], ink);
    cover.text('Titular', 'Resultados\ndel mes', [86, 176, 904, 154], {
        ...display,
        lineHeight: 0.92,
        charSpacing: -30,
    });
    cover.rect('Franja de alcance', [0, 560, 1080, 790], accent);
    for (const [index, share] of bars.entries()) {
        const height = 300 * share;
        cover.rect('Barra · mes ' + (index + 1), [90 + index * 153.6, 940 - height, 132, height], figure(ink, accent), {
            radius: 10,
            opacity: index === bars.length - 1 ? 1 : 0.35,
        });
    }
    cover.text('Alcance', '24 800', [84, 980, 906, 200], { ...display, surface: accent, charSpacing: -30 });
    cover.text('Apoyo', 'Cuentas alcanzadas', [90, 1210, 900, 50], { surface: accent });

    const trend = page('Evolución');
    trend.text('Indicador', 'ALCANCE MENSUAL', [90, 92, 900, 36], caps);
    trend.rect('Filete de evolución', [90, 156, 900, 6], ink);
    trend.text('Cifra', '+24 %', [84, 172, 906, 260], { ...display, charSpacing: -30 });
    trend.text('Titular', 'Más alcance\nque en octubre', [86, 486, 904, 100], {
        ...display,
        lineHeight: 0.92,
        charSpacing: -20,
    });
    trend.text('Apoyo', 'Cuentas alcanzadas al mes.', [90, 724, 900, 46]);
    for (const [label, value, share, y] of [
        ['Octubre', '20 000', 20000 / 24800, 832],
        ['Noviembre', '24 800', 1, 1048],
    ]) {
        const current = share === 1;
        trend.text('Mes · ' + label, label, [90, y, 500, 48]);
        trend.text('Alcance · ' + label, value, [590, y, 400, 48], { textAlign: 'right', fontWeight: 700 });
        trend.rect('Barra · ' + label, [90, y + 72, 900 * share, 92], current ? figure(accent, paper) : ink, {
            radius: 12,
            opacity: current ? 1 : 0.35,
        });
    }

    const feature = page('Publicación destacada', ink);
    const onDark = { surface: ink, color: paper };
    feature.photo('Foto de la publicación', 'desk-after', [0, 0, 1080, 560], [0, 120, 768]);
    feature.text('Sección', 'PUBLICACIÓN DESTACADA', [90, 616, 900, 36], { ...caps, ...onDark });
    feature.text('Titular', 'Guía de\notoño', [86, 660, 904, 150], {
        ...display,
        ...onDark,
        lineHeight: 0.92,
        charSpacing: -30,
    });
    feature.rect('Ficha de publicación', [90, 1034, 900, 230], paper, { radius: 28 });
    feature.text('Guardados', '312', [130, 1064, 380, 150], { ...display, surface: paper, color: accent });
    feature.text('Apoyo', 'Veces que\nse guardó', [540, 1094, 420, 50], { surface: paper, lineHeight: 1.12 });

    const close = page('Conclusión');
    close.text('Sección', 'PRÓXIMO MES', [90, 92, 900, 36], caps);
    close.rect('Filete de cierre', [90, 156, 900, 6], ink);
    close.text('Titular', 'De la guía\na la serie', [86, 180, 904, 172], {
        ...display,
        lineHeight: 0.92,
        charSpacing: -30,
    });
    close.rect('Ficha de conclusión', [90, 620, 900, 270], card, { radius: 28 });
    close.rect('Marca de conclusión', [126, 664, 12, 182], figure(accent, card));
    close.text('Apoyo', 'La guía fue la pieza\ncon más guardados.', [172, 684, 784, 58], {
        surface: card,
        lineHeight: 1.12,
    });
    close.rect('Franja de próxima acción', [0, 990, 1080, 360], accent);
    close.text('Próxima acción', 'Publicar una guía\ncada semana.', [90, 1080, 900, 72], {
        surface: accent,
        fontWeight: 700,
        lineHeight: 1.04,
    });
}

export const monthlyResults = {
    key: 'resultados-del-mes',
    family: 'Resultados del mes',
    category: 'Datos e informes',
    description: 'Balance mensual editable con alcance, evolución, publicación destacada y próxima acción.',
    palette: ['#142c31', '#9cda6b', '#f4f3e9', '#147769'],
    fonts: { display: 'Space Grotesk', text: 'DM Sans' },
    weight: 700,
    compose,
};
