import test from 'node:test';
import assert from 'node:assert/strict';
import templates from '../../resources/js/Studio/templates.generated.json' with { type: 'json' };
import { MAX_CACHED_PREVIEWS } from '../../resources/js/Studio/previews.js';

test('la caché de vistas previas guarda todas las páginas del catálogo', () => {
    assert.ok(MAX_CACHED_PREVIEWS >= templates.flatMap(({ document }) => document.pages).length);
});
