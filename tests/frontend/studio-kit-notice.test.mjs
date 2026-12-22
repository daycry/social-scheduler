import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { kitNotice } from '../../resources/js/Studio/kit-notice.js';
import { fittedFontSize, textLines } from '../../resources/js/Studio/text-fit.js';
import fixture from '../Fixtures/studio/text-fit.json' with { type: 'json' };

test('el aviso distingue si el diseño cambió y qué textos conservan su fuente', () => {
    assert.equal(kitNotice({ changed: true, kept_fonts: 0 }), 'Identidad de marca aplicada.');
    assert.equal(kitNotice({ changed: false, kept_fonts: 0 }), 'La identidad de marca no cambia nada en este diseño.');
    assert.match(kitNotice({ changed: true, kept_fonts: 1 }), /Un texto conserva su fuente porque/);
    assert.match(kitNotice({ changed: true, kept_fonts: 3 }), /3 textos conservan su fuente porque/);
});

test('el editor muestra el aviso del servidor y solo recarga si hubo cambios', () => {
    const source = readFileSync('resources/js/Studio/composables/useEditorDesignOperations.js', 'utf8');
    const apply = source.slice(source.indexOf('function applyBrandKit()'), source.indexOf('function downloadLocal()'));
    assert.match(apply, /if \(result\.kit\.changed\) await acceptDesignMutation\(result\.design\);/);
    assert.match(apply, /automationMessage\.value = kitNotice\(result\.kit\);/);
});

test('el ajuste de cuerpo coincide con los casos que comprueba el servidor', () => {
    for (const { name, text, width, original, replacement, size, spacing, lines, fitted } of fixture.cases) {
        assert.equal(textLines(text, width, original, size, spacing), lines ?? Infinity, name);
        assert.equal(fittedFontSize(text, width, original, replacement, size, spacing), fitted, name);
    }
});
