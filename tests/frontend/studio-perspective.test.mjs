import test from 'node:test';
import assert from 'node:assert/strict';
import { config } from 'fabric';
import { elementToFabric } from '../../resources/js/Studio/canvas.js';
import { perspectiveMatrices } from '../../resources/js/Studio/perspective.js';

for (const entry of ['render-entry.js', 'project-render-entry.js']) {
    test(`${entry} preserves full-bleed perspective cache resolution at 1× and 2×`, async () => {
        config.restoreDefaults(['perfLimitSizeTotal', 'maxCacheSideLimit']);
        try {
            await import(`../../resources/js/Studio/${entry}`);
            const object = await elementToFabric({
                id: 'full_bleed',
                type: 'rect',
                x: 0,
                y: 0,
                width: 1080,
                height: 1920,
                perspective: { rotateX: 18, rotateY: -30 },
            });
            for (const zoom of [1, 2]) {
                object.canvas = { getZoom: () => zoom, getRetinaScaling: () => 1 };
                const requested = object._getCacheCanvasDimensions();
                const limited = object._limitCacheSize({ ...requested });
                assert.deepEqual(limited, requested);
                assert.deepEqual([requested.zoomX, requested.zoomY], [zoom, zoom]);
            }
        } finally {
            config.restoreDefaults(['perfLimitSizeTotal', 'maxCacheSideLimit']);
        }
    });
}

function project({ xx, xy, yy, wx, wy }, [x, y]) {
    const w = 1 + wx * x + wy * y;
    return [(xx * x + xy * y) / w, (yy * y) / w];
}

test('yaw makes the near edge taller and the inverse maps all four corners back to the original box', () => {
    const { forward, inverse } = perspectiveMatrices(120, 80, { rotateX: 0, rotateY: 45 });
    const corners = [
        [-60, -40],
        [60, -40],
        [60, 40],
        [-60, 40],
    ];
    const quad = corners.map((point) => project(forward, point));
    assert.ok(quad[3][1] - quad[0][1] > quad[2][1] - quad[1][1] + 8);
    for (const [index, corner] of quad.entries()) {
        assert.ok(Math.abs(corner[0]) <= 60 && Math.abs(corner[1]) <= 40 + 1e-10);
        project(inverse, corner).forEach((value, axis) => assert.ok(Math.abs(value - corners[index][axis]) < 1e-10));
    }
});

test('combined rotations preserve the center and stay invertible at the limits on a wide textbox', () => {
    const { forward, inverse } = perspectiveMatrices(400, 40, { rotateX: -60, rotateY: 60 });
    assert.ok(project(forward, [0, 0]).every((value) => value === 0));
    for (const point of [
        [-200, -20],
        [200, 20],
        [0, 10],
    ]) {
        const pixel = project(forward, point);
        assert.ok(Math.abs(pixel[0]) <= 200 + 1e-10 && Math.abs(pixel[1]) <= 20 + 1e-10);
        project(inverse, pixel).forEach((value, axis) => assert.ok(Math.abs(value - point[axis]) < 1e-10));
    }
});
