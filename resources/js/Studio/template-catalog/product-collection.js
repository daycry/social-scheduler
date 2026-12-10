import { accent, caps, display, ink, paper, white } from './composition.js';

function compose(page) {
    const cover = page('Portada fotográfica');
    cover.photo('Foto de producto', 'stoneware-cup', 0, 0, 1080);
    cover.rect('Pie de portada', [0, 836, 1080, 514], paper);
    cover.text('Colección', 'COLECCIÓN GRES', [84, 880, 900, 32], caps);
    cover.text('Titular', 'Taza Alba', [84, 952, 900, 106], display);
    cover.text('Apoyo', 'Cerámica de taller', [84, 1210, 900, 42]);

    const detail = page('Detalles');
    detail.text('Titular', 'De cerca', [84, 100, 900, 128], display);
    detail.photo('Detalle del esmalte', 'stoneware-cup', 50, 490, 480, [160, 240, 300]);
    detail.photo('Detalle del asa', 'stoneware-cup', 550, 490, 480, [462, 190, 300]);
    detail.text('Detalle izquierdo', 'Esmalte moteado', [84, 1000, 430, 42]);
    detail.text('Detalle derecho', 'Asa de gres', [560, 1000, 410, 42]);
    detail.text('Apoyo', 'Dos detalles de la misma pieza.', [84, 1160, 900, 42]);

    const offer = page('Oferta', ink);
    offer.text('Colección', 'TALLER ALBA', [84, 100, 900, 36], { ...caps, color: white });
    offer.text('Titular', 'Primera\nedición', [84, 240, 900, 140], { ...display, color: white });
    offer.rect('Oferta de lanzamiento', [0, 740, 1080, 610], accent);
    offer.text('Precio', '24 €', [84, 790, 900, 168], { ...display, surface: accent });
    offer.text('Apoyo', 'Precio de lanzamiento', [84, 1030, 900, 48], { surface: accent });
    offer.text('Llamada a la acción', 'VER LA COLECCIÓN', [84, 1190, 900, 35], { ...caps, surface: accent });
}

export const productCollection = {
    key: 'coleccion-producto',
    family: 'Colección de producto',
    category: 'Campañas',
    description: 'Carrusel de producto con portada fotográfica, dos detalles reemplazables y oferta final.',
    palette: ['#30221d', '#dda577', '#fcf6eb', '#805839'],
    fonts: { display: 'Fraunces', text: 'Inter' },
    weight: 700,
    compose,
};
