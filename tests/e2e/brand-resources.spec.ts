import { expect, test, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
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

async function folder(page: Page, name: string) {
    await page.getByRole('button', { name: 'Nueva carpeta' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Nombre').fill(name);
    await dialog.getByRole('button', { name: 'Guardar' }).click();
    await expect(page.getByRole('treeitem', { name, exact: true })).toBeVisible();
}

/** Las acciones de un archivo están en su detalle en todas las anchuras. */
async function detail(page: Page, name: string) {
    await page.getByRole('list', { name: 'Archivos', exact: true }).getByRole('button', { name, exact: true }).click();
    return page.getByRole('dialog', { name, exact: true });
}

/** Con el dedo no se arrastra: la selección se mueve con «Mover a…». */
async function move(page: Page, item: Locator, target: Locator, destination: string, touch: boolean) {
    if (!touch) return item.dragTo(target);
    const select = item.getByRole('button', { name: /^Seleccionar / });
    if ((await select.getAttribute('aria-pressed')) !== 'true') await select.click();
    await page.getByRole('toolbar', { name: 'Acciones de selección' }).getByRole('button', { name: 'Mover a…' }).click();
    await page.getByLabel('Carpeta de destino').selectOption({ label: destination });
    await page.getByRole('button', { name: 'Confirmar' }).click();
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
        const uploads = page.getByRole('region', { name: 'Estado de las subidas' });
        await expect(uploads.getByRole('listitem')).toContainText('Conflicto de prueba');
        await expect(uploads.getByRole('status')).toContainText('1 con error');
        await uploads.getByRole('button', { name: 'Reintentar' }).click();
        const files = page.getByRole('list', { name: 'Archivos' });
        await expect(files).toContainText('Cartel.png');
        expect(puts).toBe(1);
        await (await detail(page, 'Cartel.png')).getByRole('button', { name: 'Renombrar' }).click();
        await page.getByLabel('Nombre', { exact: true }).fill('Campaña.png');
        await page.getByRole('button', { name: 'Guardar' }).click();
        const panel = page.getByRole('dialog', { name: 'Campaña.png', exact: true });
        await expect(panel.getByRole('status').filter({ hasText: 'Archivo renombrado.' })).toBeVisible();
        await expect(files).toContainText('Campaña.png');
        await panel.getByRole('button', { name: 'Mover a…' }).press('Enter');
        await page.getByLabel('Carpeta de destino').selectOption({ label: 'Raíz de la marca / Destino' });
        await page.getByRole('button', { name: 'Guardar' }).click();
        // El diálogo sigue abierto con el motivo y el destino elegido: basta con volver a guardar.
        const mover = page.getByRole('dialog', { name: 'Mover archivo a…' });
        await expect(mover.getByRole('alert')).toContainText('Conflicto de prueba');
        await expect(files).toContainText('Campaña.png');
        await page.getByRole('button', { name: 'Guardar' }).click();
        await expect(files.getByText('Campaña.png')).toHaveCount(0);
        await page.getByRole('treeitem', { name: 'Destino', exact: true }).click();
        await expect(files).toContainText('Campaña.png');
        await expectNoOverflow(page);
    });

    test('volver atrás enseña lo subido, «Recursos» avisa con una subida en curso y el foco vuelve al menú', async ({ page, isMobile }) => {
        const image = (name: string) => ({ name, mimeType: 'image/png', buffer: readFileSync('tests/Fixtures/images/astronaut.png') });
        const files = page.getByRole('list', { name: 'Archivos', exact: true });
        await page.goto(base);
        await page.getByLabel('Seleccionar archivos').setInputFiles([image('Uno.png'), image('Dos.png')]);
        await expect(files.getByRole('listitem')).toHaveCount(2);
        await files.getByRole('button', { name: 'Seleccionar Uno.png' }).click();
        await page.getByRole('button', { name: 'Usar en publicación' }).click();
        await page.waitForURL(/posts\/create/);
        await expect(postMediaSection(page)).toContainText('Uno.png');
        await page.goBack();
        await expect(files.getByRole('listitem')).toHaveCount(2);

        if (!isMobile) {
            const actions = files.getByRole('button', { name: 'Acciones de Uno.png' });
            await files.getByRole('button', { name: 'Seleccionar Uno.png' }).click();
            await actions.click();
            await page.keyboard.press('Tab');
            await page.keyboard.press('Escape');
            await expect(actions).toBeFocused();
            await expect(actions).toHaveAttribute('aria-expanded', 'false');
            await expect(files.getByRole('button', { name: 'Seleccionar Uno.png' })).toHaveAttribute('aria-pressed', 'true');
            await actions.click();
            await files.getByRole('listitem').filter({ hasText: 'Uno.png' }).getByRole('button', { name: 'Quitar de esta marca' }).click();
            await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
            await expect(actions).toBeFocused();
        }

        await page.route('**/media/*/upload', () => {}); // la transferencia no termina
        await page.getByLabel('Seleccionar archivos').setInputFiles(image('Tres.png'));
        const uploads = page.getByRole('region', { name: 'Estado de las subidas' });
        await expect(uploads).toContainText('Tres.png');
        // Con el menú de la marca plegado en el móvil, el enlace se activa desde el teclado: es la misma visita.
        await page.locator(`nav a[href$="${base}"]`).filter({ hasText: 'Recursos' }).last().dispatchEvent('click');
        const guard = page.getByTestId('unsaved-guard');
        await expect(guard).toContainText('Hay archivos subiendo');
        await expectNoOverflow(page);
        await guard.getByRole('button', { name: 'Seguir editando' }).click();
        await expect(uploads).toContainText('Tres.png');
    });

    test('un archivo se añade a otra marca y sigue en la actual', async ({ page }, info) => {
        const other = seedComposerBrand(e2eUser(info.project.name).email, 'segunda-' + stamp());
        await page.goto(base);
        await page.getByLabel('Seleccionar archivos').setInputFiles({
            name: 'Logotipo.png',
            mimeType: 'image/png',
            buffer: readFileSync('tests/Fixtures/images/astronaut.png'),
        });
        const files = page.getByRole('list', { name: 'Archivos', exact: true });
        const panel = await detail(page, 'Logotipo.png');
        await panel.getByRole('button', { name: 'Añadir a otra marca' }).click();
        const dialog = page.getByRole('dialog', { name: 'Añadir a otra marca' });
        await dialog.getByLabel('Marca').selectOption(other.id);
        await expectNoOverflow(page);
        await dialog.getByRole('button', { name: 'Confirmar' }).click();
        await expect(panel.getByRole('status').filter({ hasText: '1 archivo añadido a' })).toBeVisible();
        await panel.getByRole('button', { name: 'Cerrar' }).click();
        await expect(files).toContainText('Logotipo.png');
        await page.goto('/brands/' + other.id + '/resources');
        await expect(files).toContainText('Logotipo.png');
    });

    test('soltar archivos sobre una carpeta y mover por arrastre en tema oscuro y movimiento reducido', async ({
        page,
        isMobile,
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
        await expect(page.getByRole('list', { name: 'Subidas' }).getByText('Listo', { exact: true })).toHaveCount(2);
        await destination.getByText('Carteles', { exact: true }).click();
        const entries = page.getByRole('list', { name: 'Archivos' });
        await expect(entries.getByRole('listitem')).toHaveCount(2);
        await move(
            page,
            entries.getByRole('listitem').filter({ hasText: 'Portada.png' }),
            page
                .getByRole('treeitem', { name: 'Raíz de la marca', exact: true })
                .getByText('Raíz de la marca', { exact: true }),
            'Raíz de la marca',
            isMobile,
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

    function seedResources() {
        artisan(
            '$b=App\\Models\\Brand::withoutUserScope()->where("uuid","' +
                brand +
                '")->firstOrFail(); ' +
                'foreach(["Alba"=>"image","Bosque"=>"image","Canto"=>"audio","Dunas"=>"video"] as $name=>$kind){' +
                '$m=App\\Models\\MediaAsset::factory()->create(["user_id"=>$b->user_id,"original_name"=>$name,"kind"=>$kind,"width"=>160,"height"=>100]);' +
                'App\\Models\\Studio\\StudioAsset::create(["user_id"=>$b->user_id,"brand_id"=>$b->id,"media_asset_id"=>$m->id]);' +
                'if($name==="Alba"){app(App\\Services\\Studio\\StudioService::class)->createFromImage(App\\Models\\User::findOrFail($b->user_id),$b,$m->id);}}',
        );
    }

    test('búsqueda, detalle audiovisual, códec y foco', async ({ page }) => {
        const fixture = (args: string[]) =>
            execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', ...args, 'pipe:1'], {
                timeout: 20000,
                windowsHide: true,
            });
        await page.goto(base);
        const uploader = page.getByLabel('Seleccionar archivos');
        await uploader.setInputFiles([
            {
                name: 'Canto.mp3',
                mimeType: 'audio/mpeg',
                buffer: fixture(['sine=frequency=440:duration=1', '-f', 'mp3']),
            },
            {
                name: 'Dunas.mp4',
                mimeType: 'video/mp4',
                buffer: fixture([
                    'color=blue:size=64x64:rate=10:duration=1',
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
                ]),
            },
        ]);
        await expect(page.getByRole('list', { name: 'Archivos' }).getByRole('listitem')).toHaveCount(2);
        const search = page.getByRole('searchbox', { name: 'Buscar por nombre' });
        for (const [name, tag] of [
            ['Canto.mp3', 'audio'],
            ['Dunas.mp4', 'video'],
        ]) {
            await search.fill(name);
            const files = page.getByRole('list', { name: 'Archivos' });
            await expect(files.getByRole('listitem')).toHaveCount(1);
            await expect(files.getByRole('listitem')).toContainText(name);
            const open = files.getByRole('button', { name, exact: true });
            await open.click();
            const panel = page.getByRole('dialog', { name });
            await expect(panel.locator(tag + '[controls]')).toBeVisible();
            const player = panel.locator(tag);
            await expect.poll(() => player.evaluate((el) => (el as HTMLMediaElement).duration)).toBeGreaterThan(0);
            await player.evaluate(async (el) => {
                const media = el as HTMLMediaElement;
                media.muted = true;
                await media.play();
            });
            await expect.poll(() => player.evaluate((el) => (el as HTMLMediaElement).currentTime)).toBeGreaterThan(0);
            const mediaUrl = await player.evaluate((el) => (el as HTMLMediaElement).currentSrc);
            await player.evaluate((el) => {
                (el as HTMLMediaElement).src = 'data:application/octet-stream;base64,AQID';
            });
            await expect(panel.getByRole('status')).toContainText('códec');
            if (tag === 'audio') {
                const path = new URL(mediaUrl).pathname;
                await page.route(
                    (url) => url.pathname === path,
                    (route) => route.fulfill({ status: 404, body: '' }),
                );
                await player.evaluate((el, url) => {
                    (el as HTMLMediaElement).src = url;
                }, mediaUrl + '?missing=1');
                await expect(panel.getByRole('status')).toContainText('conexión');
            }
            await expectNoOverflow(page);
            await page.keyboard.press('Escape');
            await expect(open).toBeFocused();
        }
    });

    test('combina tipo, uso y origen y recupera la vista vacía', async ({ page }) => {
        seedResources();
        await page.goto(base);
        await expect(page.getByLabel('Buscar por nombre', { exact: true })).toBeVisible();
        await expect(page.getByLabel('Orden', { exact: true })).toHaveValue('recent');
        await page.getByLabel('Tipo', { exact: true }).selectOption('image');
        await page.getByText('Más filtros', { exact: true }).click();
        for (const label of ['Desde', 'Hasta', 'Tamaño mínimo (MB)', 'Tamaño máximo (MB)']) {
            await expect(page.getByLabel(label, { exact: true })).toBeVisible();
        }
        await page.getByLabel('Sin usar', { exact: true }).check();
        const files = page.getByRole('list', { name: 'Archivos' });
        await expect(files.getByRole('listitem')).toHaveCount(1);
        await expect(files).toContainText('Bosque');
        await page.getByLabel('Exportado del Estudio', { exact: true }).check();
        await expect(page.getByRole('heading', { name: 'No hay coincidencias' })).toBeVisible();
        await page.getByRole('button', { name: 'Mostrar todos los archivos' }).click();
        await expect(page.getByLabel('Tipo', { exact: true })).toHaveValue('');
        await expect(page.getByLabel('Sin usar', { exact: true })).not.toBeChecked();
        await expect(page.getByLabel('Exportado del Estudio', { exact: true })).not.toBeChecked();
        await expect(files.getByRole('listitem')).toHaveCount(4);
        await expectNoOverflow(page);
    });

    test('selección por teclado, conflicto parcial y apertura del Estudio', async ({ page }) => {
        seedResources();
        await page.goto(base);
        const select = page.getByRole('button', { name: 'Seleccionar Alba', exact: true });
        const previous = page.getByRole('button', { name: 'Seleccionar Bosque', exact: true });
        await previous.click();
        await previous.press('Enter');
        await expect(previous).toHaveAttribute('aria-pressed', 'false');
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await previous.press('Enter');
        await expect(page.getByRole('toolbar', { name: 'Acciones de selección' })).toBeVisible();
        await previous.press('Shift+ArrowRight');
        await expect(select).toBeFocused();
        await expect(select).toHaveAttribute('aria-pressed', 'true');
        await expect(previous).toHaveAttribute('aria-pressed', 'true');
        await select.press('Escape');
        await expect(select).toHaveAttribute('aria-pressed', 'false');
        await select.press('Control+a');
        await select.press('Meta+Backspace');
        await page.getByRole('dialog').getByRole('button', { name: 'Confirmar' }).click();
        await expect(page.getByRole('status').filter({ hasText: '3 archivos quitados.' })).toBeVisible();
        await expect(page.getByRole('alert').filter({ hasText: '1 archivo no ha cambiado:' })).toBeAttached();
        await expect(page.getByRole('list', { name: 'Archivos sin cambiar' })).toContainText('diseño');
        await expect(select).toBeFocused();
        await select.press('F2');
        const rename = page.getByRole('dialog').getByLabel('Nombre');
        await rename.press('Control+a');
        await expect(rename).toHaveValue('Alba');
        await rename.press('Escape');
        const panel = await detail(page, 'Alba');
        await expect(panel.getByRole('listitem').filter({ hasText: 'Diseño' })).toContainText('Alba');
        await page.route('**/resources/batch', (r) =>
            r.fulfill({ status: 503, json: { message: 'Servicio temporalmente no disponible' } }),
        );
        await panel.getByRole('button', { name: 'Usar en publicación' }).click();
        await expect(panel.getByRole('alert')).toContainText('Servicio temporalmente no disponible');
        await expect.poll(() => panel.evaluate((el) => el.contains(document.activeElement))).toBe(true);
        await panel.getByRole('button', { name: 'Crear diseño con esta imagen' }).click();
        await expect(page).toHaveURL(/\/studio\/designs\/[^/?]+/);
    });

    test('el compositor recibe la selección en el orden de clic', async ({ page }) => {
        seedResources();
        await page.goto(base);
        await page.getByRole('button', { name: 'Seleccionar Bosque', exact: true }).click();
        await page.getByRole('button', { name: 'Seleccionar Alba', exact: true }).click();
        await page.getByRole('button', { name: 'Usar en publicación' }).click();
        await expect(page).toHaveURL(/\/posts\/create\?/);
        const attachments = postMediaSection(page);
        await expect(attachments.getByRole('listitem').nth(0)).toContainText('Bosque');
        await expect(attachments.getByRole('listitem').nth(1)).toContainText('Alba');
        await expectNoOverflow(page);
    });

    test('mueve la selección entera, busca en toda la marca y conserva el filtro al recargar', async ({ page, isMobile }) => {
        seedResources();
        await page.goto(base);
        await folder(page, 'Campañas');
        const files = page.getByRole('list', { name: 'Archivos', exact: true });
        for (const name of ['Alba', 'Bosque']) await page.getByRole('button', { name: 'Seleccionar ' + name, exact: true }).click();
        const destination = page.getByRole('list', { name: 'Subcarpetas' }).getByRole('button', { name: /^Campañas/ });
        await move(page, files.getByRole('listitem').filter({ hasText: 'Alba' }), destination, 'Raíz de la marca / Campañas', isMobile);
        await expect(page.getByRole('status').filter({ hasText: '2 archivos movidos.' })).toBeVisible();
        await expect(files.getByRole('listitem')).toHaveCount(2);
        await expect(destination).toContainText('2 archivos');
        await destination.click();
        await expect(files.getByRole('listitem')).toHaveCount(2);
        await page.getByRole('searchbox').fill('a');
        await expect(page.getByRole('heading', { name: 'Resultados en toda la marca' })).toBeVisible();
        await expect(files.getByRole('listitem')).toHaveCount(3);
        await page.getByRole('button', { name: 'Solo en Campañas' }).click();
        await expect(files.getByRole('listitem')).toHaveCount(1);
        await expect(page).toHaveURL(/folder_id=.*search=a|search=a.*folder_id=/);
        await page.reload();
        await expect(page.getByRole('searchbox')).toHaveValue('a');
        await expect(files.getByRole('listitem')).toHaveCount(1);
        await expectNoOverflow(page);
    });

    for (const context of ['compositor', 'Identidad', 'Estudio']) {
        test(context + ' busca, pagina y elige por teclado en la misma subcarpeta', async ({ page }) => {
            await page.goto(base);
            await folder(page, 'Campañas');
            await page.getByRole('treeitem', { name: 'Campañas', exact: true }).press('Enter');
            await folder(page, 'Verano');
            artisan(
                '$b=App\\Models\\Brand::withoutUserScope()->where("uuid","' + brand + '")->firstOrFail();' +
                '$folder=App\\Models\\ResourceFolder::ownedBy($b->user_id)->where("brand_id",$b->id)->where("name","Verano")->firstOrFail();' +
                'foreach(range(1,50) as $i){ $m=App\\Models\\MediaAsset::factory()->create(["user_id"=>$b->user_id,"original_name"=>sprintf("Cartel-%02d.jpg",$i)]);' +
                'App\\Models\\Studio\\StudioAsset::create(["user_id"=>$b->user_id,"brand_id"=>$b->id,"media_asset_id"=>$m->id,"folder_id"=>$folder->id]); }',
            );
            let opener;
            if (context === 'Estudio') {
                await page.goto('/studio?brand_id=' + brand);
                await page.getByRole('button', { name: 'Nuevo diseño', exact: true }).click();
                const create = page.getByRole('dialog', { name: 'Nuevo diseño' });
                await create.getByLabel('Nombre', { exact: true }).fill('Verano');
                await create.getByRole('button', { name: 'Crear diseño' }).click();
                await page.getByRole('tab', { name: 'Recursos', exact: true }).click();
            } else if (context === 'Identidad') {
                await page.goto('/brands/' + brand + '?tab=identity');
                opener = page.getByRole('group', { name: 'Logotipos de marca' }).getByRole('button', { name: 'Elegir de Recursos' });
                await opener.click();
            } else {
                await page.goto('/brands/' + brand + '/posts/create');
                await page.getByRole('button', { name: 'Añadir archivos', exact: true }).click();
                opener = page.getByRole('button', { name: 'Elegir de Recursos', exact: true });
                await opener.click();
            }
            const picker = context === 'Estudio'
                ? page.getByRole('tabpanel', { name: 'Recursos', exact: true })
                : page.getByRole('dialog', { name: 'Elegir de Recursos' });
            const campaign = picker.getByRole('treeitem', { name: 'Campañas', exact: true });
            await campaign.focus();
            await campaign.press('ArrowRight');
            await campaign.press('ArrowRight');
            const summer = picker.getByRole('treeitem', { name: 'Verano', exact: true });
            await expect(summer).toBeFocused();
            await summer.press('Enter');
            await expect(summer).toHaveAttribute('aria-selected', 'true');
            const kind = picker.getByLabel('Tipo', { exact: true });
            const values = await kind.locator('option').evaluateAll(options => options.map(o => (o as HTMLOptionElement).value));
            expect(values).toEqual(context === 'Estudio' ? ['', 'image', 'video', 'audio'] : context === 'Identidad' ? ['image'] : ['', 'image', 'video']);
            await picker.getByLabel(context === 'Estudio' ? 'Subir recursos de marca' : 'Subir archivos a la carpeta').setInputFiles({
                name: 'Cartel-Z.png', mimeType: 'image/png', buffer: readFileSync('tests/Fixtures/images/astronaut.png'),
            });
            await expect(picker.getByRole('list', { name: 'Subidas' })).toContainText('Listo');
            await picker.getByLabel('Orden', { exact: true }).selectOption('name');
            const searched = page.waitForResponse(r => r.url().includes('search=Cartel') && r.ok());
            await picker.getByRole('searchbox').fill('Cartel');
            await searched;
            const choose = picker.getByRole('button', { name: (context === 'compositor' ? 'Seleccionar' : 'Añadir') + ' Cartel-Z.png', exact: true });
            await expect(choose).toHaveCount(0);
            await picker.getByRole('button', { name: 'Cargar más' }).press('Enter');
            await expect(choose).toBeVisible();
            await expectNoOverflow(page);
            await choose.press('Enter');
            if (context === 'compositor') await picker.getByRole('button', { name: 'Añadir 1 archivo', exact: true }).press('Enter');
            if (opener) await expect(opener).toBeFocused();
            if (context === 'compositor') await expect(postMediaSection(page)).toContainText('Cartel-Z.png');
            if (context === 'Identidad') await expect(page.getByRole('group', { name: 'Logotipos de marca' })).toContainText('Cartel-Z.png');
            if (context === 'Estudio') {
                await expect(page.getByTestId('studio-layer')).toContainText('Cartel-Z.png');
                await page.getByRole('button', { name: 'Guardar ahora', exact: true }).click();
                await expect(page.getByTestId('studio-save-status')).toHaveText('Guardado');
                await page.reload();
                await expect(page.getByTestId('studio-layer')).toHaveCount(1);
            }
        });
    }

    test('el compositor y el panel del Estudio consultan la misma URL de Recursos con los mismos filtros', async ({ page }) => {
        const queries: URL[] = [];
        for (const scope of ['picker', 'studio']) {
            if (scope === 'picker') {
                await page.goto('/brands/' + brand + '/posts/create');
                await page.getByRole('button', { name: 'Añadir archivos', exact: true }).click();
                await page.getByRole('button', { name: 'Elegir de Recursos', exact: true }).click();
            } else {
                await page.goto('/studio?brand_id=' + brand);
                await page.getByRole('button', { name: 'Nuevo diseño', exact: true }).click();
                await page.getByRole('dialog', { name: 'Nuevo diseño' }).getByRole('button', { name: 'Crear diseño' }).click();
                await page.getByRole('tab', { name: 'Recursos', exact: true }).click();
            }
            const panel = scope === 'picker' ? page.getByRole('dialog', {name: 'Elegir de Recursos'}) : page.getByRole('tabpanel', {name: 'Recursos'});
            await panel.getByLabel('Tipo', {exact: true}).selectOption('image');
            const query = page.waitForResponse(r => new URL(r.url()).searchParams.get('search') === 'Cartel' && r.ok());
            await panel.getByRole('searchbox').fill('Cartel');
            const url = new URL((await query).url());
            expect(url.pathname).toBe('/brands/' + brand + '/resources');
            expect(Object.fromEntries(url.searchParams)).toEqual({scope, kind: 'image', search: 'Cartel'});
            url.searchParams.delete('scope');
            queries.push(url);
        }
        expect(queries[0].href).toBe(queries[1].href);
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
        await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
        await expect(files).toHaveCount(100);
        await page.goto('/brands/' + brand + '/posts/create');
        await page.getByRole('button', { name: 'Añadir archivos', exact: true }).click();
        await page.getByRole('button', { name: 'Elegir de Recursos', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Elegir de Recursos' });
        await expect(dialog.getByRole('list', { name: 'Archivos de la carpeta' }).getByRole('listitem')).toHaveCount(50);
        await dialog.getByRole('button', { name: 'Cargar más' }).click();
        await expect(dialog.getByRole('list', { name: 'Archivos de la carpeta' }).getByRole('listitem')).toHaveCount(100);
        expect(new Set(await dialog.getByRole('list', { name: 'Archivos de la carpeta' }).getByRole('listitem').allTextContents()).size).toBe(100);
        await expectNoOverflow(page);
    });
});
