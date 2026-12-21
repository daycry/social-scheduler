import { accent, caps, display, ink, paper } from './composition.js';

const photo = 'stoneware-cup';

function compose(page) {
    const cover = page('Portada fotográfica');
    cover.photo('Foto de producto', photo, [0, 0, 1080, 800], [0, 120, 768]);
    cover.text('Colección', 'COLECCIÓN GRES', [90, 846, 900, 34], caps);
    cover.text('Titular', 'Taza\nAlba', [86, 892, 560, 168], { ...display, lineHeight: 0.86, charSpacing: -20 });
    cover.text('Apoyo', 'Cerámica\nde taller', [634, 1112, 356, 50], { textAlign: 'right', lineHeight: 1.12 });

    const detail = page('Detalles');
    detail.text('Titular', 'De\ncerca', [86, 76, 524, 194], { ...display, lineHeight: 0.86, charSpacing: -20 });
    detail.text('Apoyo', 'Dos detalles de\nla misma pieza.', [610, 372, 380, 46], {
        textAlign: 'right',
        lineHeight: 1.12,
    });
    for (const [name, crop, caption, x] of [
        ['Detalle del esmalte', [90, 260, 330], 'Esmalte moteado', 90],
        ['Detalle del asa', [430, 170, 330], 'Asa de gres', 546],
    ]) {
        detail.photo(name, photo, [x, 530, 438, 590], crop);
        detail.text('Pie · ' + name, caption, [x, 1160, 438, 46], { fontWeight: 700 });
    }

    const offer = page('Oferta');
    offer.photo('Foto de la oferta', photo, [540, 0, 540, 700], [330, 40, 438]);
    offer.text('Colección', 'TALLER ALBA', [90, 92, 420, 34], { ...caps });
    offer.text('Titular', 'Ya\naquí', [86, 150, 444, 178], {
        ...display,
        lineHeight: 0.86,
        charSpacing: -20,
    });
    offer.rect('Oferta de lanzamiento', [0, 700, 1080, 650], accent);
    offer.text('Precio', '24 €', [84, 726, 906, 290], { ...display, surface: accent, charSpacing: -20 });
    offer.text('Apoyo', 'Precio de lanzamiento', [90, 1066, 900, 50], { surface: accent });
    offer.rect('Botón', [90, 1164, 900, 98], paper, { radius: 49 });
    offer.text('Llamada a la acción', 'VER LA COLECCIÓN', [114, 1195, 852, 35], {
        ...caps,
        surface: paper,
        textAlign: 'center',
    });
}

export const productCollection = {
    key: 'coleccion-producto',
    family: 'Colección de producto',
    category: 'Promociones',
    description: 'Carrusel de producto con portada fotográfica, dos detalles reemplazables y oferta final.',
    palette: ['#30221d', '#dda577', '#fcf6eb', '#805839'],
    fonts: { display: 'Fraunces', text: 'Inter' },
    weight: 700,
    compose,
};
