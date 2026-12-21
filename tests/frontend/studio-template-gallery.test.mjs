import test from 'node:test';
import assert from 'node:assert/strict';
import { STUDIO_TEMPLATES } from '../../resources/js/Studio/templates.js';
import { TEMPLATE_CATEGORIES, TEMPLATE_DESIGNS, findTemplateDesigns } from '../../resources/js/Studio/template-gallery.js';

test('la galería tiene una tarjeta por diseño y no pierde ninguna plantilla', () => {
    assert.equal(TEMPLATE_DESIGNS.length, 14);
    assert.equal(new Set(TEMPLATE_DESIGNS.map(({ name }) => name)).size, 14);
    assert.deepEqual(
        TEMPLATE_DESIGNS.flatMap(({ variants }) => variants.map(({ key }) => key)).sort(),
        STUDIO_TEMPLATES.map(({ key }) => key).sort(),
    );
});

test('los formatos de un diseño se distinguen por su etiqueta y empiezan por Feed', () => {
    for (const { name, variants } of TEMPLATE_DESIGNS) {
        assert.equal(new Set(variants.map(({ label }) => label)).size, variants.length, name);
        assert.ok(variants.every(({ label }) => label), name);
        if (variants.length > 1) assert.deepEqual(variants.slice(0, 3).map(({ label }) => label), ['Feed', 'Cuadrado', 'Historia']);
    }
});

test('la búsqueda mira nombre, categoría, descripción y formato sin distinguir tildes', () => {
    const names = (filters) => findTemplateDesigns(filters).map(({ name }) => name);
    assert.deepEqual(names({ term: 'RESEÑA' }), ['Reseña']);
    assert.deepEqual(names({ term: 'tipografia pesada' }), ['Suizo']);
    assert.ok(names({ term: 'agenda' }).includes('Suizo'));
    assert.deepEqual(names({ term: 'no existe' }), []);
    assert.equal(names({}).length, 14);
});

test('la categoría agrupa varios diseños y se combina con la búsqueda', () => {
    assert.equal(TEMPLATE_CATEGORIES.length, 5);
    for (const category of TEMPLATE_CATEGORIES) {
        const found = findTemplateDesigns({ category });
        assert.ok(found.length > 1 && found.every((design) => design.category === category), category);
    }
    assert.deepEqual(findTemplateDesigns({ term: 'reseña', category: 'Promociones' }), []);
});
