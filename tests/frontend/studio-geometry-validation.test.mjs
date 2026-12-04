import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { blankDocument, newElement, validateDocument } from '../../resources/js/Studio/document.js';
import { elementToFabric, studioObjectToElement } from '../../resources/js/Studio/canvas.js';

const fixtures = JSON.parse(
    readFileSync(new URL('../Fixtures/studio-geometry-validation.json', import.meta.url), 'utf8'),
);

for (const [field, cases] of Object.entries(fixtures)) {
    for (const { case: label, type, value, error, padTo } of cases) {
        test(`${field}: ${label}`, () => {
            const document = blankDocument(64, 64);
            const element = newElement(type, { x: 0, y: 0, width: 64, height: 64 });
            if (type === 'image' || type === 'video') element.asset_id = '01938900-0000-7000-8000-000000000001';
            if (type === 'path') element.path = [['M', 0, 0], ['L', 64, 0], ['L', 0, 64], ['Z']];
            element[field] = padTo ? { ...value, d: value.d.padEnd(padTo) } : value;
            document.pages[0].elements = [element];
            if (error) {
                assert.throws(
                    () => validateDocument(document),
                    (thrown) => error.every((part) => thrown.message.includes(part)),
                );
            } else {
                const [saved] = validateDocument(document).pages[0].elements;
                if (value === null) assert.equal(Object.hasOwn(saved, field), false);
                else assert.deepEqual(saved[field], element[field]);
            }
        });
    }
}

test('a Fabric mask uses the local box origin even when the path spans only one corner', async () => {
    const mask = { type: 'path', d: 'M6 4 H20 V10 H6 Z' };
    const object = await elementToFabric(newElement('rect', { width: 64, height: 40, mask }));
    const center = object.clipPath?.getRelativeCenterPoint();
    assert.deepEqual(center && [center.x, center.y], [-19, -13]);
    assert.deepEqual(studioObjectToElement(object).mask, mask);
});

test('a zero-radius SVG arc is rendered as a straight segment', async () => {
    const mask = { type: 'path', d: 'M6 4 a0 8 0 0 1 14 0 L6 24 Z' };
    const object = await elementToFabric(newElement('rect', { width: 64, height: 40, mask }));
    assert.deepEqual(object.clipPath.path[1], ['L', 20, 4]);
});

test('a perspective descriptor survives Fabric serialization alongside both skews', async () => {
    const perspective = { rotateX: 21, rotateY: -35 };
    const object = await elementToFabric(newElement('rect', { perspective, skewX: 15, skewY: -12 }));
    const saved = studioObjectToElement(object);
    assert.deepEqual(saved.perspective, perspective);
    assert.equal(saved.skewX, 15);
    assert.equal(saved.skewY, -12);
});
