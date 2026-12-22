import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { compileScript, parse } from '@vue/compiler-sfc';
import { renderToString } from '@vue/server-renderer';
import * as Vue from 'vue';
import { useRequest } from '../../resources/js/Composables/useRequest.js';
import { focusEditedBlock } from '../../resources/js/lib/form-errors.js';

const source = readFileSync(new URL('../../resources/js/Pages/Brands/BrandIdentityPanel.vue', import.meta.url), 'utf8');
function component(inlineTemplate, save) {
    const script = compileScript(parse(source).descriptor, { id: 'brand-identity', inlineTemplate })
        .content.replace(
            /^import \{([^}]+)\} from ['"]vue['"];?\r?$/gm,
            (_, names) => 'const {' + names.replace(/\bas\b/g, ':') + '} = vue;',
        )
        .replace(/^import .*?;\r?$/gm, '')
        .replace('export default', 'return');
    const stub = () => null;
    return new Function(
        'vue',
        'FlashBanner',
        'StudioFontsDialog',
        'BrandImagePicker',
        'BrandWatermarkPreview',
        'DEFAULT_BRAND_PALETTE',
        'requestJson',
        'useRequest',
        'route',
        'focusEditedBlock',
        script,
    )(Vue, stub, stub, stub, stub, [], save, useRequest, () => '/brand-kit', focusEditedBlock);
}
const assets = ['foto', 'segundo', 'primero'].map((id) => ({
    id,
    name: id + '.png',
    preview_url: '/' + id,
    kind: 'image',
    mime: 'image/png',
    size: 10,
    width: 1,
    height: 1,
}));

function propsFor(logos, maxLogos) {
    return {
        brand: { id: 'marca' },
        kit: { logos, palette: [] },
        fonts: [],
        assets,
        maxLogos,
        imageUploadMimes: ['image/png'],
        watermarkLimits: { mimes: ['image/png'], max_pixels: 10, max_bytes: 100 },
    };
}
async function logoSection(logos, maxLogos = 30) {
    const html = await renderToString(Vue.createSSRApp(component(true), propsFor(logos, maxLogos)));
    return html.match(/<fieldset[^>]*aria-label="Logotipos de marca"[^>]*>(.*?)<\/fieldset>/s)[1];
}

test('el kit vacío no presenta los archivos de Recursos como logotipos', async () => {
    const section = await logoSection([]);
    assert.doesNotMatch(section, /foto\.png/);
    assert.match(section, /Aún no hay logotipos\. Sube una imagen o elígela de Recursos\./);
    assert.match(section, /0\/30 logotipos/);
});

test('la región de anuncios ya existe cuando el kit está vacío', async () => {
    assert.match(await logoSection([]), /role="status"/);
});

test('las filas siguen el orden del kit y numeran sus posiciones', async () => {
    const section = await logoSection(['primero', 'segundo']);
    const rows = [...section.matchAll(/<li\b[^>]*>(.*?)<\/li>/gs)].map((match) => match[1]);
    assert.equal(rows.length, 2);
    for (const [i, name] of ['primero', 'segundo'].entries()) {
        assert.ok(rows[i].includes(name + '.png'));
        assert.ok(rows[i].includes('Posición ' + (i + 1)));
    }
});

test('el kit lleno explica cómo añadir otra imagen', async () => {
    assert.match(await logoSection(['primero', 'segundo'], 2), /Quita un logotipo para añadir otro/);
});

test('añadir, mover y quitar solo cambia el borrador hasta guardar', async () => {
    const writes = [];
    const panel = component(false, async (_method, _url, { json }) => { writes.push(json); });
    const state = panel.setup(propsFor([], 2), { expose() {} });
    const [photo, second, first] = assets;
    state.selectImage(first, false);
    state.selectImage(second, true);
    state.watermark.value.enabled = true;
    state.selectImage(first, false);
    state.selectImage(photo, true);
    assert.deepEqual(state.logoIds.value, [first.id, second.id]);
    assert.equal(state.watermark.value.logo_id, second.id);
    state.moveLogo(1, -1);
    assert.deepEqual(state.logoIds.value, [second.id, first.id]);
    state.removeLogo(0);
    state.selectImage(photo, false);
    assert.deepEqual(writes, []);
    await state.saveKit();
    assert.equal(writes.length, 1);
    assert.deepEqual(writes[0].logos, [first.id, photo.id]);
    assert.equal(writes[0].watermark.logo_id, null);
    assert.equal(writes[0].watermark.enabled, false);
});

test('guardar solo un logotipo no envía los colores ni las fuentes que nadie ha elegido', async () => {
    const writes = [];
    const props = propsFor([], 30);
    props.kit = { logos: [], palette: ['#7c3aed', '#111827', '#ffffff'], fonts: ['Arial'] };
    const state = component(false, async (_method, _url, { json }) => { writes.push(json); }).setup(props, { expose() {} });
    state.selectImage(assets[0], false);
    await state.saveKit();
    assert.deepEqual(['palette', 'fonts', 'font_ids'].filter((key) => key in writes[0]), []);
    state.paletteText.value = '#0b3d91';
    await state.saveKit();
    assert.deepEqual(writes[1].palette, ['#0b3d91']);
    assert.ok(!('fonts' in writes[1]));
    state.paletteText.value = '';
    state.fontsText.value = 'Inter';
    await state.saveKit();
    assert.deepEqual([writes[2].palette, writes[2].fonts, writes[2].font_ids], [[], ['Inter'], [null]]);
});

test('quitar el último logotipo apto desactiva una marca de agua pendiente de elegir', () => {
    const state = component(false).setup(propsFor(['primero'], 30), { expose() {} });
    state.watermark.value.enabled = true;
    state.removeLogo(0);
    assert.equal(state.watermark.value.enabled, false);
});

test('activar la marca de agua conserva la elección o asigna el primer logotipo apto del kit', () => {
    const state = component(false).setup(propsFor(['sin-recurso', 'segundo', 'primero'], 30), { expose() {} });
    state.toggleWatermark(true);
    assert.equal(state.watermark.value.enabled, true);
    assert.equal(state.watermark.value.logo_id, 'segundo');
    state.toggleWatermark(false);
    state.selectImage(assets[2], true);
    state.toggleWatermark(true);
    assert.equal(state.watermark.value.logo_id, 'primero');
});

test('quitar un logotipo con la marca activa sin selección la desactiva aunque queden candidatos', () => {
    const state = component(false).setup(propsFor(['primero', 'segundo'], 30), { expose() {} });
    state.watermark.value.enabled = true;
    state.removeLogo(0);
    assert.equal(state.watermark.value.enabled, false);
    assert.equal(state.watermark.value.logo_id, null);
});

test('un logotipo histórico del kit que supera el límite se limpia y se anuncia', async () => {
    const props = propsFor(['primero', 'segundo'], 30);
    props.assets = assets.map(asset => asset.id === 'primero' ? { ...asset, size: 101 } : asset);
    props.kit.watermark = { enabled: true, logo_id: 'primero' };
    const writes = [];
    const state = component(false, async (_method, _url, { json }) => { writes.push(json); }).setup(props, { expose() {} });
    await state.saveKit();
    assert.equal(writes[0].watermark.logo_id, null);
    assert.equal(writes[0].watermark.enabled, false);
    assert.deepEqual(writes[0].logos, ['primero', 'segundo']);
    const html = await renderToString(Vue.createSSRApp(component(true), props));
    assert.match(html, /role="status"[^>]*>[^<]*logotipo[^<]*apto/i);
});

test('se puede guardar un kit histórico cuya marca de agua apunta fuera del kit', async () => {
    const writes = [];
    const props = propsFor(['primero'], 30);
    props.kit.watermark = { enabled: false, logo_id: 'ausente' };
    const state = component(false, async (_method, _url, { json }) => { writes.push(json); }).setup(props, { expose() {} });
    await state.saveKit();
    assert.equal(writes[0].watermark.logo_id, null);
});

test('el selector deja de anunciar la imagen al quitarla del kit', async () => {
    const source = readFileSync(
        new URL('../../resources/js/Pages/Brands/BrandImagePicker.vue', import.meta.url),
        'utf8',
    );
    const script = compileScript(parse(source).descriptor, { id: 'brand-image-picker' })
        .content.replace(/^import .*?;\r?$/gm, '')
        .replace('export default', 'return');
    const dependencies = {
        ...Vue,
        MediaLibraryPicker: {},
        providePickerUploads() {},
        uploadBrandImage() {},
        uploadMedia() {},
        requestJson() {},
    };
    const picker = new Function(...Object.keys(dependencies), script)(...Object.values(dependencies));
    const props = Vue.reactive({ selectedIds: [] });
    const state = picker.setup(props, {
        expose() {},
        emit: (_event, asset) => {
            props.selectedIds = [asset.id];
        },
    });
    state.choose(assets[0]);
    await Vue.nextTick();
    assert.match(state.status.value, /foto\.png/);
    props.selectedIds = [];
    await Vue.nextTick();
    assert.equal(state.status.value, '');
});
