import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { babelParse, parse } from '@vue/compiler-sfc';
import { computed, createRenderer, defineAsyncComponent, getCurrentInstance, h, nextTick, onErrorCaptured, ref, watch } from 'vue';

const source = readFileSync(new URL('../../resources/js/Studio/composables/useEditorDialogs.js', import.meta.url), 'utf8');
const exportUrl = new URL('../../resources/js/Components/Studio/ExportDialog.vue', import.meta.url);
const exportScript = parse(readFileSync(exportUrl, 'utf8')).descriptor.scriptSetup.content;
const exportOptions = babelParse(exportScript, { sourceType: 'module' }).program.body
    .find(node => node.type === 'ExpressionStatement' && node.expression.callee?.name === 'defineOptions');
const exportName = exportOptions?.expression.arguments[0].properties.find(property => property.key.name === 'name')?.value.value;
assert.ok(exportName, 'ExportDialog declares the public name used to scope error capture');

const exportLoader = "const loadExportDialog = () => import('@/Components/Studio/ExportDialog.vue');";
assert.ok(source.includes(exportLoader), 'The harness replaces the dynamic export loader');
const chartsLoader = "const loadStudioChartsDialog = () => import('@/Components/Studio/StudioChartsDialog.vue');";
const datasetsLoader = "const loadStudioDatasetsDialog = () => import('@/Components/Studio/StudioDatasetsDialog.vue');";
const createDialogs = new Function(
    'computed', 'defineAsyncComponent', 'getCurrentInstance', 'onErrorCaptured', 'ref', 'watch',
    'loadExport', 'loadCharts', 'loadDatasets',
    source
        .replace(/^import .*?;\r?$/gm, '')
        .replace(exportLoader, 'const loadExportDialog = loadExport;')
        .replace(chartsLoader, 'const loadStudioChartsDialog = loadCharts;')
        .replace(datasetsLoader, 'const loadStudioDatasetsDialog = loadDatasets;')
        .replace('export function useEditorDialogs', 'function useEditorDialogs') + '\nreturn useEditorDialogs;',
);
const renderer = createRenderer({
    createElement: () => ({}),
    insert() {},
    remove() {},
    patchProp() {},
    setElementText() {},
    parentNode: () => null,
    nextSibling: () => null,
});

function mount(t, { loadCharts = async () => ({}), loadDatasets = async () => ({}) } = {}) {
    const error = ref('');
    const chartsOpen = ref(false);
    const datasetsOpen = ref(false);
    const panelFailure = ref(false);
    const exportFailure = ref(false);
    const exportChildFailure = ref(false);
    const failures = [];
    function failingChild(name, trigger, children = []) {
        return {
            name,
            setup() {
                watch(trigger, () => { throw new Error(name); });
                return () => h('div', children.map(child => h(child)));
            },
        };
    }
    const sidePanel = failingChild('StudioSidePanel', panelFailure);
    const exportChild = failingChild('NativeExportJobs', exportChildFailure);
    const exportDialog = failingChild(exportName, exportFailure, [exportChild]);
    let dialogs;
    const app = renderer.createApp({
        setup() {
            const useEditorDialogs = createDialogs(computed, defineAsyncComponent, getCurrentInstance, onErrorCaptured, ref, watch, async () => ({}), loadCharts, loadDatasets);
            dialogs = useEditorDialogs({
                error, isDisposed: () => false, templateSaveOpen: ref(false),
                variantsOpen: ref(false), datasetsOpen, chartsOpen,
            });
            return () => h('main', [h(sidePanel), h(exportDialog)]);
        },
    });
    app.config.errorHandler = failure => failures.push(failure.message);
    app.mount({});
    t.after(() => app.unmount());
    return { dialogs, error, failures, panelFailure, exportFailure, exportChildFailure, datasetsOpen, chartsOpen };
}

test('an unrelated editor panel error does not cancel a pending publish', async (t) => {
    const { dialogs, error, failures, panelFailure } = mount(t);
    await dialogs.publishFromEditor();
    assert.equal(dialogs.publishPending.value, true);
    panelFailure.value = true;
    await nextTick();

    assert.deepEqual(failures, ['StudioSidePanel']);
    assert.equal(dialogs.publishPending.value, true);
    assert.equal(error.value, '');

    let publishes = 0;
    dialogs.exporter.value = { publish() { publishes++; } };
    await nextTick();
    assert.equal(publishes, 1);
    assert.equal(dialogs.publishPending.value, false);
});

test('an export dialog initialization error clears the pending publish', async (t) => {
    const { dialogs, error, failures, exportFailure } = mount(t);
    await dialogs.publishFromEditor();
    exportFailure.value = true;
    await nextTick();

    assert.deepEqual(failures, [exportName]);
    assert.equal(dialogs.publishPending.value, false);
    assert.match(error.value, /No se pudo abrir la exportación/);
});

test('a rejected publish is reported after the dialog has mounted', async (t) => {
    const { dialogs, error, failures } = mount(t);
    await dialogs.publishFromEditor();
    dialogs.exporter.value = { async publish() { throw new Error('publish failure'); } };
    await nextTick();

    assert.equal(dialogs.publishPending.value, false);
    assert.match(error.value, /No se pudo iniciar la publicación/);
    assert.deepEqual(failures, []);
});


test('a descendant of the export dialog can fail while the publish is pending', async (t) => {
    const { dialogs, error, failures, exportChildFailure } = mount(t);
    await dialogs.publishFromEditor();
    exportChildFailure.value = true;
    await nextTick();

    assert.deepEqual(failures, ['NativeExportJobs']);
    assert.equal(dialogs.publishPending.value, false);
    assert.match(error.value, /No se pudo abrir la exportación/);
});

test('lazy dialog triggers keep their focus and expose visual and accessible loading feedback', () => {
    const toolbar = readFileSync(new URL('../../resources/js/Components/Studio/EditorToolbar.vue', import.meta.url), 'utf8');
    const editor = readFileSync(new URL('../../resources/js/Pages/Studio/Editor.vue', import.meta.url), 'utf8');
    for (const [source, action] of [
        [toolbar, "$emit('export')"], [toolbar, "$emit('publish')"], [toolbar, "$emit('present')"],
        ...['openCollab', 'openTemplateSave', 'openVariants', 'batchOpen = true', 'startChart', 'fontsOpen = true']
            .map(action => [editor, action]),
    ]) {
        const buttons = source.match(/<(button|PrimaryButton)\b[^]*?<\/\1\s*>/g).filter(button => button.includes(`@click="${action}"`));
        assert.ok(buttons.length > 0, action);
        for (const button of buttons) {
            assert.match(button, /:aria-busy=/, action);
            assert.match(button, /aria-busy:|Cargando|Preparando/, action);
            assert.doesNotMatch(button, /:disabled="[^"]*(?:Loading|loading|Opening|Pending)/, action);
        }
    }
});

test('switching from a table revision to charts keeps the original dialog open during the chunk load', async t => {
    const chunk = Promise.withResolvers();
    const { dialogs, datasetsOpen, chartsOpen } = mount(t, { loadCharts: () => chunk.promise });
    datasetsOpen.value = true;
    await nextTick();
    assert.equal(typeof dialogs.prepareRelatedDialog, 'function', 'the dialogs must wait for the related chunk');
    const switchDialog = () => { datasetsOpen.value = false; chartsOpen.value = true; };
    const switching = dialogs.prepareRelatedDialog('charts', switchDialog);
    assert.equal(dialogs.relatedDialogLoading.value, true);
    assert.equal(datasetsOpen.value, true);
    assert.equal(chartsOpen.value, false);

    chunk.resolve({});
    await switching;
    assert.equal(dialogs.relatedDialogLoading.value, false);
    assert.equal(datasetsOpen.value, false);
    assert.equal(chartsOpen.value, true);
});

test('closing the source dialog cancels a late related dialog switch', async t => {
    const chunk = Promise.withResolvers();
    const { dialogs, chartsOpen } = mount(t, { loadDatasets: () => chunk.promise });
    chartsOpen.value = true;
    await nextTick();
    assert.equal(typeof dialogs.prepareRelatedDialog, 'function', 'the dialogs must wait for the related chunk');
    const switching = dialogs.prepareRelatedDialog('datasets', () => assert.fail('dialog closed before the chunk arrived'));
    chartsOpen.value = false;
    chunk.resolve({});
    await switching;
    assert.equal(dialogs.relatedDialogLoading.value, false);
    assert.equal(dialogs.datasetsMounted.value, false);
});

test('the latest table revision wins while the related charts chunk is loading', async t => {
    const chunk = Promise.withResolvers();
    const { dialogs, datasetsOpen } = mount(t, { loadCharts: () => chunk.promise });
    datasetsOpen.value = true;
    await nextTick();
    const opened = [];
    const first = dialogs.prepareRelatedDialog('charts', () => opened.push(1));
    const second = dialogs.prepareRelatedDialog('charts', () => opened.push(2));

    assert.equal(dialogs.relatedDialogLoading.value, true);
    assert.deepEqual(opened, []);
    chunk.resolve({});
    await Promise.all([first, second]);

    assert.deepEqual(opened, [2]);
    assert.equal(dialogs.relatedDialogLoading.value, false);
});
