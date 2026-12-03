import assert from 'node:assert/strict';
import test from 'node:test';
import { blankDocument, newElement, validateDocument } from '../../resources/js/Studio/document.js';
import { validateCaptionStyle } from '../../resources/js/Studio/captions.js';

test('studio document accepts only numeric weights in hundreds', () => {
    const document = blankDocument();
    const text = newElement('text');
    document.pages[0].elements = [text];
    for (const weight of [100, 200, 300, 400, 500, 600, 700, 800, 900, 400.0]) {
        text.fontWeight = weight;
        assert.equal(validateDocument(document).pages[0].elements[0].fontWeight, weight);
    }

    for (const weight of [0, 99, 150, 901, 1000, 400.5, '400', 'normal', 'bold', true, null]) {
        text.fontWeight = weight;
        assert.throws(() => validateDocument(document), /fontWeight.*100.*900/);
    }
    assert.equal(newElement('text').fontWeight, 400);
});

test('studio caption style uses the same integer weights', () => {
    assert.deepEqual(validateCaptionStyle({ fontWeight: 800 }), { fontWeight: 800 });
    assert.throws(() => validateCaptionStyle({ fontWeight: 'bold' }), /fontWeight/);
});
