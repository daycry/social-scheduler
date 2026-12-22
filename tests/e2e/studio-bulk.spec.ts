import { expect, test, type Page } from '@playwright/test';
import { artisan, axeSeriousCritical, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, q, seedComposerBrand, stamp } from './helpers';

/** Marca con tres fotos y un diseño de dos textos y una imagen. */
function seedDesign(email: string, label: string) {
    const brand = seedComposerBrand(email, label);
    const out = artisan(
        String.raw`$u = App\Models\User::where('email', ${q(email)})->firstOrFail(); $b = App\Models\Brand::withoutUserScope()->where('uuid', ${q(brand.id)})->firstOrFail(); $ids = []; ` +
            String.raw`foreach (['muestra.jpg' => [120, 113, 108], 'pan.jpg' => [180, 83, 9], 'leche.jpg' => [3, 105, 161]] as $name => $c) { ` +
            String.raw`$im = imagecreatetruecolor(1200, 800); imagefill($im, 0, 0, imagecolorallocate($im, ...$c)); imagefilledellipse($im, 600, 400, 520, 520, imagecolorallocatealpha($im, 255, 255, 255, 60)); ` +
            String.raw`ob_start(); imagejpeg($im); $bytes = ob_get_clean(); ` +
            String.raw`$a = App\Models\MediaAsset::factory()->for($u)->create(['original_name' => $name, 'disk' => 'local', 'mime' => 'image/jpeg', 'width' => 1200, 'height' => 800, 'size' => strlen($bytes)]); ` +
            String.raw`Illuminate\Support\Facades\Storage::disk('local')->put($a->path, $bytes); app(App\Services\Studio\StudioAssets::class)->attach($u, $b, $a->id); $ids[] = $a->uuid; } ` +
            String.raw`$d = app(App\Services\Studio\StudioService::class)->create($u, $b, ['name' => 'Oferta semanal', 'document' => ['schema_version' => 1, 'width' => 1080, 'height' => 1080, 'pages' => [['id' => 'p1', 'name' => 'Uno', 'background' => '#fff7ed', 'duration' => 5, 'elements' => [` +
            String.raw`['id' => 'foto', 'type' => 'image', 'name' => 'Foto', 'x' => 0, 'y' => 0, 'width' => 1080, 'height' => 640, 'asset_id' => $ids[0]], ` +
            String.raw`['id' => 'titulo', 'type' => 'text', 'name' => 'Título', 'x' => 80, 'y' => 700, 'width' => 920, 'height' => 120, 'text' => 'Producto de la semana', 'fontSize' => 84, 'fontWeight' => 700, 'fill' => '#1c1917'], ` +
            String.raw`['id' => 'precio', 'type' => 'text', 'name' => 'Precio', 'x' => 80, 'y' => 860, 'width' => 920, 'height' => 100, 'text' => 'Desde {{precio}} €', 'fontSize' => 64, 'fill' => '#9a3412']]]]]]); echo 'DESIGN:' . $d->uuid;`,
    );
    return { brand, design: out.match(/DESIGN:([a-f0-9-]{36})/)![1] };
}

/**
 * Los trabajos del lote y sus renders, como haría el worker, hasta que no quede nada activo. La página sigue preguntando, pero su consulta
 * no llega al servidor mientras tanto: la base SQLite de las pruebas no admite que escriban los dos a la vez.
 */
async function work(page: Page) {
    const polling = /\/studio\/bulk\/[a-f0-9-]{36}$/;
    await page.route(polling, (route) => route.abort());
    artisan(
        String.raw`for ($i = 0; $i < 20 && App\Models\Studio\StudioBulkRun::withoutUserScope()->whereIn('status', App\Models\Studio\StudioBulkRun::ACTIVE)->exists(); $i++) { ` +
            String.raw`Illuminate\Support\Facades\DB::table('jobs')->whereIn('queue', ['studio', 'studio-render'])->whereNull('reserved_at')->update(['available_at' => time()]); ` +
            String.raw`Illuminate\Support\Facades\Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'studio,studio-render', '--stop-when-empty' => true, '--tries' => 1, '--timeout' => 100, '--sleep' => 0]); }`,
    );
    await page.unroute(polling);
}

const ROWS = 'Título\tPrecio\tFoto\tTexto\nPan de pueblo\t1,20\tpan.jpg\tRecién hecho\nLeche fresca\t0,95\tleche.jpg\tDe granja\nQueso curado\t9,50\tqueso.jpg\tCon premio';
const step = (page: Page, title: string) => expect(page.getByRole('heading', { level: 2, name: title })).toBeFocused();
const next = (page: Page) => page.getByTestId('bulk-next').click();

test.describe('Creación en lote', { tag: '@responsive' }, () => {
    test.afterEach(({}, info) => cleanComposerBrands(e2eUser(info.project.name).email));

    test('de una tabla pegada salen diseños y borradores; la fila con una imagen que no existe se corrige después sin repetir las demás', async ({ page }, info) => {
        test.setTimeout(240_000);
        const user = e2eUser(info.project.name);
        const { brand } = seedDesign(user.email, `lote-${stamp()}`);
        await loginAs(page, user);
        await page.goto(`/studio?brand_id=${brand.id}`);
        await page.getByRole('button', { name: 'Opciones de Oferta semanal' }).click();
        await page.getByRole('link', { name: 'Crear en lote' }).click();

        await expect(page.getByRole('heading', { level: 2, name: 'Trae los datos' })).toBeVisible();
        await next(page);
        await expect(page.getByRole('alert').filter({ hasText: 'Todavía no hay datos' })).toBeVisible();
        await page.getByTestId('bulk-table').fill(ROWS);
        await expect(page.getByTestId('bulk-table-summary')).toHaveText('3 filas y 4 columnas.');
        await expectNoOverflow(page);
        await next(page);

        await step(page, 'Elige qué cambia en cada diseño');
        await expect(page.getByLabel('Título', { exact: true })).toHaveValue('Título');
        await expect(page.getByLabel('precio', { exact: true })).toHaveValue('Precio');
        await expect(page.getByLabel('Foto', { exact: true })).toHaveValue('Foto');
        await page.getByLabel('Nombre de cada diseño').selectOption('Título');
        await expectNoOverflow(page);
        await next(page);

        await step(page, 'Publicaciones (opcional)');
        await page.getByTestId('bulk-publications').check();
        await next(page);
        await expect(page.getByText('Elige al menos una cuenta.')).toBeVisible();
        await page.getByRole('checkbox', { name: /e2e Facebook/ }).check();
        await page.getByLabel('Texto de la publicación').selectOption('Texto');
        await page.getByRole('radio', { name: /Cada ciertos días/ }).check();
        const start = new Date(Date.now() + 5 * 864e5).toISOString().slice(0, 10);
        await page.getByLabel('Primer día', { exact: true }).fill(start);
        await page.getByLabel('Hora', { exact: true }).fill('10:30');
        await expectNoOverflow(page);
        await next(page);

        await step(page, 'Revisa antes de crear');
        await expect(page.getByTestId('document-preview')).toHaveCount(2);
        await expect(page.getByTestId('bulk-problem-3')).toContainText('queso.jpg');
        await expect(page.getByTestId('bulk-create')).toHaveText('Crear 2 diseños y 2 borradores');
        await expect(page.getByTestId('bulk-left')).toContainText('1 fila se queda fuera');
        await expectNoOverflow(page);
        await axeSeriousCritical(page, 'lote: revisión');

        // Una recarga recupera el trabajo; volver atrás conserva lo elegido.
        page.once('dialog', (dialog) => dialog.accept());
        await page.reload();
        await expect(page.getByText('Hemos recuperado lo que tenías')).toBeVisible();
        await expect(page.getByTestId('bulk-create')).toBeEnabled();
        await page.getByRole('button', { name: 'Atrás', exact: true }).click();
        await expect(page.getByLabel('Primer día', { exact: true })).toHaveValue(start);
        await next(page);
        await expect(page.getByTestId('bulk-create')).toBeEnabled();
        await page.getByTestId('bulk-create').dblclick();

        await expect(page).toHaveURL(/\/studio\/bulk\/[a-f0-9-]{36}$/);
        await expect(page.getByTestId('bulk-item-3')).toContainText('Fallida');
        await work(page);
        await expect(page.getByTestId('bulk-progress')).toHaveText('2 de 3 filas listas · 1 con un problema', { timeout: 30_000 });
        await expect(page.getByTestId('bulk-item-1').getByRole('link', { name: 'Abrir el borrador de Pan de pueblo' })).toBeVisible();
        await expectNoOverflow(page);
        await axeSeriousCritical(page, 'lote: seguimiento');

        await page.getByRole('button', { name: 'Corregir la fila 3' }).click();
        await page.getByRole('button', { name: 'Elegir imagen para «Foto», fila 3' }).click();
        await page.getByRole('button', { name: 'Añadir muestra.jpg' }).click();
        await expect(page.getByTestId('bulk-item-3').getByLabel(/^Foto/)).toHaveValue('muestra.jpg');
        await expectNoOverflow(page);
        await page.getByRole('button', { name: 'Guardar y reintentar' }).click();
        await expect(page.getByTestId('bulk-item-3')).toContainText('Pendiente');
        await work(page);
        await expect(page.getByTestId('bulk-progress')).toHaveText('3 de 3 filas listas', { timeout: 30_000 });
        await expect(page.getByRole('heading', { level: 2, name: 'Terminado' })).toBeVisible();

        const state = JSON.parse(
            artisan(
                String.raw`$b = App\Models\Brand::withoutUserScope()->where('uuid', ${q(brand.id)})->firstOrFail(); $r = App\Models\Studio\StudioBulkRun::withoutUserScope()->where('brand_id', $b->id)->get(); ` +
                    String.raw`$p = App\Models\Post::withoutUserScope()->where('brand_id', $b->id)->with('media')->orderBy('scheduled_at')->get(); echo json_encode(['runs' => $r->count(), 'designs' => App\Models\Studio\Design::withoutUserScope()->where('folder_id', $r[0]->folder_id)->orderBy('name')->pluck('name'), 'posts' => $p->map(fn ($x) => [$x->status->value, $x->media->count(), $x->scheduled_at->timezone('Europe/Madrid')->format('H:i')])]);`,
            ),
        );
        expect(state).toEqual({ runs: 1, designs: ['Leche fresca', 'Pan de pueblo', 'Queso curado'], posts: Array(3).fill(['borrador', 1, '10:30']) });

        await page.getByRole('link', { name: 'Ver en el calendario' }).click();
        await expect(page).toHaveURL(/\/calendar/);
        await page.goBack();
        await expect(page.getByTestId('bulk-progress')).toHaveText('3 de 3 filas listas');
        await page.getByRole('link', { name: 'Volver a los lotes' }).click();
        await expect(page.getByRole('link', { name: /Oferta semanal \(lote\).*3 de 3 filas listas/ })).toBeVisible();
        await expectNoOverflow(page);
    });

    test('la revisión avisa de los textos que no caben y de la marca de agua, y no pierde lo escrito al guardar otra fila', async ({ page }, info) => {
        test.setTimeout(180_000);
        const user = e2eUser(info.project.name);
        const { brand, design } = seedDesign(user.email, `lote-revision-${stamp()}`);
        artisan(
            String.raw`$u = App\Models\User::where('email', ${q(user.email)})->firstOrFail(); $b = App\Models\Brand::withoutUserScope()->where('uuid', ${q(brand.id)})->firstOrFail(); ` +
                String.raw`$logo = App\Models\MediaAsset::ownedBy($u)->where('original_name', 'pan.jpg')->latest('id')->firstOrFail()->uuid; ` +
                String.raw`app(App\Services\Studio\StudioService::class)->updateKit($u, $b, ['logos' => [$logo], 'watermark' => ['enabled' => true, 'logo_id' => $logo]]);`,
        );
        await loginAs(page, user);
        await page.goto(`/studio/designs/${design}/bulk`);
        const long = 'Pan de masa madre con semillas de calabaza';
        await page.getByTestId('bulk-table').fill(`Título\tPrecio\tFoto\n${long}\t1\tpan.jpg\n${`${long} `.repeat(4)}\t2\tpan.jpg\nUno\t3\tuno.jpg\nDos\t4\tdos.jpg`);
        await next(page);
        await step(page, 'Elige qué cambia en cada diseño');
        await next(page);
        await step(page, 'Publicaciones (opcional)');
        await next(page);
        await step(page, 'Revisa antes de crear');

        await expect(page.getByTestId('bulk-problems')).toContainText('2 filas necesitan un cambio');
        await expect(page.getByTestId('bulk-warnings')).toContainText('El texto no cabe en «Título».');
        await expect(page.getByTestId('bulk-create')).toHaveText('Crear 2 diseños');
        await expect(page.getByTestId('bulk-watermark')).toContainText(`Se añadirá la marca de agua de ${brand.name}`);
        await expectNoOverflow(page);
        await axeSeriousCritical(page, 'lote: avisos de la revisión');

        const photo = (row: number) => page.getByTestId(`bulk-problem-${row}`).getByLabel(/^Foto/);
        await photo(3).fill('leche.jpg');
        await photo(4).fill('muestra.jpg');
        // Si la comprobación falla, la pantalla sigue como estaba, con todo lo escrito.
        await page.route('**/bulk/preview', (route) => route.abort());
        await page.getByTestId('bulk-problem-3').getByRole('button', { name: 'Guardar corrección' }).click();
        await expect(page.getByRole('alert').filter({ hasText: 'No se ha aplicado el cambio. No hay conexión con el servidor.' })).toBeVisible();
        await expect(page.getByTestId('bulk-problems')).toContainText('2 filas necesitan un cambio');
        await expect(photo(3)).toHaveValue('leche.jpg');
        await page.unroute('**/bulk/preview');
        await page.getByTestId('bulk-problem-3').getByRole('button', { name: 'Guardar corrección' }).click();
        await expect(page.getByTestId('bulk-problem-3')).toHaveCount(0);
        await expect(photo(4)).toHaveValue('muestra.jpg');
        // Quitar una fila anterior cambia el número de las demás, no lo escrito en ellas.
        await page.getByRole('button', { name: 'Quitar la fila 2' }).click();
        await expect(page.getByTestId('bulk-warnings')).toHaveCount(0);
        await expect(photo(3)).toHaveValue('muestra.jpg');

        await page.getByTestId('bulk-create').click();
        const confirm = page.getByTestId('confirm-dialog');
        await expect(confirm).toContainText('Lo que has escrito en la fila 3 no se usará');
        await confirm.getByRole('button', { name: 'Volver a la revisión' }).click();
        await page.getByTestId('bulk-problem-3').getByRole('button', { name: 'Guardar corrección' }).click();
        await expect(page.getByTestId('bulk-problems')).toHaveCount(0);
        await page.getByLabel('Añadir la marca de agua a las imágenes').click();
        await expect(page.getByTestId('bulk-watermark')).toContainText('Las imágenes saldrán sin marca de agua.');
        await expect(page.getByLabel('Añadir la marca de agua a las imágenes')).not.toBeChecked();
        await page.getByTestId('bulk-create').click();
        await expect(page).toHaveURL(/\/studio\/bulk\/[a-f0-9-]{36}$/);

        const run = JSON.parse(artisan(String.raw`$b = App\Models\Brand::withoutUserScope()->where('uuid', ${q(brand.id)})->firstOrFail(); $r = App\Models\Studio\StudioBulkRun::withoutUserScope()->where('brand_id', $b->id)->sole(); echo json_encode([$r->export['watermark'], $r->items()->pluck('status')]);`));
        expect(run).toEqual([false, ['pending', 'pending', 'pending']]);
    });

    test('todo el recorrido se hace con el teclado, y salir a medias pide confirmación', async ({ page }, info) => {
        test.setTimeout(120_000);
        const user = e2eUser(info.project.name);
        const { design } = seedDesign(user.email, `lote-teclado-${stamp()}`);
        await loginAs(page, user);
        await page.goto(`/studio/designs/${design}/bulk`);
        const reach = async (locator: ReturnType<Page['locator']>) => {
            for (let i = 0; i < 80 && !(await locator.evaluate((node) => node === document.activeElement)); i++) await page.keyboard.press('Tab');
            await expect(locator).toBeFocused();
        };
        await reach(page.getByTestId('bulk-table'));
        await page.keyboard.insertText('Título\tPrecio\nPan\t1,20\nLeche\t0,95');
        await reach(page.getByTestId('bulk-next'));
        await page.keyboard.press('Enter');
        await step(page, 'Elige qué cambia en cada diseño');

        await page.keyboard.press('Shift+Tab');
        await reach(page.getByRole('link', { name: 'Volver al diseño' }));
        await page.keyboard.press('Enter');
        const guard = page.getByTestId('unsaved-guard');
        await expect(guard).toContainText('sin guardar en este lote');
        await page.keyboard.press('Enter');
        await expect(guard).toHaveCount(0);

        for (const title of ['Publicaciones (opcional)', 'Revisa antes de crear']) {
            await reach(page.getByTestId('bulk-next'));
            await page.keyboard.press('Enter');
            await step(page, title);
        }
        await expect(page.getByTestId('bulk-create')).toHaveText('Crear 2 diseños');
        await reach(page.getByTestId('bulk-create'));
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/studio\/bulk\/[a-f0-9-]{36}$/);
        await reach(page.getByRole('button', { name: 'Cancelar', exact: true }));
        await page.keyboard.press('Enter');
        const dialog = page.getByRole('alertdialog').or(page.getByRole('dialog', { name: 'Cancelar el lote' }));
        await expect(dialog).toContainText('Se detendrá lo que falta (2 filas)');
        await reach(dialog.getByRole('button', { name: 'Cancelar el lote' }));
        await page.keyboard.press('Enter');
        await expect(page.getByTestId('bulk-progress')).toHaveText('0 de 2 filas listas · 2 canceladas');
        await expect(page.getByRole('button', { name: 'Reintentar 2 filas' })).toBeVisible();
    });

    test('un diseño con línea de tiempo explica por qué no admite lotes', async ({ page }, info) => {
        const user = e2eUser(info.project.name);
        const { design } = seedDesign(user.email, `lote-video-${stamp()}`);
        artisan(
            String.raw`$d = App\Models\Studio\Design::withoutUserScope()->where('uuid', ${q(design)})->firstOrFail(); $doc = $d->document; $doc['schema_version'] = 2; $doc['timeline'] = ['fps' => 24, 'audio_tracks' => []]; ` +
                String.raw`app(App\Services\Studio\StudioService::class)->update($d->user, $d, ['name' => $d->name, 'document' => $doc, 'revision' => $d->revision]);`,
        );
        await loginAs(page, user);
        await page.goto(`/studio/designs/${design}/bulk`);
        await expect(page).toHaveURL(/\/edit$/);
        await expect(page.getByRole('alert').filter({ hasText: /línea de tiempo/ })).toBeVisible();
    });
});
