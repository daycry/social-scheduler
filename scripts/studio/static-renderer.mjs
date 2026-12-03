import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { libraryFontFiles } from './library-font-files.mjs';
import { STUDIO_RENDER_ORIGIN as origin } from './render-input.mjs';

const project = fileURLToPath(new URL('../../', import.meta.url));
const html =
    "<!doctype html><html><head><meta charset=\"utf-8\"><meta http-equiv=\"Content-Security-Policy\" content=\"default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' data: blob:; connect-src 'self'; font-src data:\"></head><body></body></html>";

export async function openStudioRenderer(resources = new Map()) {
    const fonts = await libraryFontFiles();
    const fontUrls = Object.fromEntries(fonts.map(({ name }) => [name, `${origin}/font-library/${name}`]));
    const fontRoutes = new Map(
        fonts.map(({ name, file, mime }) => [fontUrls[name], { path: file, contentType: mime }]),
    );
    const browser = await chromium.launch({
        headless: true,
        ...(process.env.STUDIO_CHROMIUM_PATH ? { executablePath: process.env.STUDIO_CHROMIUM_PATH } : {}),
    });
    try {
        const context = await browser.newContext({
            viewport: { width: 1280, height: 800 },
            acceptDownloads: false,
            serviceWorkers: 'block',
        });
        // Synthetic origin. Neither the allowlisted font files nor staged resources fall through to the network.
        await context.route('**/*', (route) => {
            const request = route.request();
            if (request.method() !== 'GET') return route.abort();
            if (request.url() === `${origin}/`)
                return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
            const face = fontRoutes.get(request.url());
            if (face) return route.fulfill(face);
            const resource = resources.get(request.url());
            if (!resource) return route.abort();
            const range = request.headers().range;
            if (range) {
                const match = /^bytes=(\d+)-(\d*)$/.exec(range);
                if (!match)
                    return route.fulfill({
                        status: 416,
                        headers: { 'Content-Range': `bytes */${resource.body.length}` },
                    });
                const start = Number(match[1]),
                    end = match[2] ? Math.min(Number(match[2]), resource.body.length - 1) : resource.body.length - 1;
                if (start > end || start >= resource.body.length)
                    return route.fulfill({
                        status: 416,
                        headers: { 'Content-Range': `bytes */${resource.body.length}` },
                    });
                return route.fulfill({
                    status: 206,
                    contentType: resource.mime,
                    body: resource.body.subarray(start, end + 1),
                    headers: {
                        'Content-Range': `bytes ${start}-${end}/${resource.body.length}`,
                        'Accept-Ranges': 'bytes',
                    },
                });
            }
            return route.fulfill({
                contentType: resource.mime,
                body: resource.body,
                headers: { 'Accept-Ranges': 'bytes' },
            });
        });
        const page = await context.newPage();
        page.setDefaultTimeout(90000);
        await page.goto(`${origin}/`);
        await page.addScriptTag({ path: path.join(project, 'public/build/studio-renderer.js') });
        await page.evaluate((urls) => globalThis.configureStudioRendererFonts(urls), fontUrls);
        return {
            context,
            origin,
            fontUrls,
            close: () => browser.close(),
            async render(input) {
                let deadline;
                return Promise.race([
                    page.evaluate((data) => globalThis.renderStudioFiles(data), input),
                    new Promise((_, reject) => {
                        deadline = setTimeout(() => reject(new Error('El render superó 80 segundos.')), 80000);
                    }),
                ]).finally(() => clearTimeout(deadline));
            },
        };
    } catch (error) {
        await browser.close();
        throw error;
    }
}
