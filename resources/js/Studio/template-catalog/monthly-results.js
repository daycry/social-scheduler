import { accent, caps, display, ink, paper, white } from './composition.js';

function compose(page) {
    const cover = page('Portada');
    cover.text('Periodo', 'NOVIEMBRE 2026', [84, 95, 900, 38], caps);
    cover.rect('Filete de portada', [84, 174, 900, 5], ink);
    cover.text('Titular', 'Resultados\ndel mes', [84, 266, 900, 144], display);
    cover.rect('Franja de alcance', [0, 780, 1080, 570], accent);
    cover.text('Alcance', '24 800', [84, 845, 900, 152], { ...display, surface: accent });
    cover.text('Apoyo', 'Cuentas alcanzadas', [84, 1090, 900, 50], { surface: accent });

    const trend = page('Evolución');
    trend.text('Indicador', 'ALCANCE MENSUAL', [84, 95, 900, 38], caps);
    trend.text('Titular', '+24 %', [84, 200, 900, 144], display);
    trend.text('Apoyo', 'Más alcance que en octubre.', [84, 590, 900, 48]);
    for (const [label, value, width, y] of [['Octubre', '20 000', 720, 780], ['Noviembre', '24 800', 893, 1010]]) {
        trend.text('Mes · ' + label, label, [84, y, 500, 48]);
        trend.text('Alcance · ' + label, value, [610, y, 370, 48], { textAlign: 'right' });
        trend.rect('Barra · ' + label, [84, y + 90, width, 54], label === 'Octubre' ? ink : accent);
    }

    const feature = page('Publicación destacada', ink);
    feature.text('Sección', 'PUBLICACIÓN DESTACADA', [84, 95, 900, 38], { ...caps, color: white });
    feature.text('Titular', 'Guía de\notoño', [84, 240, 900, 136], { ...display, color: white });
    feature.rect('Ficha de publicación', [84, 760, 900, 440], paper);
    feature.text('Guardados', '312', [140, 800, 780, 164], { ...display, surface: paper });
    feature.text('Apoyo', 'Veces que se guardó', [140, 1050, 780, 46], { surface: paper });

    const close = page('Conclusión');
    close.text('Sección', 'PRÓXIMO MES', [84, 95, 900, 38], caps);
    close.rect('Filete de cierre', [84, 174, 900, 5], ink);
    close.text('Titular', 'De la guía\na la serie', [84, 260, 900, 118], display);
    close.rect('Marca de conclusión', [84, 765, 16, 275], accent);
    close.text('Apoyo', 'La guía fue la pieza\ncon más guardados.', [140, 790, 820, 55]);
    close.text('Próxima acción', 'Publicar una guía cada semana.', [84, 1140, 900, 43]);
}

export const monthlyResults = {
    key: 'resultados-del-mes',
    family: 'Resultados del mes',
    category: 'Informes',
    description: 'Balance mensual editable con alcance, evolución, publicación destacada y próxima acción.',
    palette: ['#142c31', '#9cda6b', '#f4f3e9', '#147769'],
    fonts: { display: 'Space Grotesk', text: 'DM Sans' },
    weight: 700,
    compose,
};
