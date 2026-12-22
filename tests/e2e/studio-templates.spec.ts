import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { libraryFontFiles } from '../../scripts/studio/library-font-files.mjs';
import { cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedComposerBrand, stamp } from './helpers';

test.describe('E2E-33 · Catálogo de plantillas del Estudio', { tag: '@responsive' }, () => {
    test('hojea Resultados del mes y crea sus cuatro páginas', async ({ page }, info) => {
        const user = e2eUser(info.project.name);
        cleanComposerBrands(user.email);
        const brand = seedComposerBrand(user.email, `studio-monthly-${stamp()}-${info.project.name}`);
        try {
            await loginAs(page, user);
            await page.goto(`/studio/templates?brand_id=${brand.id}`);
            const catalog = page.getByRole('region', { name: 'Elige un diseño', exact: true });
            await catalog.getByLabel('Buscar plantillas').fill('balance mensual');
            const card = catalog.getByRole('article');
            await expect(card).toHaveCount(1);
            const create = card.getByRole('button', { name: 'Usar plantilla Resultados del mes', exact: true });
            const pager = catalog.getByRole('group', { name: 'Páginas de Resultados del mes' });
            const previous = pager.getByRole('button', { name: 'Página anterior' });
            const next = pager.getByRole('button', { name: 'Página siguiente' });
            const preview = card.locator('img');
            await expect(previous).toBeDisabled();
            const images = new Set<string>();
            for (let index = 1; index <= 4; index++) {
                if (index > 1) await next.click();
                await expect(pager).toContainText(`${index} de 4`);
                await expect(preview).toBeVisible();
                const data = await preview.evaluate(async (img: HTMLImageElement) => {
                    const bytes = await (await fetch(img.src)).arrayBuffer();
                    return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))).join(',');
                });
                images.add(data);
            }
            expect(images.size).toBe(4);
            await expect(next).toBeDisabled();
            await previous.focus();
            await page.keyboard.press('Enter');
            await expect(pager).toContainText('3 de 4');
            await expectNoOverflow(page);
            await create.click();
            await expect(page).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
            await expect(page).toHaveTitle(/Resultados del mes/);
        } finally {
            cleanComposerBrands(user.email);
        }
    });

    test('crea un diseño desde una plantilla animada, previsualiza y exporta un fotograma', async ({ page }, info) => {
        const user = e2eUser(info.project.name);
        cleanComposerBrands(user.email);
        const brand = seedComposerBrand(user.email, `studio-catalog-${stamp()}-${info.project.name}`);
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));
        try {
            await loginAs(page, user);
            await page.goto(`/studio/templates?brand_id=${brand.id}`);
            const catalog = page.getByRole('region', { name: 'Elige un diseño', exact: true });
            await expect(catalog.getByRole('article')).toHaveCount(14);
            await catalog.getByRole('button', { name: 'Portadas y presentaciones', exact: true }).click();
            await expect(catalog.getByRole('button', { name: 'Todas', exact: true })).toHaveAttribute('aria-pressed', 'false');
            await catalog.getByLabel('Buscar plantillas').fill('PORTADA DE REVISTA');
            await expect(catalog.getByRole('status')).toHaveText('1 diseño');
            const card = catalog.getByRole('article');
            await card.getByRole('button', { name: 'Historia', exact: true }).click();
            await expect(card).toContainText('1080 × 1920 · Animada');
            const image = card.locator('img');
            await image.scrollIntoViewIfNeeded();
            await expect.poll(() => image.evaluate((img) => (img as HTMLImageElement).naturalHeight)).toBe(720);
            await expectNoOverflow(page);
            await page.screenshot({ path: info.outputPath('studio-template-initial.png') });

            await card.getByRole('button', { name: 'Usar plantilla Portada editorial · Historia', exact: true }).click();
            await expect(page).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
            await expect(page).toHaveTitle(/Portada editorial · Historia/);
            const timeline = page.getByRole('region', { name: 'Línea de tiempo', exact: true });
            await expect(timeline.getByTestId('timeline-animation-in')).toHaveCount(3);
            await expect(timeline.getByTestId('timeline-animation-out')).toHaveCount(0);
            const clock = timeline.getByLabel('Tiempo de reproducción', { exact: true });
            const preview = page.getByLabel('Previsualización de la línea de tiempo', { exact: true });
            const headlinePixels = () =>
                preview.evaluate((node) => {
                    const canvas = node as HTMLCanvasElement;
                    const { width, height } = canvas;
                    // La región del titular queda entre la etiqueta y el detalle, sobre el fondo claro.
                    const data = canvas
                        .getContext('2d')!
                        .getImageData(
                            Math.floor(width * 0.08),
                            Math.floor(height * 0.245),
                            Math.floor(width * 0.78),
                            Math.floor(height * 0.24),
                        ).data;
                    let count = 0;
                    for (let i = 0; i < data.length; i += 4) {
                        if (data[i + 3] > 200 && data[i] + data[i + 1] + data[i + 2] < 500) count++;
                    }
                    return count;
                });
            await clock.fill('2');
            await clock.press('Tab');
            await expect(preview).toBeVisible();
            await expect.poll(headlinePixels).toBeGreaterThan(50);
            const visiblePixels = await headlinePixels();
            await clock.fill('0');
            await clock.press('Tab');
            await expect.poll(headlinePixels).toBeLessThan(visiblePixels / 2);
            await clock.fill('2');
            await clock.press('Tab');
            await expect.poll(headlinePixels).toBeGreaterThan(visiblePixels / 2);
            await expectNoOverflow(page);
            await page.screenshot({ path: info.outputPath('studio-template-preview.png') });

            await page.getByRole('button', { name: 'Exportar', exact: true }).click();
            const exporter = page.getByLabel('Exportar diseño', { exact: true });
            await exporter.getByLabel('Formato', { exact: true }).selectOption('png');
            await expect(exporter.getByLabel('Fotograma de Portada editorial (s)', { exact: true })).toHaveValue('2');
            const download = page.waitForEvent('download');
            await exporter.getByRole('button', { name: 'Descargar', exact: true }).click();
            const output = info.outputPath('studio-template-frame.png');
            await (await download).saveAs(output);
            const png = readFileSync(output);
            expect(png.subarray(0, 8).toString('hex')).toBe('89504e470d0a1a0a');
            expect([png.readUInt32BE(16), png.readUInt32BE(20)]).toEqual([1080, 1920]);
            expect(errors).toEqual([]);
        } finally {
            cleanComposerBrands(user.email);
        }
    });
});

test('una búsqueda pendiente no impide abrir el diseño recién creado', async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, `studio-search-${stamp()}-${info.project.name}`);
    try {
        await loginAs(page, user);
        await page.goto(`/studio/templates?brand_id=${brand.id}`);
        // El editor tarda más que la espera de la búsqueda (350 ms).
        await page.route(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/, async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 1000));
            await route.continue();
        });
        const catalog = page.getByRole('region', { name: 'Elige un diseño', exact: true });
        const use = catalog.getByRole('button', { name: /^Usar plantilla Portada editorial/ });
        await expect(use).toBeVisible();
        const opening = page.waitForRequest((request) => request.url().endsWith('/edit'));
        await use.click();
        await opening;
        await catalog.getByLabel('Buscar plantillas').fill('a');
        await expect(page).toHaveURL(/\/edit$/);
    } finally {
        cleanComposerBrands(user.email);
    }
});

test('las plantillas propias tienen su sección, explican cómo crearlas y avisan de los campos vacíos', { tag: '@responsive' }, async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, `studio-own-${stamp()}-${info.project.name}`);
    try {
        await loginAs(page, user);
        await page.goto(`/studio/templates?brand_id=${brand.id}`);
        const own = page.getByRole('region', { name: 'Tus plantillas', exact: true });
        await expect(own.getByRole('heading', { name: 'Aún no tienes plantillas propias' })).toBeVisible();
        await expect(own).toContainText('Guardar como plantilla');

        await page.evaluate(async (brandId) => {
            const token = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
            const text = { id: 't1', type: 'text', x: 100, y: 100, width: 800, height: 80, text: 'Desde {{precio}}', fontSize: 64 };
            const response = await fetch(`/brands/${brandId}/studio/designs`, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
                body: JSON.stringify({
                    name: 'Tarifa de temporada',
                    is_template: true,
                    document: { schema_version: 1, width: 1080, height: 1080, pages: [{ id: 'p1', background: '#ffffff', elements: [text] }] },
                }),
            });
            if (!response.ok) throw new Error(await response.text());
        }, brand.id);
        await page.reload();
        await own.getByRole('button', { name: 'Opciones de Tarifa de temporada', exact: true }).click();
        await expect(own.getByRole('link', { name: 'Editar plantilla', exact: true })).toBeVisible();
        await page.keyboard.press('Escape');

        await own.getByRole('button', { name: 'Usar plantilla Tarifa de temporada', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Usar plantilla', exact: true });
        await expect(dialog.getByRole('status')).toContainText('Queda 1 campo sin rellenar');
        await dialog.getByLabel('Campo precio', { exact: true }).fill('12 €');
        await expect(dialog.getByRole('status')).toHaveText('Todos los campos tienen contenido.');
        await dialog.getByRole('combobox', { name: /^Formato/ }).selectOption('instagram_story');
        await expect(dialog.getByLabel('Adaptación del contenido', { exact: true })).toBeVisible();
        const created = page.waitForResponse((response) => response.url().endsWith('/instantiate'));
        await dialog.getByRole('button', { name: 'Crear diseño', exact: true }).click();
        const { document: result } = (await (await created).json()).design;
        expect([result.width, result.height, result.pages[0].elements[0].text]).toEqual([1080, 1920, 'Desde 12 €']);
        await expect(page).toHaveURL(/\/edit$/);
    } finally {
        cleanComposerBrands(user.email);
    }
});

test('una plantilla deja de serlo desde su tarjeta y una página vacía permite volver', { tag: '@responsive' }, async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, `studio-release-${stamp()}-${info.project.name}`);
    try {
        await loginAs(page, user);
        await page.goto(`/studio/templates?brand_id=${brand.id}`);
        await page.evaluate(async (brandId) => {
            const token = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
            for (const name of ['Tarifa', 'Cartel']) {
                const response = await fetch(`/brands/${brandId}/studio/designs`, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
                    body: JSON.stringify({
                        name,
                        is_template: true,
                        document: { schema_version: 1, width: 1080, height: 1080, pages: [{ id: 'p1', background: '#ffffff', elements: [] }] },
                    }),
                });
                if (!response.ok) throw new Error(await response.text());
            }
        }, brand.id);
        await page.goto(`/studio/templates?brand_id=${brand.id}&limit=1`);
        const own = page.getByRole('region', { name: 'Tus plantillas', exact: true });
        await own.getByRole('link', { name: 'Siguiente', exact: true }).click();
        await own.getByRole('button', { name: 'Opciones de Tarifa', exact: true }).click();
        await own.getByRole('button', { name: 'Dejar de ser plantilla', exact: true }).click();
        const dialog = page.getByRole('alertdialog', { name: 'Dejar de ser plantilla', exact: true });
        await expect(dialog).toContainText('Mis diseños');
        await dialog.getByRole('button', { name: 'Dejar de ser plantilla', exact: true }).click();

        await expect(own.getByRole('heading', { name: 'No quedan plantillas en esta página' })).toBeVisible();
        await expect(own).toContainText('1 en total');
        await own.getByRole('link', { name: 'Primera página', exact: true }).click();
        await expect(own.getByRole('heading', { name: 'Cartel', exact: true })).toBeVisible();

        await page.goto(`/studio?brand_id=${brand.id}`);
        await expect(page.getByRole('link', { name: 'Editar Tarifa', exact: true })).toBeVisible();
    } finally {
        cleanComposerBrands(user.email);
    }
});

test('las pestañas de herramientas del editor caben en su panel', { tag: '@responsive' }, async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, `studio-tabs-${stamp()}-${info.project.name}`);
    try {
        await loginAs(page, user);
        await page.goto(`/studio/templates?brand_id=${brand.id}`);
        await page.getByRole('button', { name: 'Usar plantilla Cita · Feed', exact: true }).click();
        for (const name of ['Herramientas de diseño', 'Panel de edición']) {
            const list = page.getByRole('tablist', { name, exact: true });
            await expect(list).toBeVisible();
            expect(await list.evaluate((node) => node.scrollWidth - node.clientWidth), name).toBeLessThanOrEqual(0);
        }
    } finally {
        cleanComposerBrands(user.email);
    }
});

test('E2E-33 · Chromium renderiza las 53 páginas con la fuente de marca cuando cabe y sin desbordes', async ({
    page,
}) => {
    const { build } = await import('vite');
    const result = await build({
        configFile: false,
        publicDir: false,
        logLevel: 'error',
        build: {
            write: false,
            lib: { entry: 'tests/e2e/support/studio-template-renderer.ts', formats: ['es'] },
            rolldownOptions: { output: { codeSplitting: false } },
        },
    });
    const outputs = Array.isArray(result) ? result : [result];
    const bundles = outputs.flatMap((output) => ('output' in output ? output.output : []));
    const entry = bundles.find((chunk) => chunk.type === 'chunk' && chunk.isEntry);
    if (entry?.type !== 'chunk') throw new Error('Falta el módulo de prueba del renderizador.');

    const fontBytes = readFileSync('tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2');
    const font = {
        size: fontBytes.length,
        sha256: createHash('sha256').update(fontBytes).digest('hex'),
        file_url: '/_e2e/studio-template-brand.woff2',
    };
    const rendererPath = '/_e2e/studio-template-renderer.js';
    const hostPath = '/_e2e/studio-template-canvas';
    // Un origen HTTP de prueba para que el cargador real pueda solicitar la fuente privada.
    await page.route(hostPath, (route) =>
        route.fulfill({ contentType: 'text/html', body: '<!doctype html><link rel="icon" href="data:,">' }),
    );
    await page.route(rendererPath, (route) => route.fulfill({ contentType: 'text/javascript', body: entry.code }));
    await page.route(font.file_url, (route) => route.fulfill({ contentType: 'font/woff2', body: fontBytes }));
    const fontUrls: Record<string, string> = {};
    for (const { name, file, mime } of await libraryFontFiles()) {
        const url = `/_e2e/studio-font-library/${name}`;
        fontUrls[name] = url;
        await page.route(url, (route) => route.fulfill({ path: file, contentType: mime }));
    }
    const errors: string[] = [];
    page.on('console', (message) => {
        if (message.type() === 'error') errors.push(message.text());
    });
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto(hostPath);
    const { templates, renderedPages, brandTexts, failures } = await page.evaluate(
        async ({ rendererPath, font, urls }) => {
            const { checkTemplateRender }: typeof import('./support/studio-template-renderer') = await import(
                rendererPath
            );
            return checkTemplateRender(font, urls);
        },
        {
            rendererPath,
            font,
            urls: fontUrls,
        },
    );

    expect([...errors, ...failures]).toEqual([]);
    expect(templates).toBe(42);
    expect(renderedPages).toBe(53);
    expect(brandTexts).toBeGreaterThanOrEqual(renderedPages);
});
test('Antes y después conserva el encuadre y las etiquetas al guardar una foto de marca', async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, `studio-comparison-${stamp()}`);
    try {
        await loginAs(page, user);
        await page.goto(`/studio/templates?brand_id=${brand.id}`);
        await page.getByRole('button', { name: 'Usar plantilla Antes y después · Feed', exact: true }).click();
        await expect(page).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
        const snapshot = async () => {
            const response = await page.request.get(page.url().replace(/\/edit$/, ''), { headers: { Accept: 'application/json' } });
            expect(response.ok()).toBe(true);
            return (await response.json()).design.document.pages[0].elements;
        };
        const before = await snapshot();
        const index = before.findIndex((e: {name: string}) => e.name === 'Foto · Antes');
        const layers = page.getByRole('tab', { name: 'Capas', exact: true });
        await layers.click();
        await page.getByTestId('studio-layer').filter({ hasText: 'Foto · Antes' }).locator('button[aria-pressed]').click();
        await page.getByRole('tab', { name: 'Recursos', exact: true }).click();
        const photo = await page.evaluate(() => {
            const canvas = document.createElement('canvas');
            canvas.width = 800;
            canvas.height = 400;
            const ctx = canvas.getContext('2d')!;
            ctx.fillStyle = '#357755';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            return canvas.toDataURL('image/png').split(',')[1];
        });
        await page.getByLabel('Subir recursos de marca').setInputFiles({
            name: 'apaisada.png', mimeType: 'image/png', buffer: Buffer.from(photo, 'base64'),
        });
        await page.getByRole('button', { name: 'Reemplazar Foto · Antes con apaisada.png', exact: true }).click();
        await layers.click();
        await page.getByTestId('studio-layer').filter({has: page.getByText('Antes', {exact: true})}).locator('button[aria-pressed]').click();
        await page.getByRole('tab', {name: 'Propiedades', exact: true}).click();
        await page.getByLabel('Contenido del texto', {exact: true}).fill('Original');
        await page.getByRole('button', {name: 'Guardar ahora', exact: true}).click();
        await expect(page.getByTestId('studio-save-status')).toHaveText('Guardado');
        await page.reload();
        const after = await snapshot();
        expect(after).toHaveLength(before.length);
        expect(after[index]).toMatchObject({id: before[index].id, x: before[index].x, y: before[index].y, height: 400, cropY: 0});
        // La foto de 800 × 400 llena el mismo marco, centrada y sin deformarse.
        const [frame, replaced] = [before[index], after[index]];
        expect(replaced.scaleX).toBeCloseTo(replaced.scaleY, 4);
        expect(replaced.width * replaced.scaleX).toBeCloseTo(frame.width * frame.scaleX, 1);
        expect(replaced.height * replaced.scaleY).toBeCloseTo(frame.height * frame.scaleY, 1);
        expect(replaced.cropX).toBeCloseTo((800 - replaced.width) / 2, 1);
        expect(after[index].asset_id).toBeTruthy();
        expect(after[index].template_photo).toBeUndefined();
        expect(after.find((e: {name: string}) => e.name === 'Foto · Después').template_photo).toBe('desk-after');
        expect(after.find((e: {name: string}) => e.name === 'Antes').text).toBe('Original');
    } finally {
        cleanComposerBrands(user.email);
    }
});
