import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { Rect, util } from 'fabric';
import { validateDocument } from '../../resources/js/Studio/document.js';
import fonts from '../../resources/js/Studio/font-library.json' with { type: 'json' };
import { compileStudioTemplate, STUDIO_TEMPLATES, createFromTemplate } from '../../resources/js/Studio/templates.js';
import paletteFixtures from '../Fixtures/studio-template-palettes.json' with { type: 'json' };
import themeFixture from '../Fixtures/studio/template-themes.json' with { type: 'json' };
import { themeDigests } from '../../scripts/studio/build-template-themes.mjs';
import { applyTheme } from '../../resources/js/Studio/template-catalog/theme.js';
import { textLines } from '../../resources/js/Studio/text-fit.js';
import { textBoxBounds, textOverlaps } from './studio-template-text-geometry.mjs';

const families = [
    'Portada editorial',
    'Neón',
    'Cita',
    'El dato',
    'Lista con ritmo',
    '¿Cuál gana?',
    'Antes y después',
    'Cartel de evento',
    'Oferta',
    'Reseña',
    'Guía educativa',
    'Suizo',
];

test('el catálogo cubre las doce familias y sus variantes con claves únicas', () => {
    assert.equal(STUDIO_TEMPLATES.length, 42);
    assert.equal(new Set(STUDIO_TEMPLATES.map(({ key }) => key)).size, 42);
    for (const family of families) {
        const formats = STUDIO_TEMPLATES.filter((template) => template.family === family).map(({ format }) => format);
        for (const format of ['instagram_square', 'instagram_feed', 'instagram_story']) {
            assert.ok(formats.includes(format), `${family}/${format}`);
        }
    }
    assert.deepEqual(createFromTemplate('resultados-del-mes').pages.map(page => page.name),
        ['Portada', 'Evolución', 'Publicación destacada', 'Conclusión']);
    assert.equal(STUDIO_TEMPLATES.find(({ key }) => key === 'educativo-carrusel')?.pages, 3);
    assert.equal(STUDIO_TEMPLATES.find(({ key }) => key === 'educativo-historia')?.pages, 3);
    assert.equal(STUDIO_TEMPLATES.find(({ key }) => key === 'suizo-agenda')?.pages, 3);
    assert.equal(STUDIO_TEMPLATES.filter(({ format }) => format === 'landscape').length, 3);
});

test('Antes y después ofrece dos marcos iguales y etiquetas independientes en cada formato', () => {
    for (const format of ['cuadrado', 'feed', 'historia']) {
        const { elements } = createFromTemplate('antes-despues-' + format).pages[0];
        const photos = elements.filter(element => element.type === 'image');
        assert.deepEqual(photos.map(photo => photo.template_photo), ['desk-before', 'desk-after']);
        const [before, after] = photos.map(photo => ({
            frame: [photo.y, photo.width * photo.scaleX, photo.height * photo.scaleY], crop: [photo.cropX, photo.cropY] }));
        assert.deepEqual(before, after);
        const support = elements.find(({ name }) => name === 'Apoyo');
        assert.equal(photos[0].x, support.x, 'las fotos empiezan en el margen del texto');
        assert.ok(Math.abs(photos[1].x + after.frame[1] - (support.x + support.width)) < 0.01, 'y acaban en él');
        for (const name of ['Antes', 'Después']) {
            const label = elements.find(element => element.name === name);
            assert.equal(label.type, 'text');
            assert.equal(label.locked, false);
        }
    }
});

test('los documentos tienen capas nombradas, fuentes de biblioteca, márgenes y entrada escalonada vertical', () => {
    for (const template of STUDIO_TEMPLATES) {
        const { key, pages, width, height, safeZone, format } = template;
        const document = validateDocument(createFromTemplate(key));
        assert.deepEqual([document.width, document.height, document.pages.length], [width, height, pages], key);
        assert.notEqual(document.pages[0].id, createFromTemplate(key).pages[0].id, key);
        for (const page of document.pages) {
            const texts = page.elements.filter(({ type }) => type === 'text');
            assert.ok(
                texts.some(({ name, fontSize }) => name === 'Titular' && fontSize >= 96),
                key,
            );
            assert.ok(
                texts.some(
                    ({ name, fontSize }) => name === 'Apoyo' && fontSize >= (format === 'instagram_story' ? 44 : 40),
                ),
                key,
            );
            assert.ok(
                page.elements.every(({ name }) => name && !['Texto', 'Elemento'].includes(name)),
                key,
            );
            for (const { name, fontFamily, fontStyle, fontWeight, x, y, width: boxWidth, height: boxHeight } of texts) {
                const font = fonts.find(({ family }) => family === fontFamily);
                assert.ok(
                    font?.files[fontStyle] && fontWeight >= font.weights[0] && fontWeight <= font.weights.at(-1),
                    `${key}/${name}: ${fontFamily} ${fontWeight} ${fontStyle}`,
                );
                assert.ok(
                    x >= Math.max(72, safeZone.left) && x + boxWidth <= width - Math.max(72, safeZone.right),
                    `${key}/${name}: eje X`,
                );
                assert.ok(
                    y >= Math.max(72, safeZone.top) && y + boxHeight <= height - Math.max(72, safeZone.bottom),
                    `${key}/${name}: eje Y`,
                );
            }
            const motion = page.elements.filter(({ animation }) => animation);
            if (format === 'instagram_story') {
                assert.deepEqual(
                    motion.map(({ name, animation }) => [name, animation.in.delay]),
                    [
                        ['Titular', 0],
                        ['Apoyo', 0.15],
                        ['Llamada a la acción', 0.3],
                    ],
                    key,
                );
                assert.ok(
                    motion.every(
                        ({ animation }) =>
                            !animation.out && animation.in.duration >= 0.4 && animation.in.duration <= 0.7,
                    ),
                    key,
                );
            } else {
                assert.equal(motion.length, 0, key);
            }
        }
    }
});

const storyTitleMinimum = {
    'Portada editorial': 180,
    Neón: 180,
    Cita: 180,
    'El dato': 180,
    'Lista con ritmo': 180,
    '¿Cuál gana?': 180,
    'Antes y después': 180,
    'Cartel de evento': 180,
    Oferta: 176,
    'Guía educativa': 180,
    Suizo: 180,
};

const storySizeMinimums = {
    Apoyo: 54,
    Cifra: 385,
    Precio: 200,
    'Opción A': 160,
    'Opción B': 160,
    Día: 224,
    Paso: 60,
    'Paso 1': 60,
    'Paso 2': 60,
    'Paso 3': 60,
    'Insignia VS': 110,
    Firma: 46,
    'Número de paso': 120,
    Descuento: 64,
};

test('las historias respetan los tamaños mínimos por rol en cada página', () => {
    const failures = [];
    for (const { key, family, format } of STUDIO_TEMPLATES) {
        if (format !== 'instagram_story') continue;
        for (const [index, page] of createFromTemplate(key).pages.entries()) {
            for (const { name, fontSize } of page.elements.filter(({ type }) => type === 'text')) {
                const minimum =
                    name === 'Titular'
                        ? (storyTitleMinimum[family] ?? 160)
                        : family === 'Reseña' && name === 'Apoyo'
                          ? 56
                          : (storySizeMinimums[name] ?? 38);
                if (fontSize < minimum) failures.push(`${key}/${index + 1}/${name}: ${fontSize} < ${minimum}`);
            }
        }
    }
    assert.deepEqual(failures, []);
});

test('los textos de cuadrado y feed tienen al menos 32 px', () => {
    const failures = [];
    for (const { key, format } of STUDIO_TEMPLATES) {
        if (!['instagram_square', 'instagram_feed'].includes(format)) continue;
        for (const page of createFromTemplate(key).pages) {
            for (const { type, name, fontSize } of page.elements) {
                if (type === 'text' && fontSize < 32) failures.push(`${key}/${name}: ${fontSize} < 32`);
            }
        }
    }
    assert.deepEqual(failures, []);
});

test('la cifra lleva su unidad en el mismo texto y cabe en una línea', () => {
    for (const { key } of STUDIO_TEMPLATES.filter(({ family }) => family === 'El dato')) {
        const number = createFromTemplate(key).pages[0].elements.find(({ name }) => name === 'Cifra');
        assert.equal(number.text, '68 %', key);
        const font = { family: number.fontFamily, weight: number.fontWeight, style: number.fontStyle };
        assert.equal(textLines(number.text, number.width, font, number.fontSize, number.charSpacing), 1, key);
    }
});

test('dato-historia deja al menos 48 px entre el titular y la cifra', () => {
    const [{ elements }] = createFromTemplate('dato-historia').pages;
    const title = elements.find(({ name }) => name === 'Titular');
    const number = elements.find(({ name }) => name === 'Cifra');
    const gap = number.y - (title.y + title.height);
    assert.ok(gap >= 48, `Titular → Cifra: ${gap} px de separación`);
});

test('las comillas abren la cita y quedan encima del titular en cada formato', () => {
    for (const { key } of STUDIO_TEMPLATES.filter(({ family }) => family === 'Cita')) {
        const [{ elements }] = createFromTemplate(key).pages;
        const title = elements.find(({ name }) => name === 'Titular');
        const marks = elements.filter(({ name }) => name === 'Comilla de apertura');
        assert.equal(marks.length, 2, key);
        assert.ok(
            marks.every((mark) => mark.y + mark.height * mark.scaleY <= title.y),
            key,
        );
    }
});

test('el catálogo reserva dos líneas de titular sin invadir el siguiente texto', () => {
    const failures = [];
    for (const { key, allowedTextOverlaps } of STUDIO_TEMPLATES) {
        for (const [index, page] of createFromTemplate(key).pages.entries()) {
            const titleIndex = page.elements.findIndex(({ name }) => name === 'Titular');
            const title = page.elements[titleIndex];
            const minimum = title.fontSize * 1.13 * (1 + title.lineHeight);
            const label = `${key}/${index + 1}`;
            if (title.height < minimum) failures.push(`${label}: caja de titular de una línea`);

            const reservation = {
                key: String(titleIndex + 1),
                boxes: [{ left: title.x, right: title.x + title.width, top: title.y, bottom: title.y + title.height }],
            };
            for (const text of estimatedTextLayers(page.elements)) {
                if (text.key === reservation.key) continue;
                if (textOverlaps([reservation, text], allowedTextOverlaps?.[index + 1]).length) {
                    failures.push(`${label}: Titular → ${text.name}`);
                }
            }
        }
    }
    assert.deepEqual(failures, []);
});

function layerMatrix(layer, height, parentMatrix) {
    const rect = new Rect({
        left: layer.x,
        top: layer.y,
        width: layer.width,
        height,
        originX: 'left',
        originY: 'top',
        angle: layer.rotation,
        scaleX: layer.scaleX,
        scaleY: layer.scaleY,
        skewX: layer.skewX,
        skewY: layer.skewY,
        flipX: layer.flipX,
        flipY: layer.flipY,
        strokeWidth: 0,
    });
    const matrix = rect.calcTransformMatrix();
    return parentMatrix ? util.multiplyTransformMatrices(parentMatrix, matrix) : matrix;
}

function estimatedTextBoxes(layer, parentMatrix) {
    const { width, fontSize, lineHeight, charSpacing, textAlign } = layer;
    const lines = layer.text.split('\n');
    const lineBoxHeight = fontSize * 1.13;
    const advance = lineBoxHeight * lineHeight;
    const height = lineBoxHeight + (lines.length - 1) * advance;
    const matrix = layerMatrix(layer, height, parentMatrix);
    return lines.flatMap((line, index) => {
        if (!line.trim()) return [];
        const chars = [...line.normalize('NFD').replace(/\p{Mark}/gu, '')];
        // Approximate glyph advances in em for the browser-free check.
        const em = chars.reduce((total, char) => {
            if (/[MWm@%]/.test(char)) return total + 0.9;
            if (/[ilI.,:! '′]/.test(char)) return total + 0.29;
            return total + 0.62;
        }, 0);
        const estimatedWidth = (em + ((chars.length - 1) * charSpacing) / 1000) * fontSize;
        const lineWidth = textAlign === 'justify' && /[ \t]/.test(line) ? width : Math.min(width, estimatedWidth);
        const inset = textAlign === 'right' ? width - lineWidth : textAlign === 'center' ? (width - lineWidth) / 2 : 0;
        return [textBoxBounds(inset - width / 2, index * advance - height / 2, lineWidth, lineBoxHeight, matrix)];
    });
}

function estimatedTextLayers(layers, parentMatrix, path = []) {
    return layers.flatMap((layer, index) => {
        if (!layer.visible || layer.opacity === 0) return [];
        const position = [...path, index + 1];
        if (layer.type === 'group') {
            return estimatedTextLayers(layer.elements, layerMatrix(layer, layer.height, parentMatrix), position);
        }
        if (layer.type !== 'text') return [];
        return [{ key: position.join('.'), name: layer.name, boxes: estimatedTextBoxes(layer, parentMatrix) }];
    });
}

test('las cajas de texto estimadas no se solapan en ninguna página del catálogo', () => {
    const failures = [];
    for (const { key, allowedTextOverlaps } of STUDIO_TEMPLATES) {
        for (const [index, page] of createFromTemplate(key).pages.entries()) {
            const texts = estimatedTextLayers(page.elements);
            for (const [first, second] of textOverlaps(texts, allowedTextOverlaps?.[index + 1])) {
                failures.push(`${key}/${index + 1}: ${first.name} ↔ ${second.name}`);
            }
        }
    }
    assert.deepEqual(failures, []);
});

test('solo se permite el par de capas superpuestas declarado para la página', () => {
    const box = (left, top, right, bottom) => ({ left, top, right, bottom });
    const texts = [
        { key: '1', boxes: [box(0, 0, 50, 20), box(0, 25, 30, 45)] },
        { key: '2', boxes: [box(0, 35, 40, 55)] },
        { key: '3', boxes: [box(30, 30, 50, 60)] },
        { key: '4', boxes: [box(0, 20, 20, 25)] },
    ];
    const overlaps = (allowedPairs) => textOverlaps(texts, allowedPairs).map((pair) => pair.map(({ key }) => key));
    assert.deepEqual(overlaps(), [
        ['1', '2'],
        ['2', '3'],
    ]);
    assert.deepEqual(overlaps([['2', '1']]), [['2', '3']]);
});

test('el trazo de la oferta se superpone al precio anterior y el sello admite el descuento ampliado', () => {
    for (const { key, format } of STUDIO_TEMPLATES.filter(({ family }) => family === 'Oferta')) {
        const { elements } = createFromTemplate(key).pages[0];
        const oldPrice = elements.findIndex(({ name }) => name === 'Precio anterior');
        const strike = elements.findIndex(({ name }) => name === 'Tachado');
        const seal = elements.find(({ name }) => name === 'Sello de descuento');
        const discount = elements.find(({ name }) => name === 'Descuento');
        assert.ok(!elements.some(({ name }) => name === 'Etiqueta del precio anterior'), key);
        assert.ok(oldPrice >= 0 && strike > oldPrice, key);
        assert.equal(elements[strike].fill, seal.fill, key);
        const minimum = format === 'instagram_story' ? 320 : 260;
        assert.ok(seal.width >= minimum && seal.height >= minimum, key);
        assert.ok(discount.fontSize >= 64 && discount.textAlign === 'center', key);
    }
});

test('los kits adoptan los roles y mantienen 4,5:1 en la portada editorial', () => {
    for (const { palette, expected } of [paletteFixtures.cases.aipocalipsis, paletteFixtures.cases['marca clara']]) {
        const kit = { palette, fonts: ['Space Grotesk', 'DM Sans'], font_ids: [17, 18] };
        const document = createFromTemplate('editorial-cuadrado', kit);
        const [page] = document.pages;
        assert.equal(page.background, expected.paper);
        const texts = page.elements.filter(({ type }) => type === 'text');
        assert.equal(texts.find(({ name }) => name === 'Titular').fontFamily, kit.fonts[0]);
        assert.equal(texts.find(({ name }) => name === 'Apoyo').fontFamily, kit.fonts[1]);
        const luminance = (color) =>
            [0.2126, 0.7152, 0.0722].reduce((sum, weight, index) => {
                const channel = parseInt(color.slice(1 + 2 * index, 3 + 2 * index), 16) / 255;
                return sum + weight * (channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4);
            }, 0) + 0.05;
        for (const text of texts) {
            const [ink, paper] = [luminance(text.fill), luminance(page.background)];
            assert.ok(Math.max(ink, paper) / Math.min(ink, paper) >= 4.5, text.name);
            assert.equal(text.font_id, undefined);
        }
        assert.deepEqual(kit.palette, palette);
    }
});

test('la fuente de la marca encoge lo necesario y solo se descarta si no cabe', () => {
    const title = (key, kit) => createFromTemplate(key, kit).pages[0].elements.find(({ name }) => name === 'Titular');
    const original = title('suizo-cuadrado');
    const shrunk = title('suizo-cuadrado', { fonts: ['Unbounded', 'DM Sans'] });
    assert.equal(shrunk.fontFamily, 'Unbounded');
    assert.ok(shrunk.fontSize < original.fontSize && shrunk.fontSize >= original.fontSize * 0.6, String(shrunk.fontSize));

    const document = createFromTemplate('versus-historia');
    const layer = document.pages[0].elements.find(({ name }) => name === 'Opción B');
    layer.width = 330;
    assert.equal(applyTheme(document, { fonts: ['Unbounded'] }).keptFonts, 1);
    assert.deepEqual([layer.fontFamily, layer.fontSize], ['Bebas Neue', layer.theme.font.size]);
});

test('los titulares usan la fuente de la marca en casi todo el catálogo', () => {
    const { kits } = themeFixture;
    for (const family of ['Inter', 'Montserrat', 'Unbounded', 'Caveat', 'Space Grotesk']) {
        const kept = STUDIO_TEMPLATES.filter(({ key }) =>
            createFromTemplate(key, { ...kits.claro, fonts: [family] }).pages[0].elements
                .some(({ name, fontFamily }) => name === 'Titular' && fontFamily !== family));
        assert.deepEqual(kept.map(({ key }) => key), [], family);
    }
});

test('reaplicar un kit deja el documento como si se hubiera creado con él', () => {
    for (const { key } of STUDIO_TEMPLATES) {
        const template = compileStudioTemplate(key).document;
        for (const [from, to] of [['aipocalipsis', 'claro'], ['claro', 'verde y crema'], ['sin kit', 'azul marino']]) {
            const { kits, private_fonts: privateFonts } = themeFixture;
            const direct = applyTheme(structuredClone(template), kits[to], privateFonts).document;
            const previous = applyTheme(structuredClone(template), kits[from], privateFonts).document;
            assert.deepEqual(applyTheme(previous, kits[to], privateFonts).document, direct, `${key}: ${from} → ${to}`);
        }
    }
});

test('un color o una fuente elegidos a mano no vuelven al tema', () => {
    const document = createFromTemplate('editorial-cuadrado');
    const title = document.pages[0].elements.find(({ name }) => name === 'Titular');
    const support = document.pages[0].elements.find(({ name }) => name === 'Apoyo');
    title.fill = '#123456';
    title.fontFamily = 'Caveat';
    applyTheme(document, themeFixture.kits.claro);
    assert.deepEqual([title.fill, title.fontFamily], ['#123456', 'Caveat']);
    assert.equal(support.fontFamily, 'Inter');
    assert.equal(document.pages[0].background, '#ffffff');
});

test('el grosor elegido a mano se conserva al reaplicar el tema', () => {
    const kit = { palette: ['#ffffff', '#2563eb', '#111111'], fonts: ['Montserrat', 'DM Sans'] };
    const document = createFromTemplate('dato-cuadrado', kit);
    const number = document.pages[0].elements.find(({ name }) => name === 'Cifra');
    assert.equal(number.fontWeight, 800);
    number.fontWeight = 400;
    for (let pass = 0; pass < 2; pass++) {
        applyTheme(document, kit);
        assert.equal(number.fontWeight, 400);
    }
});

test('un tema vacío no se conserva aunque llegue como lista', () => {
    for (const empty of [{}, []]) {
        const document = createFromTemplate('editorial-cuadrado');
        document.pages[0].theme = empty;
        document.pages[0].elements[0].theme = empty;
        const [page] = validateDocument(document).pages;
        assert.deepEqual([Object.hasOwn(page, 'theme'), Object.hasOwn(page.elements[0], 'theme')], [false, false]);
    }
    const document = createFromTemplate('editorial-cuadrado');
    document.pages[0].theme = ['ink'];
    assert.throws(() => validateDocument(document), /theme/);
});

test('el editor y el servidor comparten los resultados de cada plantilla con cada kit', () => {
    // Tras cambiar una plantilla o una regla del tema: node scripts/studio/build-template-themes.mjs
    assert.deepEqual(themeDigests(themeFixture), themeFixture.digests);
});

const fontRoles = JSON.parse(
    readFileSync(new URL('../Fixtures/studio/template-font-roles.json', import.meta.url), 'utf8'),
);
for (const { name, template, fonts, expected } of fontRoles.cases) {
    test(`template font roles: ${name}`, () => {
        const kit = fonts ? { palette: fontRoles.kit.palette, fonts } : fontRoles.kit;
        const [{ elements }] = createFromTemplate(template, kit, fontRoles.privateFonts).pages;
        for (const [layer, style] of Object.entries(expected)) {
            const { fontFamily, fontWeight, font_id } = elements.find(({ name }) => name === layer);
            assert.deepEqual([fontFamily, fontWeight], style, layer);
            assert.equal(font_id, undefined, layer);
        }
    });
}

test('dato-historia reserva espacio entre la barra y los tres textos inferiores', () => {
    const [{ elements }] = createFromTemplate('dato-historia').pages;
    const [bar, support, source, action] = [
        'Fondo del indicador',
        'Apoyo',
        'Fuente del dato',
        'Llamada a la acción',
    ].map((layer) => elements.find(({ name }) => name === layer));
    const gap = (upper, lower) => lower.y - upper.y - upper.height;
    assert.ok(gap(bar, support) >= 40, `Barra → Apoyo: ${gap(bar, support)} px`);
    assert.ok(gap(support, source) >= 20, `Apoyo → Fuente: ${gap(support, source)} px`);
    assert.ok(gap(source, action) >= 20, `Fuente → Llamada: ${gap(source, action)} px`);
    assert.ok(action.y + action.height <= 1580);
});

test('el JSON publicado coincide byte a byte con la compilación del catálogo', async () => {
    const output = new URL('../../resources/js/Studio/templates.generated.json', import.meta.url);
    // A missing artifact and a stale artifact both fail the same published contract.
    let published;
    try {
        published = readFileSync(output, 'utf8');
    } catch (error) {
        if (error.code !== 'ENOENT') throw error;
    }
    assert.ok(published, 'falta el catálogo compilado');
    const { serializeStudioTemplates } = await import('../../scripts/studio/build-templates.mjs');
    assert.equal(published, serializeStudioTemplates());
    assert.deepEqual(
        JSON.parse(published).map(({ key }) => key),
        STUDIO_TEMPLATES.map(({ key }) => key),
    );
    const compiled = compileStudioTemplate('educativo-historia');
    assert.equal(compiled.document.schema_version, 2);
    assert.equal(compiled.document.pages.length, 3);
});
