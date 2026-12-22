import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import { computed, effectScope, reactive, ref, watch } from 'vue';
import { useRequest } from '../../resources/js/Composables/useRequest.js';

test('restoring a version addresses its public UUID and sends the current revision for concurrency', async () => {
    const design = '01938900-0000-7000-8000-000000000001';
    const version = '01938900-0000-7000-8000-000000000002';
    const requests = [];
    const events = [];
    const restored = { id: design, revision: 4 };
    const dependencies = {
        computed,
        reactive,
        ref,
        watch,
        onMounted() {},
        useConfirm: () => () => {},
        useTabs: () => ({}),
        route: (name, params) => ({ name, params }),
        useRequest,
        requestJson: async (...args) => {
            requests.push(args);
            return { design: restored, versions: [] };
        },
    };
    const source = readFileSync(
        new URL('../../resources/js/Components/Studio/StudioCollabPanel.vue', import.meta.url),
        'utf8',
    );
    const { descriptor } = parse(source);
    const script = compileScript(descriptor, { id: 'studio-collab-panel-test' })
        .content.replace(/^import .*?;\r?$/gm, '')
        .replace('export default', 'return');
    const component = new Function(...Object.keys(dependencies), script)(...Object.values(dependencies));
    const scope = effectScope();
    try {
        const panel = scope.run(() =>
            component.setup(
                { designId: design, revision: 3, access: { is_owner: true } },
                {
                    expose() {},
                    emit: (...args) => events.push(args),
                },
            ),
        );
        await panel.restore({ id: version, revision: 1 });
        assert.deepEqual(requests[0], [
            'POST',
            { name: 'studio.versions.restore', params: { design, version } },
            { json: { revision: 3 } },
        ]);
        assert.deepEqual(events, [['restored', restored]]);
    } finally {
        scope.stop();
    }
});
