import { expect, test } from '@playwright/test';
import { artisan, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedComposerBrand, stamp } from './helpers';

test('un diseño de la papelera se elimina para siempre tras confirmar qué se pierde', { tag: '@responsive' }, async ({ page }, info) => {
    const user = e2eUser(info.project.name), name = `Folleto ${stamp()}`, errors: string[] = [];
    cleanComposerBrands(user.email);
    const brand = seedComposerBrand(user.email, `studio-removal-${stamp()}-${info.project.name}`);
    page.on('pageerror', (error) => errors.push(error.message));
    try {
        const id = artisan(`$u = App\\Models\\User::where('email', '${user.email}')->firstOrFail(); $b = App\\Models\\Brand::withoutGlobalScopes()->where('uuid', '${brand.id}')->firstOrFail(); $d = app(App\\Services\\Studio\\StudioService::class)->create($u, $b, ['name' => '${name}', 'document' => App\\Services\\Studio\\StudioDocument::blank()]); $d->delete(); echo $d->uuid;`).trim();
        await loginAs(page, user);
        await page.goto(`/studio?brand_id=${brand.id}&archived=1`);
        const options = page.getByRole('button', { name: `Opciones de ${name}`, exact: true });
        await options.click();
        await page.getByRole('button', { name: 'Eliminar para siempre', exact: true }).click();
        const dialog = page.getByRole('alertdialog', { name: 'Eliminar para siempre', exact: true });
        await expect(dialog).toContainText('pierden también el acceso a las copias que hicieron de él');
        await expect(dialog).toContainText('historial de versiones, comentarios, enlaces, accesos compartidos y descargas');
        await expect(dialog).toContainText('Se conservan los archivos de Recursos, las publicaciones y los lotes');
        await expectNoOverflow(page);

        // Cancelar no borra nada.
        await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click();
        await expect(options).toBeVisible();

        await options.click();
        await page.getByRole('button', { name: 'Eliminar para siempre', exact: true }).click();
        const removed = page.waitForResponse((response) => response.url().endsWith(`/studio/designs/${id}/permanent`));
        await dialog.getByRole('button', { name: 'Eliminar para siempre', exact: true }).click();
        expect((await removed).status()).toBe(200);
        await expect(page.getByText('La papelera está vacía')).toBeVisible();
        expect(errors).toEqual([]);
    } finally {
        cleanComposerBrands(user.email);
    }
});
