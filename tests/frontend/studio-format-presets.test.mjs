import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import test from 'node:test';

const source = path => new URL(`../../resources/js/${path}`, import.meta.url);

test('Studio keeps social and existing sizes with safe-area margins in one format catalog', () => {
    const file = source('Studio/format-presets.json');
    assert.ok(existsSync(file), 'the shared JSON catalog is missing');
    assert.equal(existsSync(source('Studio/format-presets.js')), false, 'the old catalog still exists');
    const presets = JSON.parse(readFileSync(file, 'utf8'));
    const byKey = new Map(presets.map(preset => [preset.key, preset]));
    assert.equal(byKey.size, presets.length);
    for (const [key, width, height] of [
        ['instagram_feed', 1080, 1350], ['instagram_square', 1080, 1080], ['instagram_story', 1080, 1920],
        ['instagram_reel', 1080, 1920], ['instagram_carousel', 1080, 1350], ['tiktok', 1080, 1920],
        ['youtube_short', 1080, 1920], ['youtube_thumbnail', 1280, 720], ['facebook_post', 1080, 1350],
        ['linkedin_post', 1200, 1200], ['pinterest_pin', 1000, 1500], ['x_post', 1600, 900],
        ['portrait-three-four', 1080, 1440], ['landscape', 1920, 1080], ['whiteboard', 3200, 1800], ['a4', 2480, 3508],
    ]) {
        assert.ok(byKey.has(key), key);
        const { w, h, label, safeZone: { top, bottom, left, right } } = byKey.get(key);
        assert.deepEqual([w, h], [width, height], key);
        assert.ok(label.trim(), key);
        assert.ok([top, bottom, left, right].every(value => Number.isInteger(value) && value >= 0), key);
        assert.ok(top + bottom < h && left + right < w, key);
    }
    assert.deepEqual(byKey.get('instagram_reel').safeZone, { top: 250, bottom: 340, left: 60, right: 60 });
});

test('Studio uses the same preset picker in the creation dialog and the resize panel', () => {
    const index = readFileSync(source('Pages/Studio/Index.vue'), 'utf8');
    const editor = readFileSync(source('Pages/Studio/Editor.vue'), 'utf8');
    assert.match(index, /<FormatPresetSelect\s+v-model:width="width"\s+v-model:height="height"/);
    assert.match(editor, /<FormatPresetSelect\s+v-model:width="designWidth"\s+v-model:height="designHeight"/);
});
