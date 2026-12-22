import { expect, test } from '@playwright/test';
import { axeSeriousCritical, chooseResource, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedComposerBrand, seedResourceImage, settle, stamp, watch, type ComposerBrand } from './helpers';

/**
 * T-20 · SmartLinks: bloques enriquecidos (botón, video de YouTube validado, separador, iconos, formulario de email y posts),
 * reordenar, visibilidad programada, clics por bloque y formulario público. Sin red: el video es un iframe a youtube-nocookie que
 * no se carga (CSP/offline) y los clics se comprueban sin seguir la redirección.
 */
test.describe.configure({ mode: 'serial' });

let brand: ComposerBrand;
let slug: string;

test.beforeEach(async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    brand = seedComposerBrand(user.email, `sl-${stamp()}-${info.project.name}`);
    slug = `e2e-${stamp()}-${info.project.name}`.toLowerCase();
    await loginAs(page, user);
});

test.afterEach(async ({}, info) => {
    cleanComposerBrands(e2eUser(info.project.name).email);
});

test('SmartLinks conserva la identidad de un bloque nuevo al reordenar', { tag: '@responsive' }, async ({ page }) => {
    await page.goto(`/smartlinks?brand_id=${brand.id}`);
    await settle(page);
    await page.getByRole('button', { name: 'Añadir enlace' }).click();
    await page.getByRole('button', { name: 'Añadir cabecera' }).click();
    await page.getByLabel('Texto del bloque 2').fill('Cabecera nueva');

    const id = await page.getByRole('group', { name: 'Bloque 2', exact: true }).getAttribute('id');
    expect(id).toBeTruthy();
    await page.getByRole('button', { name: 'Subir bloque 2', exact: true }).click();
    await expect(page.getByLabel('Texto del bloque 1')).toHaveValue('Cabecera nueva');
    await expect(page.getByRole('group', { name: 'Bloque 1', exact: true })).toHaveAttribute('id', id!);
    await expect(page.getByRole('button', { name: 'Bajar bloque 1', exact: true })).toBeFocused();
    await page.getByRole('group', { name: 'Bloque 1', exact: true }).getByRole('button', { name: 'Quitar bloque 1', exact: true }).click();
    await expect(page.getByRole('group', { name: 'Bloque 1', exact: true })).toBeFocused();
    await page.getByRole('group', { name: 'Bloque 1', exact: true }).getByRole('button', { name: 'Quitar bloque 1', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Añadir enlace', exact: true })).toBeFocused();
});

test('SmartLinks y la marca eligen su imagen en Recursos y la conservan al volver', { tag: '@responsive' }, async ({ page }) => {
    const w = watch(page);
    const image = 'e2e-avatar.jpg';
    seedResourceImage(brand.id, image);
    await page.goto(`/smartlinks?brand_id=${brand.id}`);
    await settle(page);
    await page.locator('#sl-slug').fill(slug);
    await chooseResource(page, 'Avatar', image);
    const preview = page.getByTestId('smartlink-preview').locator('img');
    await preview.scrollIntoViewIfNeeded();
    await expect.poll(() => preview.evaluate((el) => (el as HTMLImageElement).naturalWidth)).toBeGreaterThan(0);
    await page.getByRole('button', { name: 'Añadir imagen con enlace' }).click();
    await page.getByLabel('Texto del bloque 1').fill('Oferta');
    await page.getByLabel('URL del bloque 1').fill('https://example.com/oferta');
    // El tipo de bloque más largo no aplasta el campo en un móvil estrecho.
    expect((await page.getByLabel('Texto del bloque 1').boundingBox())!.width).toBeGreaterThan(200);
    await chooseResource(page, 'Imagen del bloque 1', image);
    await expectNoOverflow(page);
    await axeSeriousCritical(page, 'SmartLinks (imágenes de Recursos)');
    await page.getByRole('button', { name: 'Guardar' }).click();
    await expect(page.getByText(/SmartLink guardado/)).toBeVisible();
    await page.reload();
    await settle(page);
    for (const field of ['Avatar', 'Imagen del bloque 1']) await expect(page.getByRole('group', { name: field, exact: true })).toContainText(image);

    await page.goto(`/brands/${brand.id}/edit`);
    await settle(page);
    await chooseResource(page, 'Imagen de la marca', image);
    await page.getByRole('button', { name: 'Guardar' }).click();
    await page.waitForURL(/\/brands$/);
    // Cambiar otro campo no quita la imagen.
    await page.goto(`/brands/${brand.id}/edit`);
    await settle(page);
    await expect(page.getByRole('group', { name: 'Imagen de la marca', exact: true })).toContainText(image);
    await page.getByLabel('Descripción').fill('Con imagen');
    await page.getByRole('button', { name: 'Guardar' }).click();
    await page.waitForURL(/\/brands$/);
    await page.goto(`/brands/${brand.id}/edit`);
    await settle(page);
    await expect(page.getByRole('group', { name: 'Imagen de la marca', exact: true })).toContainText(image);
    await expectNoOverflow(page);
    expect(w.errors).toEqual([]);
});

test('E2E-20e · SmartLinks: bloques enriquecidos, reordenar, programar, formulario público y clics por bloque', { tag: '@responsive' }, async ({ page }) => {
    const w = watch(page);
    await page.goto(`/smartlinks?brand_id=${brand.id}`);
    await settle(page);
    await page.locator('#sl-slug').fill(slug);

    const add = async (testid: string) => page.getByTestId(testid).click();
    await page.getByRole('button', { name: 'Añadir enlace' }).click();
    await add('add-youtube');
    await add('add-divider');
    await add('add-social');
    await add('add-email');
    await add('add-posts');
    await page.getByRole('button', { name: 'Añadir cabecera' }).click();
    await expect(page.getByTestId('block-type')).toHaveCount(7);

    await page.getByLabel('Texto del bloque 1').fill('Mi web');
    await page.getByLabel('URL del bloque 1').fill('https://example.com/web');
    await page.getByLabel('Texto del bloque 2').fill('Último video');
    // Una URL que parece de YouTube pero no lo es se rechaza en el servidor.
    await page.getByLabel('URL del bloque 2').fill('https://youtube.com.evil.test/watch?v=dQw4w9WgXcQ');
    await page.getByLabel('Texto del bloque 3').fill('Redes');
    await page.getByLabel('URL del icono 1').fill('https://instagram.com/e2e');
    await page.getByLabel('Texto del bloque 4').fill('Sígueme');
    await page.getByLabel('Texto del bloque 5').fill('Boletín');
    await page.getByLabel('Texto del bloque 6').fill('Últimas publicaciones');
    await page.getByLabel('Texto del bloque 7').fill('Programado');
    // Visible solo en el futuro lejano: no aparece en la página pública.
    await page.getByLabel('Visible desde del bloque 7').fill('2030-01-01T10:00');
    await expectNoOverflow(page);
    await page.getByRole('button', { name: 'Guardar' }).click();
    await settle(page);
    await expect(page.getByText('Usa la URL de un video de YouTube')).toBeVisible();
    const invalidUrl = page.getByLabel('URL del bloque 2', { exact: true });
    await expect(invalidUrl).toHaveAttribute('aria-invalid', 'true');
    await expect(invalidUrl).toBeFocused();
    await expect(invalidUrl).toHaveAccessibleDescription(/Usa la URL de un video de YouTube/);

    await page.getByLabel('URL del bloque 2').fill('https://youtu.be/dQw4w9WgXcQ');
    // Reordenar: «Redes» (3) sube una posición, por encima del video.
    await page.getByRole('button', { name: 'Subir bloque 3' }).click();
    await expectNoOverflow(page);
    await axeSeriousCritical(page, 'SmartLinks (editor con bloques)');
    await page.getByRole('button', { name: 'Guardar' }).click();
    await settle(page);
    await expect(page.getByText(/SmartLink guardado/)).toBeVisible();
    await expect(page.getByTestId('block-visibility')).toHaveText('Programado: aún no visible');
    await expect(page.getByLabel('Texto del bloque 2')).toHaveValue('Redes');
    await expect(page.getByLabel('Texto del bloque 3')).toHaveValue('Último video');

    // Página pública.
    const pub = await page.context().newPage();
    // El reproductor de YouTube se simula: ninguna petición real sale del navegador.
    await pub.route('https://www.youtube-nocookie.com/**', (r) => r.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>video simulado</title><p>video simulado</p>' }));
    await pub.goto(`/l/${slug}`);
    await settle(pub);
    await expect(pub.locator('h1')).toBeVisible();
    await expect(pub.getByRole('link', { name: 'Mi web' })).toBeVisible();
    await expect(pub.locator('iframe[src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"]')).toHaveCount(1);
    await expect(pub.getByText('Programado')).toHaveCount(0);
    await expect(pub.getByRole('link', { name: 'Instagram' })).toBeVisible();
    await expectNoOverflow(pub);
    await axeSeriousCritical(pub, 'SmartLink público con bloques');

    // Formulario de email propio: respuesta uniforme.
    await pub.getByLabel('Boletín').fill('lector@example.com');
    await pub.getByRole('button', { name: 'Suscribirme' }).click();
    await settle(pub);
    await expect(pub.getByRole('status')).toContainText('Gracias');

    // Clics: el enlace va a /go (cuenta) y redirige solo al destino guardado.
    const href = await pub.getByRole('link', { name: 'Mi web' }).getAttribute('href');
    expect(href).toMatch(/\/go\/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/);
    const res = await page.request.get(`${href}?url=https://evil.test`, { maxRedirects: 0 });
    expect(res.status()).toBe(302);
    expect(res.headers()['location']).toBe('https://example.com/web');
    const legacy = await page.request.get(href!.replace(/\/go\/[a-f0-9-]{36}/, '/go/999999'), { maxRedirects: 0 });
    expect(legacy.status()).toBe(404);
    await pub.close();

    await page.reload();
    await settle(page);
    await expect(page.getByTestId('block-clicks').first()).toContainText('1 clics');
    await expect(page.getByText('1 suscritos')).toBeVisible();

    // El propietario ve la lista y puede borrar a un suscriptor (T-20, revisión).
    await expect(page.getByTestId('subscribers')).toContainText('lector@example.com');
    await expectNoOverflow(page);
    await axeSeriousCritical(page, 'SmartLinks (suscriptores)');
    await page.getByRole('button', { name: 'Eliminar a lector@example.com' }).click();
    const confirmation = page.getByTestId('confirm-dialog');
    await expect(confirmation).toContainText('¿Eliminar este suscriptor?');
    await confirmation.getByRole('button', { name: 'Eliminar suscriptor', exact: true }).click();
    await settle(page);
    await expect(page.getByTestId('subscribers')).toHaveCount(0);
    expect(w.errors, w.errors.join('\n')).toEqual([]);
});
