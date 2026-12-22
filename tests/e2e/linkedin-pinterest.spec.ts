import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import {
    artisan,
    axeSeriousCritical,
    cleanComposerBrands,
    e2eUser,
    expectNoOverflow,
    loginAs,
    seedComposerBrand,
    seedExtraAccount,
    settle,
    stamp,
    watch,
} from './helpers';
import { runRoot } from './isolated/runtime';

/**
 * T-18 · LinkedIn y Pinterest. Conectar una cuenta de cada red con el proveedor simulado del servidor E2E (el botón recorre
 * autorizar -> callback -> cuenta guardada, sin salir a ninguna red), componer con las opciones propias de cada red (visibilidad de
 * LinkedIn; tablero, título y enlace de Pinterest) y publicar contra la red simulada, que registra tipo, texto y opciones recibidos.
 * Datos `e2e-composer-*` del usuario E2E. OAuth y publicación reales quedan para el smoke del usuario.
 */
test.describe.configure({ mode: 'serial' });

let brand: { id: string; name: string };
let post: string;
let ids: { li: string; pi: string; liTarget: string; piTarget: string };

test.beforeEach(async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    brand = seedComposerBrand(user.email, `lipin-${stamp()}-${info.project.name}`);
    await loginAs(page, user);
});

test.afterEach(async ({}, info) => {
    cleanComposerBrands(e2eUser(info.project.name).email);
});

function seedPost() {
    seedExtraAccount(brand.id, 'linkedin', 'e2e LinkedIn');
    seedExtraAccount(brand.id, 'pinterest', 'e2e Pinterest');
    const out = artisan(
        String.raw`$b = App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail(); $u = App\Models\User::findOrFail($b->user_id); ` +
            String.raw`$a = App\Models\MediaAsset::factory()->for($u)->create(['original_name' => 'lp.jpg', 'mime' => 'image/jpeg', 'path' => 'media/e2e/lp-' . uniqid() . '.jpg', 'width' => 400, 'height' => 400]); ` +
            String.raw`$im = imagecreatetruecolor(400, 400); imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 200)); ob_start(); imagejpeg($im); $bytes = ob_get_clean(); ` +
            String.raw`Illuminate\Support\Facades\Storage::disk($a->disk)->put($a->path, $bytes); $a->forceFill(['size' => strlen($bytes)])->save(); ` +
            String.raw`$li = App\Models\SocialAccount::withoutUserScope()->where('brand_id', $b->id)->where('network', 'linkedin')->firstOrFail(); ` +
            String.raw`$pi = App\Models\SocialAccount::withoutUserScope()->where('brand_id', $b->id)->where('network', 'pinterest')->firstOrFail(); ` +
            String.raw`$p = app(App\Services\PostService::class)->create($u, $b, ['text' => 'Receta de tarta E2E', 'schedule' => false, 'media' => [$a->id], 'targets' => [` +
            String.raw`['account_id' => $li->id, 'content_type' => 'linkedin_image'], ['account_id' => $pi->id, 'content_type' => 'pinterest_pin', 'options' => ['pinterest_board_id' => '549755885175']]]]); ` +
            String.raw`echo 'SEED:' . json_encode(['post' => $p->uuid, 'li' => $li->uuid, 'pi' => $pi->uuid, 'liTarget' => $p->targets->firstWhere('social_account_id', $li->id)->uuid, 'piTarget' => $p->targets->firstWhere('social_account_id', $pi->id)->uuid]);`,
    );
    const seed = JSON.parse(out.match(/SEED:(\{.*\})/)![1]);
    post = seed.post;
    ids = seed;
}

const region = (page: Page, name: string) => page.getByRole('region', { name, exact: true });

test('T-18 · Conexiones: LinkedIn y Pinterest se conectan con el proveedor simulado y quedan como cuentas conectadas', { tag: '@responsive' },
    async ({ page }) => {
        const w = watch(page);
        await page.goto(`/brands/${brand.id}/connections`);
        await settle(page);

        for (const [network, label] of [
            ['linkedin', 'LinkedIn'],
            ['pinterest', 'Pinterest'],
        ] as const) {
            const card = page.locator(`section[data-network="${network}"]`);
            await expect(card.getByRole('heading', { name: label })).toBeVisible();
            await card.getByRole('button', { name: '+ Conectar', exact: true }).click();
            await page.waitForURL(new RegExp(`/brands/${brand.id}/connections`));
            await settle(page);
            await expect(page.locator(`section[data-network="${network}"]`)).toContainText(`T43 ${label}`);
            await expect(page.locator(`section[data-network="${network}"]`)).toContainText('Conectada');
        }
        // T-21 (B-04): las cuentas de Pinterest ofrecen refrescar los tableros (paginados) y dicen cuantos hay.
        const boards = page.locator('section[data-network="pinterest"]').getByTestId(/^pinterest-boards-/);
        await expect(boards).toContainText(/tableros? disponibles?/);
        await expect(boards.getByRole('button', { name: 'Actualizar tableros', exact: true })).toBeEnabled();
        const html = await page.content();
        // Fuga real = pareja clave/valor serializada (`"access_token":"…"`); el nombre del campo del formulario de Mastodon es legítimo.
        expect(html).not.toMatch(/access_token(?:&quot;|")\s*:/);
        expect(html).not.toContain('t43-fake-access');
        await expectNoOverflow(page);
        await axeSeriousCritical(page, 'Conexiones con LinkedIn y Pinterest');
        // Un usuario largo y sin espacios parte línea en su tarjeta.
        artisan(
            String.raw`$b = App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail(); App\Models\SocialAccount::withoutUserScope()->where('brand_id', $b->id)->where('network', 'linkedin')->update(['username' => str_repeat('usuariolargo', 5)]);`,
        );
        await page.reload();
        await expect(page.locator('section[data-network="linkedin"]')).toContainText('usuariolargousuariolargo');
        await expectNoOverflow(page);
        // El 409 es la redireccion de Inertia al proveedor (X-Inertia-Location), no un fallo.
        expect(
            w.errors.filter((e) => !/409/.test(e)),
            w.errors.join('\n'),
        ).toEqual([]);
    },
);

test('T-18 · compositor: opciones de LinkedIn y Pinterest, errores del tablero y publicar en simulado', { tag: '@responsive' },
    async ({ page }) => {
        const w = watch(page);
        seedPost();
        await page.goto(`/posts/${post}/edit`);
        await settle(page);

        // LinkedIn: visibilidad y bloqueo de comparticion.
        const li = region(page, 'Opciones de LinkedIn (e2e LinkedIn)');
        await expect(li).toBeVisible();
        await li.getByLabel('Visibilidad').selectOption('CONNECTIONS');
        await li.getByLabel('Impedir que se comparta de nuevo').check();

        // Pinterest: el tablero es obligatorio; quitarlo bloquea y lo explica.
        const pi = region(page, 'Opciones de Pinterest (e2e Pinterest)');
        await expect(pi.getByLabel('Tablero (obligatorio)')).toHaveValue('549755885175');
        await pi.getByLabel('Título del pin (por defecto, la primera línea del texto)').fill('Tarta de queso');
        await pi.getByLabel('Enlace de destino (opcional)').fill('http://inseguro.example.com');
        await expect(page.getByTestId('errors-panel')).toContainText('URL https valida', { timeout: 10_000 });
        await expect(page.getByRole('button', { name: 'Programar' })).toBeDisabled();
        await pi.getByLabel('Enlace de destino (opcional)').fill('https://example.com/receta');
        await pi.getByLabel('Tablero (obligatorio)').selectOption({ label: 'Viajes e2e' });
        await expect(page.getByTestId('errors-panel')).toHaveText('', { timeout: 10_000 });
        await expectNoOverflow(page);
        await axeSeriousCritical(page, 'compositor con LinkedIn y Pinterest');

        // Publicar ahora: la red simulada recibe tipo, texto y opciones de cada destino.
        await page.getByRole('button', { name: 'Más acciones de publicación' }).click();
        await page.getByRole('menuitem', { name: 'Publicar ahora', exact: true }).click();
        await page.getByRole('alertdialog', { name: '¿Publicar ahora?' }).getByRole('button', { name: 'Publicar ahora' }).click();
        await page.waitForURL(/\/calendar/);
        artisan(
            "Illuminate\\Support\\Facades\\Artisan::call('queue:work',['connection'=>'database','--queue'=>'publish','--stop-when-empty'=>true,'--tries'=>1,'--timeout'=>100,'--sleep'=>0]);",
        );
        const status = artisan(
            String.raw`echo 'ST:' . App\Models\PostTarget::withoutUserScope()->where('post_id', App\Models\Post::withoutUserScope()->where('uuid', '${post}')->firstOrFail()->id)->get()->map(fn ($t) => $t->status->value . '/' . $t->error_message)->implode(',');`,
        );
        expect(status, status).toMatch(/^ST:publicada\/,publicada\/$/m);

        const records = JSON.parse(fs.readFileSync(path.join(runRoot, 'externals.json'), 'utf8')).records;
        expect(records[String(ids.liTarget)]).toMatchObject({
            type: 'linkedin_image',
            text: 'Receta de tarta E2E',
            options: { linkedin_visibility: 'CONNECTIONS', linkedin_disable_reshare: true },
        });
        expect(records[String(ids.piTarget)]).toMatchObject({
            type: 'pinterest_pin',
            options: {
                pinterest_board_id: '549755885176',
                pinterest_title: 'Tarta de queso',
                pinterest_link: 'https://example.com/receta',
            },
        });
        expect(
            w.errors.filter((e) => !/422/.test(e)),
            w.errors.join('\n'),
        ).toEqual([]);
    },
);

test('T-18 · compositor: LinkedIn y Pinterest se ofrecen con su contador de caracteres propio y sin desbordar', { tag: '@responsive' },
    async ({ page }) => {
        const w = watch(page);
        seedPost();
        await page.goto(`/brands/${brand.id}/posts/create`);
        await settle(page);
        await expect(page.getByRole('button', { name: /^LinkedIn: e2e LinkedIn/ })).toBeVisible();
        await expect(page.getByRole('button', { name: /^Pinterest: e2e Pinterest/ })).toBeVisible();
        await page.getByRole('button', { name: /^LinkedIn: e2e LinkedIn/ }).click();
        await page.getByRole('button', { name: /^Pinterest: e2e Pinterest/ }).click();
        await page.locator('#text').fill('Hola desde LinkedIn y Pinterest');
        const lc = page.getByTestId('network-counters').getByRole('listitem').filter({ hasText: 'LinkedIn' });
        await expect(lc.getByTestId('counter-chars')).toHaveText(/^31 \/ 3[.,]?000$/);
        const pc = page.getByTestId('network-counters').getByRole('listitem').filter({ hasText: 'Pinterest' });
        await expect(pc.getByTestId('counter-chars')).toHaveText('31 / 800');
        await expectNoOverflow(page);
        await axeSeriousCritical(page, 'compositor con contadores de LinkedIn y Pinterest');
        expect(w.errors, w.errors.join('\n')).toEqual([]);
    },
);

test('E2E-05 · Pinterest carga todos los tableros y actualiza los de la segunda página', { tag: '@responsive' },
    async ({ page }, info) => {
        const secondPage = path.join(runRoot, 'pinterest-boards-page-two.json');
        const initialBoard = { id: '101', name: 'Tablero de temporada' };
        const renamedBoard = { ...initialBoard, name: 'Tablero de invierno' };
        const newBoard = { id: '102', name: 'Próxima temporada' };
        const persistedBoards = () => {
            const out = artisan(
                String.raw`$account = App\Models\SocialAccount::withoutUserScope()->where('brand_id', App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail()->id)->where('network', 'pinterest')->sole(); ` +
                    String.raw`echo 'BOARDS:' . json_encode($account->meta, JSON_THROW_ON_ERROR);`,
            );

            return JSON.parse(out.match(/^BOARDS:(\{.*\})$/m)![1]) as {
                boards: { id: string; name: string }[];
                boards_partial: boolean;
                boards_refreshed_at?: string;
            };
        };
        fs.writeFileSync(secondPage, JSON.stringify([initialBoard]));

        try {
            await page.goto(`/brands/${brand.id}/connections`);
            await settle(page);
            const pinterest = page.locator('section[data-network="pinterest"]');
            const boards = pinterest.getByTestId(/^pinterest-boards-[a-f0-9-]{36}$/);
            await pinterest.getByRole('button', { name: '+ Conectar', exact: true }).click();
            await expect(boards).toContainText('101 tableros disponibles');
            const initial = persistedBoards();
            expect(initial.boards_partial).toBe(false);
            expect(initial.boards).toHaveLength(101);
            expect(initial.boards[0]).toEqual({ id: '1', name: 'Tablero 1' });
            expect(initial.boards.at(-1)).toEqual(initialBoard);
            await page.screenshot({ path: info.outputPath('pinterest-tableros-iniciales.png'), fullPage: true });

            fs.writeFileSync(secondPage, JSON.stringify([renamedBoard, newBoard]));
            await boards.getByRole('button', { name: 'Actualizar tableros', exact: true }).click();
            await expect(boards).toContainText('102 tableros disponibles');
            const refreshed = persistedBoards();
            expect(refreshed.boards_partial).toBe(false);
            expect(refreshed.boards_refreshed_at).toBeTruthy();
            expect(refreshed.boards).toEqual([...initial.boards.slice(0, 100), renamedBoard, newBoard]);
            await expectNoOverflow(page);
            await page.screenshot({ path: info.outputPath('pinterest-tableros-actualizados.png'), fullPage: true });

            await page.goto(`/brands/${brand.id}/posts/create`);
            await settle(page);
            await page.getByRole('button', { name: 'Pinterest: pinterest-boards-e2e', exact: true }).click();
            const picker = region(page, 'Opciones de Pinterest (pinterest-boards-e2e)').getByLabel('Tablero (obligatorio)');
            await expect(picker.locator('option:not([value=""])')).toHaveCount(102);
            for (const board of [renamedBoard, newBoard]) {
                await picker.selectOption({ label: board.name });
                await expect(picker).toHaveValue(board.id);
            }
        } finally {
            fs.rmSync(secondPage, { force: true });
        }
    },
);
