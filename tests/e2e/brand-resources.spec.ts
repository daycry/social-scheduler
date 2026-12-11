import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { artisan, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedComposerBrand, stamp } from './helpers';

async function folder(page: Page, name: string) {
    await page.getByRole('button', { name: 'Nueva carpeta' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Nombre').fill(name);
    await dialog.getByRole('button', { name: 'Guardar' }).click();
    await expect(page.getByRole('treeitem', { name, exact: true })).toBeVisible();
}

test.describe('Recursos de la marca', { tag: '@responsive' }, () => {
    let brand: string;
    let base: string;
    test.beforeEach(async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        brand = seedComposerBrand(owner.email, 'recursos-' + stamp()).id;
        base = '/brands/' + brand + '/resources';
        await loginAs(page, owner);
    });
    test.afterEach(async ({}, info) => cleanComposerBrands(e2eUser(info.project.name).email));

    test('menú de marca, árbol de teclado, lista y estado vacío', async ({ page }) => {
        await page.goto('/brands/' + brand);
        await page
            .getByRole('navigation', { name: 'Ficha de la marca' })
            .getByRole('link', { name: 'Recursos' })
            .click();
        await expect(page).toHaveURL(new RegExp(base + '$'));
        await expect(page.getByRole('button', { name: 'Subir el primer archivo' })).toBeVisible();
        await folder(page, 'Campañas');
        const tree = page.getByRole('tree');
        const root = tree.getByRole('treeitem', { name: 'Raíz de la marca', exact: true });
        const campaign = tree.getByRole('treeitem', { name: 'Campañas', exact: true });
        await root.focus();
        await root.press('ArrowRight');
        await expect(campaign).toBeFocused();
        await campaign.press('Enter');
        await expect(campaign).toHaveAttribute('aria-selected', 'true');
        await folder(page, 'Verano');
        const child = tree.getByRole('treeitem', { name: 'Verano', exact: true });
        await campaign.focus();
        await campaign.press('ArrowRight');
        await campaign.press('ArrowRight');
        await expect(child).toBeFocused();
        await expect(child).toHaveAttribute('aria-level', '3');
        await child.press('ArrowLeft');
        await campaign.press('ArrowLeft');
        await expect(campaign).toHaveAttribute('aria-expanded', 'false');
        await campaign.press('End');
        await expect(tree.getByRole('treeitem', { name: 'Sin clasificar' })).toBeFocused();
        await page.keyboard.press('Home');
        await page.keyboard.press('c');
        await expect(campaign).toBeFocused();
        await page.getByRole('button', { name: 'Lista', exact: true }).click();
        await expect(campaign).toHaveAttribute('aria-selected', 'true');
        await expectNoOverflow(page);
    });

    test('reintenta el vínculo sin transferir y revierte un movimiento fallido', async ({ page }) => {
        await page.goto(base);
        await folder(page, 'Destino');
        let puts = 0,
            rejectLink = true,
            rejectMove = true;
        page.on('request', (req) => {
            if (req.method() === 'PUT' && req.url().includes('/upload')) puts++;
        });
        await page.route('**/resources/actions', async (r) => {
            const { action } = r.request().postDataJSON();
            if ((action === 'attach' && rejectLink) || (action === 'move_media' && rejectMove)) {
                if (action === 'attach') rejectLink = false;
                else rejectMove = false;
                return r.fulfill({ status: 409, json: { message: 'Conflicto de prueba' } });
            }
            await r.continue();
        });
        await page.getByLabel('Seleccionar archivos').setInputFiles({
            name: 'Cartel.png',
            mimeType: 'image/png',
            buffer: readFileSync('tests/Fixtures/images/astronaut.png'),
        });
        await expect(page.getByRole('status').filter({ hasText: 'Conflicto de prueba' })).toBeVisible();
        await page.getByRole('button', { name: 'Reintentar' }).click();
        const files = page.getByRole('list', { name: 'Archivos' });
        await expect(files).toContainText('Cartel.png');
        expect(puts).toBe(1);
        await files.getByRole('button', { name: 'Renombrar' }).click();
        await page.getByLabel('Nombre', { exact: true }).fill('Campaña.png');
        await page.getByRole('button', { name: 'Guardar' }).click();
        await expect(files).toContainText('Campaña.png');
        const move = files.getByRole('button', { name: 'Mover a…' });
        await move.press('Enter');
        await page.getByLabel('Carpeta de destino').selectOption({ label: 'Raíz de la marca / Destino' });
        await page.getByRole('button', { name: 'Guardar' }).click();
        await expect(move).toBeFocused();
        await expect(files).toContainText('Campaña.png');
        await expect(page.getByRole('status').filter({ hasText: 'Conflicto de prueba' })).toBeVisible();
        await move.click();
        await page.getByLabel('Carpeta de destino').selectOption({ label: 'Raíz de la marca / Destino' });
        await page.getByRole('button', { name: 'Guardar' }).click();
        await expect(files.getByText('Campaña.png')).toHaveCount(0);
        await page.getByRole('treeitem', { name: 'Destino', exact: true }).click();
        await expect(files).toContainText('Campaña.png');
        await expectNoOverflow(page);
    });

    test('soltar archivos sobre una carpeta y mover por arrastre en tema oscuro y movimiento reducido', async ({
        page,
    }) => {
        await page.emulateMedia({ reducedMotion: 'reduce', colorScheme: 'dark' });
        await page.goto(base);
        await page.evaluate(() => document.documentElement.classList.add('dark'));
        await folder(page, 'Carteles');
        const destination = page.getByRole('treeitem', { name: 'Carteles', exact: true });
        const bytes = Array.from(readFileSync('tests/Fixtures/images/astronaut.png'));
        const files = await page.evaluateHandle((bytes) => {
            const transfer = new DataTransfer();
            for (const name of ['Portada.png', 'Interior.png'])
                transfer.items.add(new File([new Uint8Array(bytes)], name, { type: 'image/png' }));
            return transfer;
        }, bytes);
        await destination.dispatchEvent('drop', { dataTransfer: files });
        await files.dispose();
        await expect(page.getByRole('list', { name: 'Subidas' }).getByText('listo', { exact: true })).toHaveCount(2);
        await destination.getByText('Carteles', { exact: true }).click();
        const entries = page.getByRole('list', { name: 'Archivos' });
        await expect(entries.getByRole('listitem')).toHaveCount(2);
        await entries
            .getByRole('listitem')
            .filter({ hasText: 'Portada.png' })
            .dragTo(
                page
                    .getByRole('treeitem', { name: 'Raíz de la marca', exact: true })
                    .getByText('Raíz de la marca', { exact: true }),
            );
        await expect(entries.getByRole('listitem')).toHaveCount(1);
        await page
            .getByRole('treeitem', { name: 'Raíz de la marca', exact: true })
            .getByText('Raíz de la marca', { exact: true })
            .click();
        await expect(entries).toContainText('Portada.png');
        await expectNoOverflow(page);
    });

    test('una reserva rechazada explica la cuota antes del primer PUT', async ({ page }) => {
        await page.goto(base);
        let transfers = 0;
        page.on('request', (req) => {
            if (req.method() === 'PUT') transfers++;
        });
        await page.route('**/resources/uploads*', (route) =>
            route.fulfill({
                status: 422,
                json: {
                    message: 'Cuota superada',
                    errors: { size: ['La cuota incluye las subidas en curso. Espacio insuficiente.'] },
                },
            }),
        );
        await page
            .getByLabel('Seleccionar archivos')
            .setInputFiles({ name: 'logo.png', mimeType: 'image/png', buffer: Buffer.from('x') });
        await expect(page.getByRole('list', { name: 'Subidas' })).toContainText('Espacio insuficiente');
        expect(transfers).toBe(0);
    });

    test('mil recursos entregan una página al gestor y al selector', async ({ page }) => {
        artisan(
            ' $b=App\\Models\\Brand::withoutUserScope()->where("uuid","' +
                brand +
                '")->firstOrFail(); ' +
                'foreach(range(1,1000) as $i){ $m=App\\Models\\MediaAsset::factory()->create(["user_id"=>$b->user_id,"original_name"=>"Cartel-".$i]); ' +
                'App\\Models\\Studio\\StudioAsset::create(["user_id"=>$b->user_id,"brand_id"=>$b->id,"media_asset_id"=>$m->id]); }',
        );
        await page.goto(base);
        const files = page.getByRole('list', { name: 'Archivos' }).getByRole('listitem');
        await expect(files).toHaveCount(50);
        await files.last().evaluate((el) => {
            const viewport = el.closest('ul')!.parentElement!;
            viewport.scrollTop = viewport.scrollHeight;
        });
        await expect(files).toHaveCount(100);
        await page.goto('/brands/' + brand + '/posts/create');
        await page.getByRole('button', { name: 'Añadir archivos', exact: true }).click();
        await page.getByRole('button', { name: 'Elegir de Recursos', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Elegir de Recursos' });
        await expect(dialog.getByRole('listitem')).toHaveCount(50);
        await dialog.getByRole('button', { name: 'Cargar más' }).click();
        await expect(dialog.getByRole('listitem')).toHaveCount(100);
        expect(new Set(await dialog.getByRole('listitem').allTextContents()).size).toBe(100);
        await expectNoOverflow(page);
    });
});
