import fs from 'node:fs';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { expect, test, type Page, type TestInfo } from '@playwright/test';
import {
    artisan,
    cleanCanvaMedia,
    cleanComposerBrands,
    e2eUser,
    expectNoOverflow,
    loginAs,
    postMediaSection,
    seedComposerBrand,
    stamp,
} from './helpers';
import { runRoot } from './isolated/runtime';

async function openNewDesign(page: Page, brandId: string, name: string) {
    await page.goto(`/studio?brand_id=${brandId}`);
    await page.getByRole('button', { name: 'Nuevo diseño', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Nuevo diseño' });
    await dialog.getByLabel('Nombre', { exact: true }).fill(name);
    await dialog.getByRole('button', { name: 'Crear diseño', exact: true }).click();
    await expect(page).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
    await expect(page.getByLabel('Nombre del diseño')).toHaveValue(name);
}

async function capture(page: Page, info: TestInfo, name: string) {
    await info.attach(name, { body: await page.screenshot({ fullPage: true }), contentType: 'image/png' });
}

test.describe('Flujos compartidos', { tag: '@responsive' }, () => {
    test('E2E-41 · puentes · actualizar la publicación desde su diseño', async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `bridge-post-${stamp()}-${info.project.name}`);
        try {
            await loginAs(page, owner);
            await openNewDesign(page, brand.id, 'Diseño vinculado');
            const designPath = new URL(page.url()).pathname;
            await page.getByRole('button', { name: 'Usar en publicación', exact: true }).click();
            await expect(page).toHaveURL(/\/posts\/[a-f0-9-]{36}\/edit$/);
            const postPath = new URL(page.url()).pathname;
            const thumbnail = page.locator('aside img');
            await expect(thumbnail).toBeVisible();
            const firstPreview = await thumbnail.getAttribute('src');
            await capture(page, info, 'publicación-antes-de-reexportar');

            const edit = page.getByRole('link', { name: 'Editar en el Estudio' });
            await expect(edit).toBeVisible();
            await edit.click();
            const action = page.getByRole('button', { name: 'Actualizar publicación', exact: true });
            await expect(action).toBeEnabled();
            const returned = new URL(page.url());
            expect(returned.pathname).toBe(designPath);
            expect(returned.searchParams.get('brand_id')).toBe(String(brand.id));
            await page.getByRole('button', { name: 'Añadir texto', exact: true }).click();
            await page.getByRole('tab', { name: 'Propiedades', exact: true }).click();
            await page.getByLabel('Contenido del texto', { exact: true }).fill('Segunda versión');
            await action.click();
            const exportDialog = page.getByRole('dialog', { name: 'Exportar diseño' });
            const registration = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/exports'),
            );
            const update = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    /\/studio\/exports\/[a-f0-9-]{36}\/post$/.test(new URL(response.url()).pathname),
            );
            await exportDialog.getByRole('button', { name: 'Actualizar publicación', exact: true }).click();
            const exported = await (await registration).json();
            const response = await update;
            expect(response.status()).toBe(200);
            expect((await response.json()).post.edit_url).toBe(postPath);

            await expect(page).toHaveURL((url) => url.pathname === postPath);
            await expect(thumbnail).not.toHaveAttribute('src', firstPreview!);
            await expect(thumbnail).toHaveAttribute('src', new RegExp(`/media/${exported.export.media_ids[0]}(?:/|$)`));
            await expect(page.getByRole('button', { name: 'Quitar el archivo 1', exact: true })).toHaveCount(1);
            await capture(page, info, 'publicación-reexportada');

            const postId = postPath.match(/\/posts\/([a-f0-9-]{36})\/edit$/)?.[1];
            expect(postId).toMatch(/^[a-f0-9-]{36}$/);
            artisan(
                String.raw`App\Models\Post::withoutUserScope()->where('brand_id', App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail()->id)->where('uuid', '${postId}')->firstOrFail()->forceFill(['status' => 'publicada'])->save();`,
            );
            await page.getByRole('link', { name: 'Editar en el Estudio' }).click();
            await page.getByRole('button', { name: 'Actualizar publicación', exact: true }).click();
            const publishedAttempt = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    /\/studio\/exports\/[a-f0-9-]{36}\/post$/.test(new URL(response.url()).pathname),
            );
            await exportDialog.getByRole('button', { name: 'Actualizar publicación', exact: true }).click();
            expect((await publishedAttempt).status()).toBe(422);
            await expect(exportDialog.getByRole('alert')).toContainText(
                'La publicación ya se ha publicado o se está publicando',
            );
            const failedExportPath = new URL((await publishedAttempt).url()).pathname;
            const draftAttempt = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' && new URL(response.url()).pathname === failedExportPath,
            );
            const recovery = exportDialog.getByRole('button', {
                name: 'Crear borrador con esta exportación',
                exact: true,
            });
            await expect(recovery).toBeFocused();
            await recovery.click();
            const draft = await draftAttempt;
            expect(draft.status()).toBe(201);
            expect(draft.request().postDataJSON()).toEqual({});
            const draftPath = (await draft.json()).post.edit_url;
            expect(draftPath).not.toBe(postPath);
            await expect(page).toHaveURL((url) => url.pathname === draftPath);
            await expect(page.getByRole('link', { name: 'Editar en el Estudio' })).toBeVisible();
        } finally {
            cleanComposerBrands(owner.email);
        }
    });

    test('E2E-42 · puentes · importar Canva dos veces y conservar un recurso', async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        const canvaFlag = path.join(runRoot, 'canva-on');
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `bridge-canva-${stamp()}-${info.project.name}`);
        fs.writeFileSync(canvaFlag, 'Canva falso');
        try {
            await loginAs(page, owner);
            artisan(String.raw`$brand = App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail();
                App\Models\Canva\CanvaConnection::create(['user_id' => $brand->user_id, 'brand_id' => $brand->id,
                    'access_token' => 'e2e-canva-access', 'refresh_token' => 'e2e-canva-refresh', 'expires_at' => now()->addHour(),
                    'scopes' => config('services.canva.scopes'), 'capabilities' => [], 'capabilities_at' => now(), 'status' => 'active']);`);
            await openNewDesign(page, brand.id, 'Recursos importados');
            const designPath = new URL(page.url()).pathname;
            const resource = page.getByRole('button', { name: 'Añadir Rebajas E2E.png', exact: true });
            await page.getByRole('tab', { name: 'Recursos', exact: true }).click();
            await expect(resource).toHaveCount(0);
            await capture(page, info, 'recursos-antes-de-importar');

            for (let attempt = 0; attempt < 2; attempt++) {
                await page.goto(`/brands/${brand.id}/canva`);
                const start = page.waitForResponse(
                    (response) =>
                        response.request().method() === 'POST' &&
                        new URL(response.url()).pathname.endsWith('/canva/exports'),
                );
                await page
                    .getByTestId('canva-design-DAFe2eRebaj1')
                    .getByRole('button', { name: 'Exportar a Recursos' })
                    .click();
                const { job } = await (await start).json();
                const card = page.getByTestId(`canva-job-${job.id}`);
                await expect(card.getByRole('status')).toHaveText('En cola');
                expect(
                    artisan(
                        String.raw`for ($i = 0; $i < 40 && ($job = Illuminate\Support\Facades\Queue::connection('database')->pop('media')); $i++) { $job->fire(); } echo 'QUEUE:done';`,
                    ),
                ).toContain('QUEUE:done');
                await expect(card.getByRole('status')).toHaveText('Listo', { timeout: 20_000 });
                await page.goto(designPath);
                await page.getByRole('tab', { name: 'Recursos', exact: true }).click();
                await expect(resource).toBeVisible();
                await expect(resource).toHaveCount(1);
            }
            await capture(page, info, 'recursos-después-de-reimportar');
        } finally {
            fs.rmSync(canvaFlag, { force: true });
            cleanCanvaMedia(owner.email);
            cleanComposerBrands(owner.email);
        }
    });

    test('T-101 · restablecer un destino y volver a personalizarlo conserva el origen', async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `restore-studio-media-${stamp()}`);
        try {
            await loginAs(page, owner);
            await openNewDesign(page, brand.id, 'Diseño para una red');
            await page.getByRole('button', { name: 'Usar en publicación', exact: true }).click();
            await expect(page).toHaveURL(/\/posts\/[a-f0-9-]{36}\/edit$/);
            const postPath = new URL(page.url()).pathname;
            const postId = postPath.match(/\/posts\/([a-f0-9-]{36})\/edit$/)?.[1];
            const ids = JSON.parse(
                artisan(String.raw`
                $post = App\Models\Post::withoutUserScope()->where('uuid', '${postId}')->firstOrFail();
                $account = App\Models\SocialAccount::withoutUserScope()->where('brand_id', App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail()->id)->where('network', 'facebook')->sole();
                app(App\Services\PostService::class)->update($post->user, $post, ['media' => $post->media->modelKeys(), 'targets' => [
                    ['account_id' => $account->id, 'content_type' => 'facebook_photo']
                ]]);
                echo json_encode(['account' => $account->uuid, 'origin' => $post->design_export_id]);
            `),
            );
            await page.reload();
            await page.getByRole('button', { name: 'Editar por red', exact: true }).click();
            await page.getByTestId(`tab-${ids.account}`).click();
            await page.getByTestId('target-media-customize').click();
            await page.getByTestId('target-media-reset').click();
            await page.getByTestId('target-media-customize').click();
            const saved = page.waitForResponse(
                (response) =>
                    response.request().method() === 'PUT' &&
                    new URL(response.url()).pathname === postPath.replace(/\/edit$/, ''),
            );
            await page.getByRole('button', { name: 'Más acciones de publicación', exact: true }).click();
            await page.getByRole('menuitem', { name: 'Guardar borrador', exact: true }).click();
            expect((await saved).status()).toBe(303);
            await expect(page.getByRole('status').filter({ hasText: 'Borrador guardado.' })).toBeVisible();
            const origin = artisan(String.raw`
                echo json_encode(App\Models\Post::withoutUserScope()->where('uuid', '${postId}')->firstOrFail()->targets()->sole()->mediaItems()->sole()->design_export_id);
            `);
            expect(JSON.parse(origin)).toBe(ids.origin);
        } finally {
            cleanComposerBrands(owner.email);
        }
    });

    test('T-106 · biblioteca · subir desde el compositor y elegir el mismo archivo', async ({
        page,
        context,
    }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `shared-upload-${stamp()}-${info.project.name}`);
        try {
            await loginAs(page, owner);
            await page.goto(`/brands/${brand.id}/posts/create`);
            await page.getByRole('button', { name: 'Añadir archivos' }).click();
            const composerFile = page.getByLabel('Subir desde el dispositivo');
            const assetPath = `/brands/${brand.id}/posts/resources`;
            let failFirstLink!: () => void;
            const pendingLink = new Promise<void>((resolve) => {
                failFirstLink = resolve;
            });
            await page.route(
                `**${assetPath}`,
                async (route) => {
                    await pendingLink;
                    await route.fulfill({ status: 503, json: { message: 'Temporalmente no disponible' } });
                },
                { times: 1 },
            );
            const firstAttempt = page.waitForRequest(
                (request) => request.method() === 'POST' && new URL(request.url()).pathname === assetPath,
            );
            try {
                await composerFile.setInputFiles({
                    name: 'imagen-del-compositor.png',
                    mimeType: 'image/png',
                    buffer: fs.readFileSync(path.resolve('tests/Fixtures/images/astronaut.png')),
                });
                await firstAttempt;
                await expect(composerFile).toBeEnabled();
                await expect(page.getByTestId('uploading-note')).toHaveCount(0);
            } finally {
                failFirstLink();
            }
            const linked = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname === assetPath &&
                    response.status() === 201,
            );
            await page
                .getByRole('button', { name: 'Reintentar añadir a Recursos imagen-del-compositor.png', exact: true })
                .click();
            const attachment = await linked;
            expect(attachment.status()).toBe(201);
            const { asset } = await attachment.json();
            const repeated = await page.evaluate(
                async ({ assetPath, id }) => {
                    const token = decodeURIComponent(
                        (document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '',
                    );
                    const response = await fetch(assetPath, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-XSRF-TOKEN': token,
                        },
                        body: JSON.stringify({ media_id: id }),
                    });
                    return { status: response.status, id: (await response.json()).asset?.id };
                },
                { assetPath, id: asset.id },
            );
            expect(repeated).toEqual({ status: 201, id: asset.id });
            await expect(page.getByRole('button', { name: 'Quitar el archivo 1', exact: true })).toHaveCount(1);

            artisan(String.raw`Illuminate\Support\Facades\Artisan::call('queue:work', ['connection'=>'database','--queue'=>'media','--stop-when-empty'=>true,'--tries'=>1,'--sleep'=>0]);`);
            const editor = await context.newPage();
            try {
                await openNewDesign(editor, brand.id, 'Imagen del compositor');
                await editor.getByRole('tab', { name: 'Recursos', exact: true }).click();
                const resource = editor.getByRole('button', { name: 'Añadir imagen-del-compositor.png', exact: true });
                await expect(resource).toHaveCount(1);
                await expect(resource.locator('img')).toHaveAttribute('src', new RegExp(`/assets/${asset.id}/thumbnail$`));
                await expect.poll(() => resource.locator('img').evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
                await capture(editor, info, 'recurso-subido-desde-el-compositor');
            } finally {
                await editor.close();
            }

            await page.getByRole('button', { name: 'Quitar el archivo 1', exact: true }).click();
            await page.getByRole('button', { name: 'Elegir de Recursos', exact: true }).click();
            const picker = page.getByRole('dialog', { name: 'Elegir de Recursos' });
            const item = picker.getByRole('button', { name: 'Seleccionar imagen-del-compositor.png', exact: true });
            await expect(item).toHaveCount(1);
            await item.click();
            await picker.getByRole('button', { name: 'Añadir 1 archivo', exact: true }).click();
            await expect(picker).toBeHidden();
            await expect(page.getByRole('button', { name: 'Quitar el archivo 1', exact: true })).toHaveCount(1);
            await capture(page, info, 'archivo-seleccionado-de-la-biblioteca');

            const openImage = async (source: Page) => {
                const newTab = source.waitForEvent('popup');
                await source
                    .getByRole('button', {
                        name: 'Abrir en el Estudio, imagen-del-compositor.png, abre en una pestaña nueva',
                        exact: true,
                    })
                    .click();
                const studio = await newTab;
                try {
                    await expect(studio).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
                    await expect(studio.getByLabel('Nombre del diseño')).toHaveValue('imagen-del-compositor.png');
                    await expect(studio.getByTestId('studio-layer')).toHaveCount(1);
                } finally {
                    await studio.close();
                }
            };
            const text = page.getByLabel('Texto', { exact: true });
            await text.fill('Borrador todavía sin guardar');
            const openInStudio = page.getByRole('button', {
                name: 'Abrir en el Estudio, imagen-del-compositor.png, abre en una pestaña nueva',
                exact: true,
            });
            await context.route(
                '**/studio/designs/from-image',
                async (route) => {
                    const form = new URLSearchParams(route.request().postData() ?? '');
                    form.set('media_id', '01938900-0000-7000-8000-000000000404');
                    await route.continue({ postData: form.toString() });
                },
                { times: 1 },
            );
            await openInStudio.focus();
            const popup = page.waitForEvent('popup');
            await openInStudio.click();
            const errorTab = await popup;
            try {
                await expect(errorTab).toHaveURL(new RegExp(`/brands/${brand.id}/studio/designs(?:[?#].*)?$`));
                await expect(errorTab.getByText('La imagen ya no está disponible.', { exact: true })).toBeVisible();
                await capture(errorTab, info, 'imagen-no-disponible-en-la-pestana-de-estudio');
            } finally {
                await errorTab.close();
            }
            await expect(text).toHaveValue('Borrador todavía sin guardar');
            if (info.project.name === 'desktop') await expect(openInStudio).toBeFocused();
            await expect(openInStudio).not.toHaveAttribute('aria-disabled', 'true');
            await openImage(page);
            await expect(text).toHaveValue('Borrador todavía sin guardar');
            await expect(page).toHaveURL(/\/posts\/create$/);
            await expect(page.getByRole('button', { name: 'Quitar el archivo 1', exact: true })).toHaveCount(1);

            artisan(String.raw`$b = App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail();
                app(App\Services\LibraryService::class)->store($b->user, $b, 'Plantilla con imagen', null, [App\Models\MediaAsset::withoutUserScope()->where('uuid', '${asset.id}')->firstOrFail()->id]);`);
            const library = await context.newPage();
            try {
                await library.goto(`/library?brand_id=${brand.id}`);
                await expect(library.getByText('Plantilla con imagen', { exact: true })).toBeVisible();
                await openImage(library);
            } finally {
                await library.close();
            }
        } finally {
            cleanComposerBrands(owner.email);
        }
    });

    test('T-106 · conserva como independiente un archivo del diseño que se vuelve a elegir', async ({ page }, info) => {
        test.skip(
            spawnSync('ffmpeg', ['-version'], { windowsHide: true }).error?.message.includes('ENOENT') === true,
            'El derivado del diseño exportado necesita ffmpeg.',
        );
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `reattach-design-${stamp()}-${info.project.name}`);
        try {
            await loginAs(page, owner);
            await openNewDesign(page, brand.id, 'Diseño para volver a adjuntar');
            const registration = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/exports'),
            );
            await page.getByRole('button', { name: 'Usar en publicación', exact: true }).click();
            await expect(page).toHaveURL(/\/posts\/[a-f0-9-]{36}\/edit$/);
            const postPath = new URL(page.url()).pathname;
            const mediaId = (await (await registration).json()).export.media_ids[0];
            expect(mediaId).toMatch(/^[a-f0-9-]{36}$/);
            const preview = `/media/${mediaId}/thumbnail`;
            const row = postMediaSection(page)
                .getByRole('listitem')
                .filter({ hasText: 'Diseño para volver a adjuntar-1.png' });
            const thumbnail = row.locator('img');
            await expect(row).toContainText('Generando vista previa…');
            await expect(thumbnail).toHaveCount(0);
            artisan(
                String.raw`Illuminate\Support\Facades\Artisan::call('queue:work', ['connection'=>'database','--queue'=>'media','--stop-when-empty'=>true,'--tries'=>1,'--sleep'=>0]);`,
            );
            await page.reload();
            await expect(thumbnail).toHaveAttribute('src', preview);
            await expect.poll(() => thumbnail.evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);
            await page.getByRole('button', { name: 'Añadir archivos' }).click();
            await expect(row).toContainText('Aún no está en Recursos');
            await row.getByRole('button', { name: 'Añadir a Recursos Diseño para volver a adjuntar-1.png' }).click();
            await expect(row).toContainText('Disponible en Recursos de la marca');
            await page.getByRole('button', { name: 'Quitar el archivo 1', exact: true }).click();
            await page.getByRole('button', { name: 'Elegir de Recursos', exact: true }).click();
            const picker = page.getByRole('dialog', { name: 'Elegir de Recursos' });
            await picker
                .getByRole('button', { name: 'Seleccionar Diseño para volver a adjuntar-1.png', exact: true })
                .click();
            await picker.getByRole('button', { name: 'Añadir 1 archivo', exact: true }).click();
            await expect(picker).toBeHidden();
            await expect(thumbnail).toHaveAttribute('src', preview);

            const saved = page.waitForResponse(
                (response) =>
                    response.request().method() === 'PUT' &&
                    new URL(response.url()).pathname === postPath.replace(/\/edit$/, ''),
            );
            await page.getByRole('button', { name: 'Más acciones de publicación', exact: true }).click();
            await page.getByRole('menuitem', { name: 'Guardar borrador', exact: true }).click();
            expect((await saved).status()).toBe(303);
            await expect(page.getByRole('status').filter({ hasText: 'Borrador guardado.' })).toBeVisible();

            const postId = postPath.split('/').at(-2);
            const lookup = String.raw`
                $asset = App\Models\MediaAsset::withoutUserScope()->where('uuid', '${mediaId}')->sole();
                $post = App\Models\Post::withoutUserScope()->where('uuid', '${postId}')->sole();
                $link = App\Models\Studio\StudioAsset::ownedBy($post->user_id)
                    ->where('brand_id', $post->brand_id)->where('media_asset_id', $asset->id);
            `;
            const provenance = String.raw`
                $pivot = Illuminate\Support\Facades\DB::table('post_media')
                    ->where('post_id', $post->id)->where('media_asset_id', $asset->id)->sole();
                echo json_encode([$pivot->design_export_id, $link->count()]);
            `;
            expect(JSON.parse(artisan(lookup + provenance))).toEqual([null, 1]);
            // Tras la retirada del vínculo, el adjunto independiente sigue disponible en la publicación.
            artisan(lookup + '$link->delete();');
            await page.reload();
            await expect(row).toContainText('Aún no está en Recursos');
            await expect(thumbnail).toHaveAttribute('src', preview);
            const response = await page.request.get(preview);
            expect(response.status()).toBe(200);
            expect(response.headers()['content-type']).toBe('image/jpeg');

            await page.getByRole('link', { name: 'Editar en el Estudio' }).click();
            await page.getByRole('button', { name: 'Actualizar publicación', exact: true }).click();
            const exportDialog = page.getByRole('dialog', { name: 'Exportar diseño' });
            const updated = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    /\/studio\/exports\/[a-f0-9-]{36}\/post$/.test(new URL(response.url()).pathname),
            );
            await exportDialog.getByRole('button', { name: 'Actualizar publicación', exact: true }).click();
            expect((await updated).status()).toBe(200);
            await expect(page).toHaveURL((url) => url.pathname === postPath);
            await expect(thumbnail).toHaveAttribute('src', preview);
            expect(JSON.parse(artisan(lookup + provenance))).toEqual([null, 0]);
            await expect(page.getByRole('button', { name: 'Quitar el archivo 1', exact: true })).toHaveCount(1);
        } finally {
            cleanComposerBrands(owner.email);
        }
    });

    test('T-106 · el reintento no recuperable enfoca el aviso y después el estado del adjunto', async ({
        page,
    }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `shared-upload-focus-${stamp()}`);
        try {
            await loginAs(page, owner);
            await page.goto(`/brands/${brand.id}/posts/create`);
            let attempts = 0;
            await page.route(`**/brands/${brand.id}/posts/resources`, async (route) => {
                if (route.request().method() !== 'POST') return route.fallback();
                attempts++;
                await route.fulfill({ status: attempts === 1 ? 503 : 419, json: { message: 'Vínculo de prueba' } });
            });
            await page.getByRole('button', { name: 'Añadir archivos' }).click();
            const uploader = page.getByLabel('Subir desde el dispositivo');
            await uploader.setInputFiles({
                name: 'aviso-de-vinculo.png',
                mimeType: 'image/png',
                buffer: fs.readFileSync(path.resolve('tests/Fixtures/images/astronaut.png')),
            });
            const retry = page.getByRole('button', {
                name: 'Reintentar añadir a Recursos aviso-de-vinculo.png',
                exact: true,
            });
            await retry.focus();
            await retry.click();
            const dismiss = page.getByRole('button', { name: 'Descartar aviso de aviso-de-vinculo.png', exact: true });
            await expect(dismiss).toBeFocused();
            await expect(retry).toHaveCount(0);
            await expect(page.getByRole('listitem').getByText(/sesión.*caduc/i)).toBeVisible();
            await dismiss.click();
            await expect(page.getByText('Adjunto al borrador · Aún no está en Recursos')).toBeFocused();
            await expect(page.getByRole('button', { name: 'Quitar el archivo 1', exact: true })).toHaveCount(1);
            expect(attempts).toBe(2);
        } finally {
            cleanComposerBrands(owner.email);
        }
    });
});

test.describe('Sistema de diseño y navegación del Estudio', { tag: '@responsive' }, () => {
    test('E2E-43 · Estudio y Planificación comparten acento y sus diálogos devuelven el foco', async ({
        page,
    }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `design-system-${stamp()}-${info.project.name}`);
        const primaryColor = (node: Element) => getComputedStyle(node).backgroundColor;

        try {
            await loginAs(page, owner);
            await page.goto(`/calendar?brand_id=${brand.id}`);
            const planningColor = await page
                .getByRole('tabpanel', { name: 'Semana', exact: true })
                .getByRole('link', { name: 'Crear publicación', exact: true })
                .evaluate(primaryColor);

            await page.goto(`/studio?brand_id=${brand.id}`);
            const create = page.getByRole('button', { name: 'Nuevo diseño', exact: true });
            expect(await create.evaluate(primaryColor)).toBe(planningColor);
            await create.focus();
            await page.keyboard.press('Enter');
            const studioModal = page.getByRole('dialog', { name: 'Nuevo diseño', exact: true });
            await expect(studioModal.and(page.locator('dialog:modal'))).toBeVisible();
            await capture(page, info, 'diálogo-del-estudio');
            await page.keyboard.press('Escape');
            await expect(studioModal).toHaveCount(0);
            await expect(create).toBeFocused();

            await page.goto(`/brands/${brand.id}/posts/create`);
            await page.getByRole('button', { name: /^Instagram: e2e Instagram/ }).click();
            const utm = page.getByRole('button', { name: /Enlace con UTM/ });
            await utm.focus();
            await page.keyboard.press('Enter');
            const composerModal = page.getByTestId('utm-modal');
            await expect(composerModal.and(page.locator('dialog:modal'))).toBeVisible();
            await capture(page, info, 'diálogo-del-compositor');
            await page.keyboard.press('Escape');
            await expect(composerModal).toHaveCount(0);
            await expect(utm).toBeFocused();
            await expect(page.locator('[class*="violet-"], [class*="indigo-"]')).toHaveCount(0);
        } finally {
            cleanComposerBrands(owner.email);
        }
    });

    test('E2E-44 · shell marca la sección activa y ubica Canva bajo Estudio', async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const brand = seedComposerBrand(owner.email, `studio-shell-${stamp()}-${info.project.name}`);
        const openMenu = async () => {
            const toggle = page.getByRole('button', { name: 'Abrir menú', exact: true });
            if ((await toggle.isVisible()) && (await toggle.getAttribute('aria-expanded')) === 'false')
                await toggle.click();
        };
        const currentLink = (name: string) =>
            page.getByRole('link', { name, exact: true }).and(page.locator('a[aria-current="page"]'));

        try {
            await loginAs(page, owner);
            await page.goto(`/studio?brand_id=${brand.id}`);
            await page.getByRole('main').getByRole('link', { name: 'Identidad de marca', exact: true }).click();
            await expect(page).toHaveURL(`/brands/${brand.id}?tab=identity`);
            await expect(currentLink('Identidad')).toHaveCount(1);
            await openMenu();
            await expect(currentLink('Identidad de marca')).toHaveCount(1);
            await expect(currentLink('Estudio')).toHaveCount(1);
            for (const [url, label] of [
                [`/studio/templates?brand_id=${brand.id}`, 'Plantillas de diseño'],
                [`/studio?brand_id=${brand.id}&archived=1`, 'Papelera de diseños'],
            ]) {
                await page.goto(url);
                await openMenu();
                await expect(currentLink(label)).toHaveCount(1);
                if (label === 'Papelera de diseños') await capture(page, info, 'papelera-activa');
            }

            const topNav = page.getByRole('navigation', { name: 'Módulos', exact: true });
            if (await topNav.isVisible()) {
                const labels = await topNav.getByRole('link').allTextContents();
                expect(labels.map((label) => label.trim()).indexOf('Estudio')).toBe(
                    labels.map((label) => label.trim()).indexOf('Planificación') + 1,
                );
            }
            await page.getByRole('link', { name: 'Canva', exact: true }).click();
            await expect(page).toHaveURL(`/brands/${brand.id}/canva`);
            await openMenu();
            await expect(currentLink('Canva')).toHaveCount(1);
            await expect(currentLink('Estudio')).toHaveCount(1);
            await capture(page, info, 'canva-en-estudio');
        } finally {
            cleanComposerBrands(owner.email);
        }
    });

    test('E2E-45 · shell alinea la marca de un diseño abierto y muestra la cabecera común', async ({ page }, info) => {
        const owner = e2eUser(info.project.name);
        cleanComposerBrands(owner.email);
        const first = seedComposerBrand(owner.email, `studio-first-${stamp()}-${info.project.name}`);
        const second = seedComposerBrand(owner.email, `studio-second-${stamp()}-${info.project.name}`);

        try {
            await loginAs(page, owner);
            await openNewDesign(page, second.id, 'Diseño de la segunda marca');
            const editPath = new URL(page.url()).pathname;

            await page.goto(`/studio?brand_id=${first.id}`);
            await expect(page.getByTestId('brand-switcher')).toContainText(first.name);
            await expect(page.getByRole('heading', { name: 'Estudio creativo', level: 1 })).toBeVisible();
            await page.goto(`${editPath}?brand_id=${first.id}`);
            await expect(page.getByTestId('brand-switcher')).toContainText(second.name);
            await expect(page.getByRole('heading', { name: 'Diseño de la segunda marca', level: 1 })).toBeVisible();
            const content = page.getByRole('main');
            await expect(content).toHaveClass(/\bw-full\b/);
            await expectNoOverflow(page);
            await capture(page, info, 'editor-y-marca-alineados');
        } finally {
            cleanComposerBrands(owner.email);
        }
    });
});

test(
    'E2E-46 · identidad editada en la marca llega a las dos IA y comparte su cuota',
    { tag: '@responsive' },
    async ({ page }, info) => {
        const user = {
            email: `e2e-identity-${stamp()}-${info.project.name}@example.test`,
            name: 'Identidad E2E',
            password: 'Prueba-Identidad-47!',
        };
        artisan(
            String.raw`App\Models\User::factory()->create(['email' => '${user.email}', 'name' => '${user.name}', 'password' => Illuminate\Support\Facades\Hash::make('${user.password}')]);`,
        );
        const brand = seedComposerBrand(user.email, `identity-${stamp()}-${info.project.name}`);
        const flag = path.join(runRoot, 'studio-ai-on');
        const trace = path.join(runRoot, 'ai-identity-capture');
        fs.writeFileSync(flag, '');
        fs.writeFileSync(trace, '');
        try {
            await loginAs(page, user);
            await page.goto(`/studio?brand_id=${brand.id}`);
            await page.getByRole('main').getByRole('link', { name: 'Identidad de marca', exact: true }).click();
            const kit = page.getByRole('region', { name: 'Identidad de marca', exact: true });
            const voice = 'Tono sereno con ejemplos breves';
            const guidelines = 'Describir el origen artesanal';
            await kit.getByLabel('Guía de estilo').fill(guidelines);
            await kit.getByLabel('Voz de la marca').fill(voice);
            await kit.getByRole('button', { name: 'Guardar identidad' }).click();
            await expect(kit.getByText('Identidad guardada.', { exact: true })).toBeVisible();
            await capture(page, info, 'identidad-guardada');

            await page.goto(`/brands/${brand.id}/posts/create`);
            const suggest = page.getByTestId('ai-suggest');
            await suggest.getByRole('button', { name: 'Sugerir texto' }).click();
            await expect(suggest.getByText('Te quedan 20 hoy')).toBeVisible();
            await suggest
                .getByLabel('¿De qué trata la publicación?', { exact: false })
                .fill('Nacimiento de la colección de cerámica');
            await suggest.getByRole('button', { name: 'Generar', exact: true }).click();
            await expect(suggest.getByRole('button', { name: 'Usar este texto, propuesta 1' })).toBeVisible();
            await expect(suggest.getByText('Te quedan 19 hoy')).toBeVisible();

            await openNewDesign(page, brand.id, 'Diseño con identidad');
            await page.getByRole('tab', { name: 'IA', exact: true }).click();
            const panel = page.getByRole('tabpanel', { name: 'IA', exact: true });
            await expect(panel.getByText('Quedan 19 peticiones hoy.')).toBeVisible();
            await panel.getByLabel('Brief para titulares y copies').fill('Lanzamiento visual de vajilla');
            await panel.getByRole('button', { name: 'Generar textos' }).click();
            await expect(panel.getByRole('list', { name: 'Textos propuestos' })).toBeVisible();
            await expect(panel.getByText('Quedan 18 peticiones hoy.')).toBeVisible();

            const calls = fs
                .readFileSync(trace, 'utf8')
                .trim()
                .split('\n')
                .map((line) => JSON.parse(line));
            expect(calls).toHaveLength(2);
            for (const [index, brief] of [
                'Nacimiento de la colección de cerámica',
                'Lanzamiento visual de vajilla',
            ].entries()) {
                const captured = `${calls[index].system}\n${calls[index].content}`;
                expect(captured).toContain(brief);
                expect(captured).toContain(voice);
                expect(captured).toContain(guidelines);
            }
            await capture(page, info, 'cuota-compartida-en-estudio');
        } finally {
            fs.rmSync(flag, { force: true });
            fs.rmSync(trace, { force: true });
            cleanComposerBrands(user.email);
        }
    },
);
