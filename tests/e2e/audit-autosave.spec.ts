import { expect, test } from '@playwright/test';
import { artisan, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedComposerBrand, stamp } from './helpers';

test('E2E-02 · cinco autoguardados dejan una sola versión nueva en el historial', { tag: '@responsive' }, async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    const interval = Number(artisan("echo config('studio.revisions.min_interval_seconds');"));
    expect(interval).toBeGreaterThan(0);
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, 'studio-autosave-' + stamp() + '-' + info.project.name);
    const pageErrors: string[] = [];
    page.on('pageerror', error => pageErrors.push(error.message));

    try {
        await loginAs(page, user);
        await page.goto('/studio?brand_id=' + brand.id);
        await page.getByRole('button', { name: 'Nuevo diseño', exact: true }).click();
        const creation = page.getByRole('dialog', { name: 'Nuevo diseño', exact: true });
        await creation.getByLabel('Nombre', { exact: true }).fill('Diseño original');
        await creation.getByRole('button', { name: 'Crear diseño', exact: true }).click();
        await expect(page).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
        await expect(page.getByRole('button', { name: 'Añadir texto', exact: true })).toBeEnabled();

        const designPath = new URL(page.url()).pathname.replace(/\/edit$/, '');
        const name = page.getByLabel('Nombre del diseño', { exact: true });
        const status = page.getByTestId('studio-save-status');
        const panelName = 'Compartir y comentarios';
        const history = page.getByRole('dialog', { name: panelName });
        const rows = history.getByTestId('studio-version-row');
        const openHistory = async () => {
            const loaded = page.waitForResponse(response => response.request().method() === 'GET'
                && new URL(response.url()).pathname === designPath + '/versions');
            await page.getByRole('button', { name: panelName, exact: true }).click();
            await history.getByRole('tab', { name: 'Versiones', exact: true }).click();
            const response = await loaded;
            expect(response.status()).toBe(200);
            return response.json();
        };

        expect(await openHistory()).toMatchObject({ revision: 1, versions: [{ revision: 1, current: true }] });
        await expect(rows).toHaveCount(1);
        await expect(rows).toContainText('Versión 1');
        await page.screenshot({ path: info.outputPath('estudio-autoguardado-inicial.png'), fullPage: true });
        await history.getByRole('button', { name: 'Cerrar compartir y comentarios' }).click();
        await expect(history).toBeHidden();

        const patches: Array<{ revision: number; name: string; autosave: boolean }> = [];
        page.on('request', request => {
            if (request.method() === 'PATCH' && new URL(request.url()).pathname === designPath) {
                const { revision, name, autosave } = request.postDataJSON();
                patches.push({ revision, name, autosave });
            }
        });
        const acknowledged: number[] = [];
        const started = performance.now();
        for (let revision = 1; revision <= 5; revision++) {
            const title = 'Autoguardado ' + revision;
            const saved = page.waitForResponse(response => response.request().method() === 'PATCH'
                && new URL(response.url()).pathname === designPath);
            await name.fill(title);
            const response = await saved;
            expect(response.status()).toBe(200);
            const { design } = await response.json();
            expect(design).toMatchObject({ name: title, revision: revision + 1 });
            acknowledged.push(design.revision);
            await expect(status).toHaveText('Guardado');
        }
        const elapsedMs = performance.now() - started;
        expect(elapsedMs).toBeLessThan(interval * 1000);
        expect(patches).toEqual(Array.from({ length: 5 }, (_, index) => ({
            revision: index + 1, name: 'Autoguardado ' + (index + 1), autosave: true,
        })));

        await page.reload();
        await expect(name).toHaveValue('Autoguardado 5');
        await expect(status).toHaveText('Guardado');
        expect(await openHistory()).toMatchObject({
            revision: 6,
            versions: [{ revision: 6, name: 'Autoguardado 5', current: true }, { revision: 1, name: 'Diseño original', current: false }],
        });
        await expect(rows).toHaveCount(2);
        await expect(rows.nth(0)).toContainText('Versión 6');
        await expect(rows.nth(0)).toContainText('Actual');
        await expect(rows.nth(1)).toContainText('Versión 1');
        await expectNoOverflow(page);
        expect(pageErrors).toEqual([]);
        await page.screenshot({ path: info.outputPath('estudio-autoguardado-final.png'), fullPage: true });
        await info.attach('autoguardados-confirmados', {
            body: JSON.stringify({ minimumIntervalSeconds: interval, elapsedMs, requests: patches, acknowledged }),
            contentType: 'application/json',
        });
    } finally { cleanComposerBrands(user.email); }
});
