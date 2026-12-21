import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { coverPhoto } from '../../resources/js/Studio/photo-cover.js';

const cases = JSON.parse(readFileSync(new URL('../Fixtures/studio/photo-cover.json', import.meta.url), 'utf8'));

for (const { name, frame, photo, expected } of cases) {
    test(`una foto nueva cubre su marco igual que en el servidor: ${name}`, () => {
        const next = coverPhoto({ id: 'foto', x: 5, asset_id: 'antes', template_photo: 'muestra', ...frame }, { id: 'nueva', ...photo });
        for (const [key, value] of Object.entries(expected)) assert.ok(Math.abs(next[key] - value) < 1e-9, `${key}: ${next[key]} ≠ ${value}`);
        assert.equal(next.asset_id, 'nueva');
        assert.equal(next.x, 5);
        assert.equal('template_photo' in next, false);
    });
}

test('una foto sin dimensiones no se coloca', () => {
    assert.throws(() => coverPhoto({ width: 10, height: 10 }, { id: 'x', width: null, height: 5 }), /dimensiones/);
});
