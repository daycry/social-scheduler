import assert from 'node:assert/strict';
import test from 'node:test';
import { brandPalette } from '../../resources/js/Studio/template-catalog/palette.js';
import fixtures from '../Fixtures/studio-template-palettes.json' with { type: 'json' };

for (const [name, { palette, expected, darkPaper }] of Object.entries(fixtures.cases)) {
    test(`asigna por rol la paleta de ${name}`, () => {
        const colors = Object.freeze([...palette]);
        assert.deepEqual(brandPalette(fixtures.defaults, colors, darkPaper), expected);
    });
}
