/**
 * Homographies in the centered local plane. Rotate about X, then Y, and project
 * at twice the box diagonal. Uniformly fit the projected corners into the box.
 */
export function perspectiveMatrices(width, height, { rotateX, rotateY }) {
    const x = (rotateX * Math.PI) / 180;
    const y = (rotateY * Math.PI) / 180;
    const focal = 2 * Math.hypot(width, height);
    const sinX = Math.sin(x);
    const sinY = Math.sin(y);
    const cosY = Math.cos(y);
    const wx = sinY / focal;
    const wy = (-cosY * sinX) / focal;
    const cross = sinX * sinY;
    const cosX = Math.cos(x);
    const halfWidth = width / 2;
    const halfHeight = height / 2;
    let fit = 1;
    for (const u of [-halfWidth, halfWidth]) {
        for (const v of [-halfHeight, halfHeight]) {
            const w = 1 + wx * u + wy * v;
            fit = Math.min(
                fit,
                (halfWidth * w) / Math.abs(cosY * u + cross * v),
                (halfHeight * w) / Math.abs(cosX * v),
            );
        }
    }

    const xx = cosY * fit;
    const xy = cross * fit;
    const yy = cosX * fit;
    const invX = 1 / xx;
    const invCross = -xy / (xx * yy);
    const invY = 1 / yy;
    return {
        forward: { xx, xy, yy, wx, wy },
        inverse: { xx: invX, xy: invCross, yy: invY, wx: -wx * invX, wy: -wx * invCross - wy * invY },
    };
}

function interpolate(source, target, out, position, stride, dx, dy) {
    const a = position;
    const b = position + 4;
    const c = position + stride;
    const d = c + 4;
    // Interpolate premultiplied samples so masked and antialiased edges keep their color.
    const wa = source[a + 3] * (1 - dx) * (1 - dy);
    const wb = source[b + 3] * dx * (1 - dy);
    const wc = source[c + 3] * (1 - dx) * dy;
    const wd = source[d + 3] * dx * dy;
    const alpha = wa + wb + wc + wd;
    if (alpha === 0) return;
    for (let channel = 0; channel < 3; channel++) {
        target[out + channel] =
            (source[a + channel] * wa +
                source[b + channel] * wb +
                source[c + channel] * wc +
                source[d + channel] * wd) /
            alpha;
    }
    target[out + 3] = alpha;
}

function projectCache(ctx, cache, width, height, rotation) {
    const {
        width: pixelWidth,
        height: pixelHeight,
        zoomX,
        zoomY,
        cacheTranslationX: cx,
        cacheTranslationY: cy,
    } = cache;
    const { inverse } = perspectiveMatrices(width, height, rotation);
    const source = ctx.getImageData(0, 0, pixelWidth, pixelHeight).data;
    const warped = ctx.createImageData(pixelWidth, pixelHeight);
    const stride = pixelWidth * 4;
    const minX = Math.max(0, Math.floor(cx - (width * zoomX) / 2) - 2);
    const minY = Math.max(0, Math.floor(cy - (height * zoomY) / 2) - 2);
    const maxX = Math.min(pixelWidth, Math.ceil(cx + (width * zoomX) / 2) + 2);
    const maxY = Math.min(pixelHeight, Math.ceil(cy + (height * zoomY) / 2) + 2);
    for (let row = minY; row < maxY; row++) {
        const v = (row + 0.5 - cy) / zoomY;
        const rowDenominator = 1 + inverse.wy * v;
        const rowX = inverse.xy * v;
        const rowY = inverse.yy * v;
        for (let col = minX; col < maxX; col++) {
            const u = (col + 0.5 - cx) / zoomX;
            const w = rowDenominator + inverse.wx * u;
            if (w <= 0) continue;
            const sx = ((inverse.xx * u + rowX) * zoomX) / w + cx - 0.5;
            const sy = (rowY * zoomY) / w + cy - 0.5;
            const left = Math.floor(sx);
            const top = Math.floor(sy);
            if (left < 0 || left >= pixelWidth - 1 || top < 0 || top >= pixelHeight - 1) continue;
            interpolate(
                source,
                warped.data,
                row * stride + col * 4,
                top * stride + left * 4,
                stride,
                sx - left,
                sy - top,
            );
        }
    }
    ctx.putImageData(warped, 0, 0);
}

// Fabric has already painted fills, glyphs, filters and clipPath into its local cache.
// The projected cache goes through the normal affine transforms, opacity and shadow pipeline.
export const withStudioPerspective = (Base) =>
    class extends Base {
        hasStudioPerspective() {
            const rotation = this.studioPerspective;
            return Boolean(this.width && this.height && (rotation?.rotateX || rotation?.rotateY));
        }

        needsItsOwnCache() {
            return this.hasStudioPerspective() || super.needsItsOwnCache();
        }

        drawObject(ctx, forClipping, cache) {
            super.drawObject(ctx, forClipping, cache);
            if (!forClipping && this.hasStudioPerspective()) {
                projectCache(
                    ctx,
                    cache,
                    this.width + this.strokeWidth,
                    this.height + this.strokeWidth,
                    this.studioPerspective,
                );
            }
        }

        toSVG(reviver) {
            if (!this.hasStudioPerspective()) return super.toSVG(reviver);
            if (this.isNotVisible()) return '';

            this.renderCache();
            const cache = this._cacheCanvas;
            const x = -this.cacheTranslationX / this.zoomX;
            const y = -this.cacheTranslationY / this.zoomY;
            const width = cache.width / this.zoomX;
            const height = cache.height / this.zoomY;
            const image = `<image x="${x}" y="${y}" width="${width}" height="${height}" preserveAspectRatio="none" xlink:href="${cache.toDataURL('image/png')}" />`;
            const svg = `<g ${this.getSvgTransform()} style="opacity: ${this.opacity}; ${this.getSvgFilter()}">${this.shadow?.toSVG(this) ?? ''}${image}</g>`;
            return reviver ? reviver(svg) : svg;
        }
    };
