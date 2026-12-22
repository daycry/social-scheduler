import { expect, test, type Page } from '@playwright/test';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import {
    artisan,
    cleanComposerBrands,
    e2eUser,
    expectNoOverflow,
    loginAs,
    postMediaSection,
    seedComposerBrand,
    stamp,
} from './helpers';

const upload = (page: Page, name: string) =>
    page
        .getByLabel('Subir desde el dispositivo', { exact: true })
        .setInputFiles({ name, mimeType: 'image/png', buffer: fs.readFileSync('tests/Fixtures/images/astronaut.png') });
const sources = (page: Page) => page.getByRole('button', { name: 'Añadir archivos', exact: true });
const available = 'Disponible en Recursos de la marca';

async function saveDraft(page: Page) {
    await page.getByRole('button', { name: 'Más acciones de publicación' }).click();
    await page.getByRole('menuitem', { name: 'Guardar borrador', exact: true }).click();
    await expect(page).toHaveURL(/\/posts\/[a-f0-9-]{36}\/edit$/);
    await expect(page.getByRole('status').filter({ hasText: 'Borrador guardado.' })).toBeVisible();
}

test.describe('Añadir archivos a una publicación', { tag: '@responsive' }, () => {
    let createUrl: string;
    let brandId: string;
    let assetsUrl: string;
    test.beforeEach(async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, 'adjuntos-' + stamp());
        brandId = brand.id;
        createUrl = '/brands/' + brand.id + '/posts/create';
        assetsUrl = '/brands/' + brand.id + '/posts/resources';
        await loginAs(page, owner);
        await page.goto(createUrl);
    });
    test.afterEach(async ({}, info) => cleanComposerBrands(e2eUser(info.project.name).email));

    test('de una marca vacía a elegir la misma foto al editar una segunda publicación', async ({ page }) => {
        const choose = page.getByRole('button', { name: 'Elegir de Recursos', exact: true });
        const picker = page.getByRole('dialog', { name: 'Elegir de Recursos' });
        await expect(choose).toBeHidden();
        await sources(page).press('Enter');
        await expect(sources(page)).toHaveAttribute('aria-expanded', 'true');
        await choose.press('Enter');
        await expect(picker.getByRole('searchbox')).toBeFocused();
        await expect(picker).toContainText('Esta carpeta no contiene imágenes ni vídeos.');
        await picker.getByRole('searchbox').press('Escape');
        await expect(choose).toBeFocused();
        await upload(page, 'cartel.png');
        await expect(postMediaSection(page).getByRole('listitem')).toContainText(available);
        await saveDraft(page);
        const firstPost = page.url();

        await page.goto(createUrl);
        await page.getByLabel('Texto', { exact: true }).fill('Segunda publicación');
        await sources(page).click();
        await upload(page, 'portada.png');
        await expect(postMediaSection(page).getByRole('listitem')).toContainText(available);
        await saveDraft(page);
        expect(page.url()).not.toBe(firstPost);
        await page.reload();
        await sources(page).click();
        await choose.click();
        await expect(picker.getByRole('button', { name: 'portada.png, ya añadido' })).toBeDisabled();
        await picker.getByRole('button', { name: 'Seleccionar cartel.png', exact: true }).click();
        await picker.getByRole('button', { name: 'Añadir 1 archivo', exact: true }).click();
        await expect(choose).toBeFocused();
        const rows = postMediaSection(page).getByRole('listitem');
        await expect(rows).toHaveCount(2);
        await expect(rows).toContainText(['1. portada.png', '2. cartel.png']);
        await expect(rows).toContainText([available, available]);
        await expectNoOverflow(page);
        await saveDraft(page);
        await page.reload();
        await expect(rows).toContainText(['1. portada.png', '2. cartel.png']);
        await expect(rows).toContainText([available, available]);
    });

    test('el selector y los adjuntos muestran el póster derivado y excluyen el audio de la marca', async ({ page }) => {
        test.skip(
            spawnSync('ffmpeg', ['-version'], { windowsHide: true }).error?.message.includes('ENOENT') === true,
            'El fixture de vídeo y audio necesita ffmpeg.',
        );
        const fixture = (args: string[]) =>
            execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', ...args, 'pipe:1'], {
                timeout: 20000,
                windowsHide: true,
            });
        const clip = fixture([
            'color=red:size=64x64:rate=10:duration=1',
            '-c:v',
            'libx264',
            '-threads',
            '1',
            '-pix_fmt',
            'yuv420p',
            '-movflags',
            'frag_keyframe+empty_moov',
            '-f',
            'mp4',
        ]);
        const tone = fixture(['sine=frequency=440:duration=1', '-f', 'mp3']);
        await page.goto('/studio?brand_id=' + brandId);
        await page.getByRole('button', { name: 'Nuevo diseño', exact: true }).click();
        await page.getByRole('dialog', { name: 'Nuevo diseño' }).getByRole('button', { name: 'Crear diseño' }).click();
        await page.getByRole('tab', { name: 'Recursos', exact: true }).click();
        const uploader = page.getByLabel('Subir recursos de marca', { exact: true });
        for (const file of [
            { name: 'clip.mp4', mimeType: 'video/mp4', buffer: clip },
            { name: 'tono.mp3', mimeType: 'audio/mpeg', buffer: tone },
        ]) {
            await uploader.setInputFiles(file);
            await expect(page.getByRole('button', { name: 'Añadir ' + file.name, exact: true })).toBeVisible();
        }

        artisan(
            "Illuminate\\Support\\Facades\\Artisan::call('queue:work', ['connection'=>'database','--queue'=>'media','--stop-when-empty'=>true,'--tries'=>1,'--sleep'=>0]);",
        );
        await page.goto(createUrl);
        await sources(page).click();
        const choose = page.getByRole('button', { name: 'Elegir de Recursos', exact: true });
        await choose.click();
        const picker = page.getByRole('dialog', { name: 'Elegir de Recursos' });
        const card = picker.getByRole('listitem').filter({ hasText: 'clip.mp4' });
        const frame = card.locator('img[loading="lazy"]');
        await expect(frame).toHaveAttribute('src', /\/thumbnail$/);
        await expect(card).toContainText('Vídeo ·');
        await expect(picker.locator('video, audio')).toHaveCount(0);
        await expect(picker.getByText('tono.mp3')).toHaveCount(0);
        await expect
            .poll(() =>
                frame.evaluate((image: HTMLImageElement) => {
                    if (!image.complete || !image.naturalWidth) return false;
                    const ctx = document.createElement('canvas').getContext('2d')!;
                    ctx.drawImage(image, 0, 0, 1, 1);
                    const [r, g, b] = ctx.getImageData(0, 0, 1, 1).data;
                    return r > 200 && g < 50 && b < 50;
                }),
            )
            .toBe(true);
        const gridPoster = await frame.getAttribute('src');
        const posterId = gridPoster?.match(/\/assets\/([\da-f-]{36})\/thumbnail$/)?.[1];
        expect(posterId).toBeTruthy();
        const posterUrl = `/media/${posterId}/thumbnail`;
        await expectNoOverflow(page);
        await card.getByRole('button', { name: 'Seleccionar clip.mp4' }).press('Enter');
        await picker.getByRole('button', { name: 'Añadir 1 archivo', exact: true }).press('Enter');
        await expect(choose).toBeFocused();
        const attached = postMediaSection(page).getByRole('listitem').filter({ hasText: 'clip.mp4' });
        await expect(attached.locator('img')).toHaveAttribute('src', posterUrl);
        const [resource, attachment] = await Promise.all([page.request.get(gridPoster!), page.request.get(posterUrl)]);
        for (const response of [resource, attachment]) {
            expect(response.status()).toBe(200);
            expect(response.headers()['content-type']).toBe('image/jpeg');
        }
        expect(await attachment.body()).toEqual(await resource.body());
        await page.getByRole('button', { name: /^Instagram: e2e Instagram/ }).click();
        await page.getByRole('button', { name: 'Editar por red' }).click();
        await page.getByRole('tab', { name: /Instagram · e2e Instagram/ }).click();
        await page.getByRole('button', { name: 'Personalizar media para esta red' }).click();
        const targetClip = page.getByTestId('target-media-item').filter({ hasText: 'clip.mp4' }).locator('img');
        await expect(targetClip).toHaveAttribute('src', posterUrl);
        await expectNoOverflow(page);
    });

    test('un fallo del vínculo conserva el borrador y reintentar no retransmite el archivo', async ({ page }) => {
        let reservations = 0;
        const transfers: string[] = [];
        const linkedIds: string[] = [];
        page.on('request', (request) => {
            const path = new URL(request.url()).pathname;
            if (request.method() === 'POST' && path === '/media') reservations++;
            if (request.method() === 'PUT' && /^\/media\/[^/]+\/upload$/.test(path)) transfers.push(path);
            if (request.method() === 'POST' && path === assetsUrl) linkedIds.push(request.postDataJSON().media_id);
        });
        await page.route(
            '**' + assetsUrl,
            async (route) => {
                if (route.request().method() === 'POST')
                    await route.fulfill({ status: 503, json: { message: 'Fallo temporal.' } });
                else await route.fallback();
            },
            { times: 1 },
        );
        const text = page.getByLabel('Texto', { exact: true });
        await text.fill('Texto que se conserva');
        await sources(page).click();
        await upload(page, 'foto.png');
        const row = postMediaSection(page).getByRole('listitem');
        await expect(row).toHaveCount(1);
        await expect(row).toContainText('Adjunto al borrador');
        await expect(row).toContainText('Aún no está en Recursos');
        await expect(row).toContainText('No se pudo añadir a Recursos');
        await expectNoOverflow(page);
        await row.getByRole('button', { name: /Reintentar/ }).press('Enter');
        await expect(row).toHaveCount(1);
        await expect(row).toContainText(available);
        await expect(text).toHaveValue('Texto que se conserva');
        expect(linkedIds).toHaveLength(2);
        expect(linkedIds[1]).toBe(linkedIds[0]);
        expect(transfers).toEqual(['/media/' + linkedIds[0] + '/upload']);
        expect(reservations).toBe(1);
        await page.getByRole('button', { name: 'Elegir de Recursos', exact: true }).click();
        const picker = page.getByRole('dialog', { name: 'Elegir de Recursos' });
        await expect(picker.getByRole('listitem')).toHaveCount(1);
        await expect(picker.getByRole('button', { name: 'foto.png, ya añadido' })).toBeDisabled();
        await picker.getByRole('button', { name: 'Cerrar Recursos' }).click();
        await saveDraft(page);
        await page.reload();
        await expect(row).toHaveCount(1);
        await expect(row).toContainText(available);
        await expect(text).toHaveValue('Texto que se conserva');
    });
});
