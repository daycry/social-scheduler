import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { compileScript, parse } from '@vue/compiler-sfc';
import { studioIndexProps } from '../../resources/js/Pages/Studio/index-props.js';

// A template identifier the script never declares compiles to `_ctx.name` and is silently undefined at runtime (the template
// previews lost their brand fonts that way). Props come from an imported object, so the compiler cannot resolve them either.
test('Studio index template only reads declared props, script bindings or the route helper', () => {
    const file = new URL('../../resources/js/Pages/Studio/Index.vue', import.meta.url);
    const { descriptor } = parse(readFileSync(file, 'utf8'), { filename: 'Index.vue' });
    const { content } = compileScript(descriptor, { id: 'studio-index', inlineTemplate: true });
    const unresolved = [...new Set([...content.matchAll(/_ctx\.([\w$]+)/g)].map(match => match[1]))];
    const allowed = new Set([...Object.keys(studioIndexProps), 'route']);
    assert.deepEqual(unresolved.filter(name => !allowed.has(name)), []);
});
