import test from 'node:test';
import assert from 'node:assert/strict';
import { activeModule, sideItems, visibleModules } from '../../resources/js/navigation.js';

function context(name, params = {}, brand = { id: 7 }) {
    const route = (target, args) => target ? JSON.stringify([target, args]) : { params };
    return {
        brand,
        q: brand ? { brand_id: brand.id } : {},
        page: { props: {} },
        has: () => true,
        is: (...patterns) => patterns.some(pattern => pattern.endsWith('*')
            ? name.startsWith(pattern.slice(0, -1))
            : name === pattern),
        route,
    };
}

test('Estudio sigue a Planificación en la navegación', () => {
    const keys = visibleModules(context('studio.index')).map(module => module.key);
    assert.equal(keys.indexOf('studio'), keys.indexOf('planning') + 1);
});

test('cada vista de Estudio activa una sola entrada del lateral', () => {
    for (const [route, params, expected] of [
        ['studio.index', {}, 'designs'],
        ['studio.templates.index', {}, 'templates'],
        ['studio.index', { tab: 'brand' }, 'designs'],
        ['studio.designs.index', { archived: '1' }, 'archived-designs'],
        ['studio.designs.edit', { archived: '1' }, 'designs'],
        ['studio.bulk.create', { design: 7 }, 'designs'],
        ['studio.bulk.show', { run: 7 }, 'designs'],
    ]) {
        const ctx = context(route, params);
        assert.deepEqual(sideItems(activeModule(ctx), ctx).filter(item => item.active).map(item => item.key), [expected]);
    }
});

test('las entradas del lateral de Estudio no repiten icono', () => {
    const ctx = context('studio.index');
    const icons = sideItems(activeModule(ctx), ctx).map(item => item.icon);
    assert.equal(new Set(icons).size, icons.length);
});

test('Canva está bajo Estudio y requiere una marca seleccionada', () => {
    const ctx = context('canva.index', { brand: 7 });
    assert.equal(activeModule(ctx).key, 'studio');
    assert.deepEqual(sideItems(activeModule(ctx), ctx).filter(item => item.active).map(item => item.key), ['canva']);
    const withoutBrand = context('studio.index', {}, null);
    assert.equal(sideItems(activeModule(withoutBrand), withoutBrand).some(item => item.key === 'canva'), false);
});

test('Identidad de marca mantiene activo el Estudio al abrir la ficha compartida', () => {
    const identity = context('brands.show', { brand: 7, tab: 'identity' });
    assert.equal(activeModule(identity).key, 'studio');
    assert.deepEqual(sideItems(activeModule(identity), identity).filter(item => item.active).map(item => item.key), ['brand-kit']);
    assert.equal(activeModule(context('brands.show', { brand: 7 })).key, 'account');
});
