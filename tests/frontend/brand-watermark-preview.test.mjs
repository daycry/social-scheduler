import assert from 'node:assert/strict';
import test from 'node:test';
import { watermarkBox } from '../../resources/js/Studio/watermark.js';

test('la marca respeta las cinco posiciones, el margen del lado corto y el redondeo del render', () => {
    const positions = {
        'top-left': [5, 5],
        'top-right': [155, 5],
        'bottom-left': [5, 73],
        'bottom-right': [155, 73],
        center: [80, 39],
    };
    for (const [position, [x, y]] of Object.entries(positions)) {
        assert.deepEqual(watermarkBox(200, 101, 1920, 1080, { position, margin: 5, size: 20, opacity: 55 }), {
            x,
            y,
            width: 40,
            height: 23,
            opacity: 0.55,
        });
    }
});

test('limita un logotipo vertical a la altura disponible sin deformarlo', () => {
    assert.deepEqual(watermarkBox(200, 100, 10, 100, { position: 'center', margin: 10, size: 50, opacity: 100 }), {
        x: 96,
        y: 10,
        width: 8,
        height: 80,
        opacity: 1,
    });
});
