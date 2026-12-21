import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { effectScope, ref } from 'vue';
import { blankDocument } from '../../resources/js/Studio/document.js';
import { nextSave } from '../../resources/js/Studio/save-chain.js';
import { useStudioSave } from '../../resources/js/Studio/composables/useStudioSave.js';

// Decides what to send once a save has finished: pending edits keep the origin of the save that asked for them,
// and an explicit save requested while an autosave was in flight must still produce its own checkpoint (A-07).
test('pending edits are re-sent with the origin of the requested save', () => {
    assert.deepEqual(nextSave({ requested: true, inflight: true, dirty: true }), { send: true, autosave: true, force: false });
    assert.deepEqual(nextSave({ requested: false, inflight: false, dirty: true }), { send: true, autosave: false, force: false });
    assert.deepEqual(nextSave({ requested: false, inflight: true, dirty: true }), { send: true, autosave: false, force: false });
});

test('an explicit save that waited for an autosave sends its own checkpoint even without changes', () => {
    assert.deepEqual(nextSave({ requested: false, inflight: true, dirty: false }), { send: true, autosave: false, force: true });
});

test('nothing is sent when there is nothing new to persist', () => {
    assert.equal(nextSave({ requested: true, inflight: true, dirty: false }).send, false);
    assert.equal(nextSave({ requested: false, inflight: false, dirty: false }).send, false);
});

test('guardar no envía la condición de plantilla: solo cambia con su propia acción', async () => {
    const payloads = [];
    const design = { revision: 3, is_template: true };
    const { saveNow } = effectScope().run(() => useStudioSave({
        initialDesign: design, snapshot: () => ({ document: blankDocument(), name: 'Tarifa', kit_revision: 3 }),
        notesError: ref(''), error: ref(''), isActive: () => true, operationBlocked: () => false, beforeExport() {}, closeExport() {},
        persist: async (payload) => { payloads.push(payload); return { design }; },
    }));
    assert.equal(await saveNow(false, true), true);
    assert.deepEqual(Object.keys(payloads[0]).sort(), ['autosave', 'document', 'kit_revision', 'name', 'revision']);
});

test('the editor uses the save composable, which preserves both save origins', () => {
    const editor = readFileSync(new URL('../../resources/js/Pages/Studio/Editor.vue', import.meta.url), 'utf8');
    const saves = readFileSync(new URL('../../resources/js/Studio/composables/useStudioSave.js', import.meta.url), 'utf8');
    assert.match(editor, /useStudioSave\(\{/);
    assert.match(saves, /from '..\/save-chain\.js'/);
    assert.equal((saves.match(/nextSave\(/g) ?? []).length, 2);
    assert.match(saves, /pendingAutosave = autosave === true/);
});
