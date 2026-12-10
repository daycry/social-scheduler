import { expect, test } from '@playwright/test';
import { artisan, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedComposerBrand, stamp } from './helpers';

const names = ['logo.png', 'watermark-1920x1080.png'];

// Genera los mismos dos PNG para ambos recorridos. Solo la segunda marca empieza con archivos en Recursos.
function imagesForBrand(brandId: string, seedLibrary: boolean): string[] {
    return JSON.parse(
        artisan(String.raw`$brand = App\Models\Brand::withoutUserScope()->where('uuid', '${brandId}')->firstOrFail();
        $user = App\Models\User::findOrFail($brand->user_id);
        $images = [];
        foreach ([['logo.png', 64, 64, 220], ['watermark-1920x1080.png', 1920, 1080, 80]] as [$name, $width, $height, $red]) {
            $image = imagecreatetruecolor($width, $height);
            imagefill($image, 0, 0, imagecolorallocate($image, $red, 40, 100));
            ob_start(); imagepng($image); $png = ob_get_clean();
            $images[] = base64_encode($png);
            if (${seedLibrary ? 'true' : 'false'}) {
                $asset = App\Models\MediaAsset::factory()->for($user)->create(['path' => 'media/'.$user->id.'/'.$brand->uuid.'/'.$name,
                    'original_name' => $name, 'mime' => 'image/png', 'width' => $width, 'height' => $height, 'size' => strlen($png)]);
                Illuminate\Support\Facades\Storage::disk($asset->disk)->put($asset->path, $png);
                app(App\Services\Studio\StudioAssets::class)->attach($user, $brand, $asset->id);
            }
        }
        echo json_encode($images);`),
    );
}

test.describe('Identidad de marca', { tag: '@responsive' }, () => {
    for (const existing of [false, true]) {
        test(
            existing ? 'elige ambas imágenes de Recursos' : 'sube ambas imágenes desde Identidad',
            async ({ page }, info) => {
                const user = e2eUser(info.project.name);
                const brand = seedComposerBrand(user.email, `identidad-${stamp()}`);
                try {
                    const images = imagesForBrand(brand.id, existing);
                    const writes: string[] = [];
                    page.on('request', (request) => {
                        if (['POST', 'PUT'].includes(request.method())) writes.push(new URL(request.url()).pathname);
                    });
                    await loginAs(page, user);
                    await page.goto(`/brands/${brand.id}?tab=identity`);
                    const kit = page.getByRole('region', { name: 'Identidad de marca' });
                    const groups = [
                        kit.getByRole('group', { name: 'Logotipos de marca', exact: true }),
                        kit.getByRole('group', { name: 'Marca de agua', exact: true }),
                    ];
                    await expect(kit.getByText('0/30 seleccionados')).toBeVisible();
                    if (!existing) {
                        await groups[0].getByRole('button', { name: 'Elegir de Recursos' }).click();
                        const dialog = page.getByRole('dialog');
                        await expect(dialog.getByRole('status')).toHaveText(
                            'No hay imágenes disponibles para esta selección.',
                        );
                        await dialog.getByRole('searchbox').press('Escape');
                    }
                    for (const [i, group] of groups.entries()) {
                        if (existing) {
                            const opener = group.getByRole('button', { name: 'Elegir de Recursos' });
                            await opener.click();
                            const dialog = page.getByRole('dialog');
                            await expect(dialog.getByRole('searchbox')).toBeFocused();
                            await expectNoOverflow(page);
                            await dialog.getByRole('button', { name: 'Añadir ' + names[i], exact: true }).click();
                            await expect(opener).toBeFocused();
                        } else {
                            await group.getByLabel('Subir imagen', { exact: true }).setInputFiles({
                                name: names[i],
                                mimeType: 'image/png',
                                buffer: Buffer.from(images[i], 'base64'),
                            });
                        }
                        await expect(kit.getByLabel('Logo de marca ' + names[i], { exact: true })).toBeChecked();
                    }
                    const position = kit.getByLabel('Posición de la marca de agua');
                    const opacity = kit.getByLabel('Opacidad de la marca de agua');
                    const size = kit.getByLabel('Tamaño de la marca de agua');
                    const margin = kit.getByLabel('Margen de la marca de agua');
                    const preview = kit.getByRole('img', { name: 'Vista previa de ' + names[1] });
                    await kit.getByLabel('Aplicar marca de agua automáticamente').check();
                    await position.selectOption('top-left');
                    await opacity.fill('55');
                    await size.fill('30');
                    await margin.fill('7');
                    await expect(preview).toHaveCSS('opacity', '0.55');
                    const relativeBox = await preview.evaluate((image) => {
                        const box = image.getBoundingClientRect();
                        const canvas = image.parentElement!.getBoundingClientRect();
                        return [box.left - canvas.left, box.top - canvas.top, box.width, box.height].map((value) =>
                            Math.round((value * 1080) / canvas.width),
                        );
                    });
                    expect(relativeBox).toEqual([76, 76, 324, 182]);
                    const kitPath = `/brands/${brand.id}/studio/brand-kit`;
                    expect(writes.filter((path) => path === '/media')).toHaveLength(existing ? 0 : 2);
                    expect(writes.filter((path) => path === `/brands/${brand.id}/studio/assets`)).toHaveLength(
                        existing ? 0 : 2,
                    );
                    expect(writes).not.toContain(kitPath);
                    await kit.getByRole('button', { name: 'Guardar identidad' }).click();
                    await expect(kit.getByText('Identidad guardada.', { exact: true })).toBeVisible();
                    await page.reload();
                    for (const [index, name] of names.entries()) {
                        const checkbox = kit.getByLabel('Logo de marca ' + name, { exact: true });
                        await expect(checkbox).toBeChecked();
                        await expect(checkbox.locator('..').locator('img')).toHaveJSProperty(
                            'naturalWidth',
                            index ? 1920 : 64,
                        );
                    }
                    await expect(kit.getByLabel('Logotipo de la marca de agua').locator('option:checked')).toHaveText(
                        names[1],
                    );
                    await expect(kit.getByLabel('Aplicar marca de agua automáticamente')).toBeChecked();
                    await expect(position).toHaveValue('top-left');
                    await expect(opacity).toHaveValue('55');
                    await expect(size).toHaveValue('30');
                    await expect(margin).toHaveValue('7');
                    await expect(preview).toBeVisible();
                    await expectNoOverflow(page);
                } finally {
                    cleanComposerBrands(user.email);
                }
            },
        );
    }
});
