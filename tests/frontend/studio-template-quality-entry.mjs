import { renderStudioFrame } from '../../resources/js/Studio/frame-renderer.js';
import { setStudioFontLibraryUrls } from '../../resources/js/Studio/font-library.js';

const tolerance = 1; // One pixel for subpixel raster rounding.
const channels = [0.2126, 0.7152, 0.0722];
const linear = Array.from({ length: 256 }, (_, value) => {
    const channel = value / 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
});
const luminance = (pixels, offset) =>
    channels.reduce((sum, weight, channel) => {
        const alpha = pixels[offset + 3] / 255;
        const overWhite = Math.round(pixels[offset + channel] * alpha + 255 * (1 - alpha));
        return sum + weight * linear[overWhite];
    }, 0);

function textLayers(objects, elements, ancestors = [], path = []) {
    return elements.flatMap((layer, index) => {
        const object = objects.find((candidate) => candidate.studioId === layer.id);
        const position = [...path, index + 1];
        if (!object?.visible || object.opacity === 0) return [];
        if (layer.type === 'group')
            return textLayers(object.getObjects(), layer.elements, [...ancestors, object], position);
        if (layer.type === 'text' && layer.text.trim()) return [{ layer, object, ancestors, key: position.join('.') }];
        return [];
    });
}

function sample(canvas, area) {
    return canvas
        .getElement()
        .getContext('2d')
        .getImageData(...area).data;
}

function paintMask(canvas, path, target, area) {
    const changes = [];
    const change = (object, patch) => {
        changes.push([object, Object.fromEntries(Object.keys(patch).map((key) => [key, object[key]]))]);
        object.set(patch);
    };
    const background = canvas.backgroundColor;
    try {
        canvas.backgroundColor = '';
        let container = canvas;
        for (const object of path) {
            for (const sibling of container.getObjects())
                if (sibling !== object && sibling.visible) change(sibling, { visible: false });
            change(object, { opacity: 1, shadow: null });
            container = object;
        }
        change(target, { fill: '#ffffff', stroke: null, underline: false });
        canvas.renderAll();
        return sample(canvas, area);
    } finally {
        for (const [object, patch] of changes.reverse()) object.set(patch);
        canvas.backgroundColor = background;
    }
}

function inspectText(canvas, raster, { width, height, safeZone }, { layer, object, ancestors, key }) {
    const failures = [];
    const report = (check, detail) => failures.push({ layer: key, check, detail: `${layer.text}: ${detail}` });
    const { left, top, width: measuredWidth, height: measuredHeight } = object.getBoundingRect();
    if (object.width > layer.width + tolerance || object.height > layer.height + tolerance) {
        report(
            'overflow',
            `Fabric mide ${object.width.toFixed(1)}×${object.height.toFixed(1)} para una caja de ${layer.width}×${layer.height}`,
        );
    }
    const [x, y] = [Math.max(0, Math.floor(left) - 4), Math.max(0, Math.floor(top) - 4)];
    const w = Math.min(width, Math.ceil(left + measuredWidth) + 4) - x;
    const h = Math.min(height, Math.ceil(top + measuredHeight) + 4) - y;
    if (w <= 0 || h <= 0) {
        report('safeZone', 'el texto queda fuera del lienzo');
        return failures;
    }
    const area = [x, y, w, h];
    const mask = paintMask(canvas, [...ancestors, object], object, area);
    object.set('visible', false);
    let backdrop;
    try {
        canvas.renderAll();
        backdrop = sample(canvas, area);
    } finally {
        object.set('visible', true);
    }
    const foreground = raster.getImageData(...area).data;
    const margin = safeZone ?? { left: 0, right: 0, top: 0, bottom: 0 };
    const minimum = object.fontSize * object.getObjectScaling().y < 48 ? 4.5 : 3;
    let outside = false,
        contrast = Infinity;
    for (let offset = 0; offset < mask.length; offset += 4) {
        const alpha = mask[offset + 3];
        if (alpha >= 128) {
            const px = x + ((offset / 4) % w),
                py = y + Math.floor(offset / 4 / w);
            outside ||=
                px < margin.left - tolerance ||
                px >= width - margin.right + tolerance ||
                py < margin.top - tolerance ||
                py >= height - margin.bottom + tolerance;
        }
        // Full-coverage glyph pixels avoid marking antialiased edges as low contrast.
        if (alpha !== 255) continue;
        const a = luminance(foreground, offset) + 0.05,
            b = luminance(backdrop, offset) + 0.05;
        contrast = Math.min(contrast, Math.max(a, b) / Math.min(a, b));
    }
    if (outside) report('safeZone', 'la tinta invade el margen del preset');
    if (!Number.isFinite(contrast)) report('contrast', 'no hay píxeles de texto completamente cubiertos');
    else if (contrast < minimum) report('contrast', `${contrast.toFixed(2)}:1 < ${minimum}:1`);
    return failures;
}

export async function inspect({ document, pageId, safeZone, fontUrls, png }) {
    setStudioFontLibraryUrls(fontUrls);
    const source = document.pages.find((page) => page.id === pageId);
    const scene = await renderStudioFrame(document, pageId, 0, [], [], { settled: true });
    try {
        const { width, height } = document;
        const raster = new OffscreenCanvas(width, height).getContext('2d', { willReadFrequently: true });
        const bytes = Uint8Array.from(atob(png), (byte) => byte.charCodeAt(0));
        const image = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
        try {
            raster.drawImage(image, 0, 0);
        } finally {
            image.close();
        }
        return textLayers(scene.canvas.getObjects(), source.elements).flatMap((layer) =>
            inspectText(scene.canvas, raster, { width, height, safeZone }, layer),
        );
    } finally {
        await scene.dispose();
    }
}
