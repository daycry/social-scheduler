import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import test from 'node:test';
import { STUDIO_TEMPLATES } from '../../resources/js/Studio/templates.js';

test('the contact sheet selects and validates every page of the requested template with its kit', async () => {
    const script = new URL('../../scripts/studio/template-sheet.mjs', import.meta.url);
    assert.ok(existsSync(script), 'Studio has no contact sheet generator');
    const { templateSheetDesigns } = await import(script);
    const selection = STUDIO_TEMPLATES.find((template) => template.pages > 1);
    const kit = { palette: ['#0b0f14', '#ff3d81', '#f4f1ea'] };
    const [{ template, document }] = templateSheetDesigns(selection.key, kit);
    assert.equal(template.key, selection.key);
    assert.equal(document.pages.length, selection.pages);
    assert.ok(JSON.stringify(document).includes(kit.palette[1]));
    assert.deepEqual(
        templateSheetDesigns().map((entry) => entry.template.key),
        STUDIO_TEMPLATES.map((template) => template.key),
    );
    assert.throws(() => templateSheetDesigns('no-such-template'), /plantilla/i);
});
