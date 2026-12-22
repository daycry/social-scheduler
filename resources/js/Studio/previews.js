import { STUDIO_TEMPLATES, createFromTemplate } from './templates.js';
import { usedStudioFonts } from './fonts.js';

/** Todas las páginas del catálogo: cambiar de formato o de página no vuelve a dibujar lo ya visto. */
export const MAX_CACHED_PREVIEWS = STUDIO_TEMPLATES.reduce((total, { pages }) => total + pages, 0);
const PREVIEW_SIZE = 720;
const cache = new Map();
const waiting = [];
let active = 0;
const drain = () => {
    while (active < 2 && waiting.length) {
        const { work, resolve, reject } = waiting.shift();
        active++;
        work()
            .then(resolve, reject)
            .finally(() => {
                active--;
                drain();
            });
    }
};

/** Real document thumbnails, with two temporary canvases at most. */
const render = (document, page, assets, options) =>
    new Promise((resolve, reject) => {
        waiting.push({
            resolve,
            reject,
            work: async () => {
                const [{ exportPage }] = await Promise.all([
                    import('./exports.js'),
                    import('./font-library-assets.js'),
                ]);
                return exportPage(document, page.id, assets, {
                    ...options,
                    format: 'webp',
                    scale: Math.min(4, PREVIEW_SIZE / Math.max(document.width, document.height)),
                    quality: 0.85,
                });
            },
        });
        drain();
    });

/** Primera página de un documento con los recursos que ha enviado el servidor. */
export function documentPreview(document, { assets = [], fonts = [], chartResources = null } = {}) {
    const [page] = document.pages;
    return render(document, page, assets, { fonts: usedStudioFonts(page.elements, fonts), chartResources });
}

export async function templatePreview(key, kit = {}, fonts = [], pageIndex = 0) {
    const styles = { palette: kit?.palette ?? [], fonts: kit?.fonts ?? [] };
    const document = createFromTemplate(key, styles, fonts);
    const page = document.pages[pageIndex];
    const fontResources = usedStudioFonts(page.elements, fonts);
    const identity = JSON.stringify([
        key,
        pageIndex,
        styles,
        fontResources.map((font) => [font.id, font.brand_id, font.sha256, font.weight, font.style, font.archived_at]),
    ]);
    if (cache.has(identity)) return cache.get(identity);
    const pending = render(document, page, [], { fonts: fontResources });
    cache.set(identity, pending);
    pending.catch(() => cache.delete(identity));
    if (cache.size > MAX_CACHED_PREVIEWS) cache.delete(cache.keys().next().value);
    return pending;
}
