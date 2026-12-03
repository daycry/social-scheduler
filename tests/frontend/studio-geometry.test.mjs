import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { Rect, Group, ActiveSelection, Canvas, LayoutManager, FixedLayout, setEnv } from 'fabric';
import { getEnv as getNodeEnv } from 'fabric/node';
import { createStudioCanvas, studioObjectToElement, elementToFabric } from '../../resources/js/Studio/canvas.js';
import { blankDocument } from '../../resources/js/Studio/document.js';

const assertMatrix = (first, second) => first.forEach((v, i) => assert.ok(Math.abs(v - second[i]) < 0.001, `matrix[${i}] ${v} != ${second[i]}`));

test('actual Fabric transform survives own document roundtrip', async () => {
    const object = new Rect({ left: 124, top: 89, width: 310, height: 180, angle: 27, scaleX: 1.3, scaleY: 0.8, skewX: 13, originX: 'left', originY: 'top', fill: '#abcdef' });
    object.studioId = 'real_rect';
    object.studioType = 'rect';
    const element = studioObjectToElement(object);
    const restored = await elementToFabric(element);
    assertMatrix(object.calcTransformMatrix(), restored.calcTransformMatrix());
    assert.equal(element.fill, '#abcdef');
});

test('multiple selection serializes absolute transforms without altering the selection', async () => {
    const one = new Rect({ left: 50, top: 90, width: 100, height: 80, angle: 12, originX: 'left', originY: 'top', fill: '#ff0000' });
    one.studioId = 'one'; one.studioType = 'rect';
    const two = new Rect({ left: 400, top: 130, width: 90, height: 150, angle: -20, originX: 'left', originY: 'top', fill: '#0000ff' });
    two.studioId = 'two'; two.studioType = 'rect';
    const selection = new ActiveSelection([one, two], { angle: 23, scaleX: 1.5, scaleY: 0.8 });
    const matrix = one.calcTransformMatrix();
    const element = studioObjectToElement(one, { absolute: true });
    const restored = await elementToFabric(element);
    assertMatrix(matrix, restored.calcTransformMatrix());
    assert.equal(one.group, selection);
});

test('nested group preserves local children geometry on save and reopen', async () => {
    const one = new Rect({ left: 30, top: 40, width: 110, height: 80, originX: 'left', originY: 'top', fill: '#ff0000' });
    one.studioId = 'nested_one'; one.studioType = 'rect';
    const two = new Rect({ left: 230, top: 100, width: 70, height: 60, originX: 'left', originY: 'top', fill: '#0000ff' });
    two.studioId = 'nested_two'; two.studioType = 'rect';
    const group = new Group([one, two], { angle: 14, scaleX: 1.2, scaleY: 0.9, originX: 'left', originY: 'top' });
    group.studioId = 'nested_group'; group.studioType = 'group';
    const before = group.getObjects().map(o => o.calcTransformMatrix());
    const restored = await elementToFabric(studioObjectToElement(group));
    restored.getObjects().forEach((object, i) => assertMatrix(before[i], object.calcTransformMatrix()));
});

test('a fixed group preserves non-centered local coordinates when only one timed child is present', async () => {
    const group = await elementToFabric({ id: 'fixed', type: 'group', x: 100, y: 80, width: 100, height: 100,
        elements: [{ id: 'red', type: 'rect', x: 0, y: 0, width: 60, height: 60, fill: '#ff0000' }] });
    const child = group.getObjects()[0];
    assert.equal(child.left, -50);
    assert.equal(child.top, -50);
    assert.ok(Math.abs(child.calcTransformMatrix()[4] - 130) < 0.001);
    assert.ok(Math.abs(child.calcTransformMatrix()[5] - 110) < 0.001);
});

test('a child at zero starts at the top-left of a group positioned at x=80', async () => {
    const group = await elementToFabric({
        id: 'group',
        type: 'group',
        x: 80,
        y: 30,
        width: 100,
        height: 60,
        elements: [{ id: 'child', type: 'rect', x: 0, y: 0, width: 20, height: 20, fill: '#ff0000' }],
    });
    const child = group.getObjects()[0];
    assert.deepEqual(child.calcTransformMatrix().slice(4), [90, 40]);
    const saved = studioObjectToElement(group).elements[0];
    assert.deepEqual([saved.x, saved.y], [0, 0]);
});

test('a Fabric group frame stroke does not shift child coordinates away from its origin', async () => {
    const group = await elementToFabric({
        id: 'group',
        type: 'group',
        x: 80,
        y: 30,
        width: 100,
        height: 60,
        strokeWidth: 4,
        elements: [{ id: 'child', type: 'rect', x: 0, y: 0, width: 20, height: 20 }],
    });
    const child = group.getObjects()[0];
    assert.deepEqual(child.calcTransformMatrix().slice(4), [90, 40]);
    assert.equal(studioObjectToElement(group).elements[0].x, 0);
});

test('the PHP migration fixtures have the same Fabric matrix for every child in both coordinate systems', async () => {
    const load = (name) =>
        JSON.parse(readFileSync(new URL(`../Fixtures/studio-${name}-group.json`, import.meta.url), 'utf8'));
    async function fromCenteredDocument(element) {
        if (element.type !== 'group') return elementToFabric(element);
        const children = await Promise.all(element.elements.map(fromCenteredDocument));
        const group = new Group(children, {
            left: element.x,
            top: element.y,
            width: element.width,
            height: element.height,
            strokeWidth: element.strokeWidth ?? 0,
            angle: element.rotation ?? 0,
            originX: 'left',
            originY: 'top',
            layoutManager: new LayoutManager(new FixedLayout()),
        });
        children.forEach((child, index) => {
            const { x, y } = element.elements[index];
            child.set({ left: x, top: y });
        });
        return group;
    }

    function compareChildren(legacy, migrated) {
        const oldChildren = legacy.getObjects();
        const newChildren = migrated.getObjects();
        assert.equal(newChildren.length, oldChildren.length);
        oldChildren.forEach((child, index) => {
            assertMatrix(child.calcTransformMatrix(), newChildren[index].calcTransformMatrix());
            if (child instanceof Group) compareChildren(child, newChildren[index]);
        });
    }

    const [legacy] = load('legacy').pages[0].elements;
    const [rebased] = load('rebased').pages[0].elements;
    compareChildren(await fromCenteredDocument(legacy), await elementToFabric(rebased));
});

for (const [field, value] of [
    ['width', 180],
    ['strokeWidth', 16],
]) {
    test(`updateSelection preserves child matrices after editing a transformed group ${field}`, async (t) => {
        const env = getNodeEnv();
        setEnv(env);
        // Exercise the real Canvas adapter and Fabric transforms without rasterizing in Node.
        t.mock.method(env.window.HTMLCanvasElement.prototype, 'getContext', () => ({ scale() {} }));
        t.mock.method(Canvas.prototype, 'renderAll', function () {
            this.cancelRequestedRender();
        });
        const document = blankDocument(240, 180);
        document.pages[0].elements = [
            {
                id: 'group',
                type: 'group',
                x: 80,
                y: 30,
                width: 100,
                height: 60,
                strokeWidth: 4,
                rotation: 17,
                skewX: -16,
                skewY: 13,
                scaleX: 1.3,
                scaleY: 0.8,
                flipX: true,
                elements: [{ id: 'child', type: 'rect', x: 12, y: 8, width: 20, height: 20 }],
            },
        ];
        const adapter = await createStudioCanvas(env.document.createElement('canvas'), { document });
        try {
            adapter.select(['group']);
            const [group] = adapter.exportCanvas().getObjects();
            const [child] = group.getObjects();
            const before = child.calcTransformMatrix().slice();
            await adapter.updateSelection({ [field]: value });
            assertMatrix(before, child.calcTransformMatrix());
            const [selected] = adapter.selection();
            assert.equal(selected[field], value);
            const reopened = await elementToFabric(selected);
            assertMatrix(before, reopened.getObjects()[0].calcTransformMatrix());
        } finally {
            adapter.exportCanvas().cancelRequestedRender();
            await adapter.destroy();
        }
    });
}

test('a gradient angle stays stable on nonsquare shapes through repeated saves', async () => {
    const fill = { type: 'linear', angle: 45, stops: [{ offset: 0, color: '#ffffff' }, { offset: 1, color: '#7c3aed' }] };
    let element = { id: 'wide_gradient', type: 'rect', x: 10, y: 20, width: 900, height: 100, fill, strokeWidth: 0 };
    for (let i = 0; i < 3; i++) element = studioObjectToElement(await elementToFabric(element));
    assert.ok(Math.abs(element.fill.angle - 45) < 0.001);
});
