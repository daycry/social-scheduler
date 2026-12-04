import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse } from 'yaml';

test('OpenAPI publishes UUIDs for model identifiers', () => {
    const document = parse(readFileSync(new URL('../../docs/api/openapi.yaml', import.meta.url), 'utf8'));
    const nonModelFields = new Set(['external_id', 'external_post_id', 'canva_design_id', 'page_id', 'element_id']);
    const nonModelPaths = new Set([
        'paths./brands/{brand}/canva/exports.post.requestBody.content.application/json.schema.properties.design_id',
        'paths./brands/{brand}/canva/autofills.post.requestBody.content.application/json.schema.properties.brand_template_id',
        'components.schemas.CanvaJob.properties.design_id',
        'paths./brands/{brand}/ai-text.post.requestBody.content.application/json.schema.properties.cues.items.properties.id',
    ]);
    const integers = [];

    function acceptsInteger(schema, seen = new Set()) {
        if (!schema || seen.has(schema)) return false;
        seen.add(schema);
        const reference = schema.$ref?.startsWith('#/')
            ? schema.$ref
                  .slice(2)
                  .split('/')
                  .reduce((node, key) => node?.[key.replaceAll('~1', '/').replaceAll('~0', '~')], document)
            : null;
        return (
            [schema.type].flat().includes('integer') ||
            [schema.items, reference, ...['anyOf', 'oneOf', 'allOf'].flatMap((key) => schema[key] ?? [])].some(
                (child) => acceptsInteger(child, seen),
            )
        );
    }

    function check(name, schema, path) {
        if (!/^(?:id|ids|.+_ids?)$/.test(name) || nonModelFields.has(name) || nonModelPaths.has(path)) return;
        if (acceptsInteger(schema)) integers.push(path);
    }

    function visit(node, path = '') {
        if (!node || typeof node !== 'object') return;
        if (typeof node.name === 'string' && node.in && node.schema) check(node.name, node.schema, path);
        for (const [field, schema] of Object.entries(node.properties ?? {})) {
            check(field, schema, `${path}.properties.${field}`);
        }
        for (const [key, child] of Object.entries(node)) visit(child, path ? `${path}.${key}` : key);
    }

    visit(document);
    assert.deepEqual(integers, []);
});
