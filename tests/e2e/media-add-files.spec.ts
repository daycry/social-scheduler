import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import {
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
    let assetsUrl: string;
    test.beforeEach(async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, 'adjuntos-' + stamp());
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
        await expect(picker).toContainText('La marca todavía no tiene imágenes ni vídeos en Recursos.');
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
        await picker.getByRole('button', { name: 'Añadir cartel.png', exact: true }).click();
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
