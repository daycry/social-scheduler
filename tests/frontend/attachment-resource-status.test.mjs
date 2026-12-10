import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { renderToString } from '@vue/server-renderer';

async function renderStatus(asset) {
    const source = readFileSync(
        new URL('../../resources/js/Components/Composer/AttachmentResourceStatus.vue', import.meta.url),
        'utf8',
    );
    const { descriptor } = parse(source);
    const script = compileScript(descriptor, { id: 'resource-status', inlineTemplate: true })
        .content.replace(
            /^import \{([^}]+)\} from ['"]vue['"];?\r?$/gm,
            (_, names) => 'const {' + names.replace(/\bas\b/g, ':') + '} = vue;',
        )
        .replace(/^import .*useComposer.*;\r?$/gm, '')
        .replace('export default', 'return');
    const ctx = {
        brand: Vue.ref({ id: 1 }),
        post: Vue.ref(null),
        editable: Vue.ref(true),
        resourceLinks: { linkFor: () => null },
    };
    const component = new Function('vue', 'useComposerContext', script)(Vue, () => ctx);
    return renderToString(Vue.createSSRApp(component, { asset }));
}

test('an unresolved attachment renders without an action', async () => {
    assert.doesNotMatch(await renderStatus(undefined), /button/);
});

test('a historical attachment only offers a link if the server accepts it', async () => {
    const asset = { id: 'image', name: 'Foto', in_resources: false };
    const historical = await renderStatus({ ...asset, linkable: false });
    assert.match(historical, /Aún no está en Recursos/);
    assert.doesNotMatch(historical, /button/);
    assert.match(await renderStatus({ ...asset, linkable: true }), /Añadir a Recursos Foto/);
});
