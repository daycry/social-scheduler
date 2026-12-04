import { expect, test } from '@playwright/test';
import { artisan, q, cleanComposerBrands, e2eUser, loginAs, seedComposerBrand, stamp } from './helpers';

test(
    'E2E-03 · el comando de caducidad muestra un único aviso al repetir el mismo umbral',
    { tag: '@responsive' },
    async ({ page }, info) => {
        const user = e2eUser(info.project.name);
        cleanComposerBrands(user.email);
        const brand = seedComposerBrand(user.email, `expiry-${stamp()}-${info.project.name}`);
        const accountName = `Instagram caducidad ${brand.id}`;
        const runExpiry = () =>
            artisan(String.raw`
        config(['queue.default' => 'sync']);
        Illuminate\Support\Facades\Artisan::call('connections:notify-expiry');
    `);

        try {
            artisan(
                String.raw`$account = App\Models\SocialAccount::withoutUserScope()->where('brand_id', App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail()->id)->where('network', 'instagram')->firstOrFail(); $account->forceFill(['name' => '${accountName}', 'data_access_expires_at' => now()->addDays(5), 'token_expires_at' => null])->save();`,
            );
            await loginAs(page, user);
            await page.goto('/notifications');
            const warning = page.getByRole('article').filter({ hasText: accountName });
            await expect(warning).toHaveCount(0);
            await page.screenshot({ path: info.outputPath('expiry-before-warning.png') });

            runExpiry();
            await page.reload();
            await expect(warning).toHaveCount(1);
            await expect(warning.getByRole('heading')).toHaveText('Reconecta Instagram antes de que caduque');
            await expect(warning.getByTestId('notice-link-connection_expiring')).toHaveAttribute(
                'href',
                `/brands/${brand.id}/connections`,
            );

            runExpiry();
            await page.reload();
            await expect(warning).toHaveCount(1);
            await page.screenshot({ path: info.outputPath('expiry-single-warning.png') });
        } finally {
            artisan(
                String.raw`$u = App\Models\User::where('email', '${user.email}')->firstOrFail(); $u->notifications()->where('data->type', 'connection_expiring')->where('data->brand_id', ${q(brand.id)})->delete();`,
            );
            cleanComposerBrands(user.email);
        }
    },
);

test(
    'E2E-18 · una caída de seguidores genera un único aviso tras dos evaluaciones',
    { tag: '@responsive' },
    async ({ page }, info) => {
        const user = e2eUser(info.project.name);
        cleanComposerBrands(user.email);
        const brand = seedComposerBrand(user.email, `goal-drop-${stamp()}-${info.project.name}`);
        const goalName = `Caída de seguidores ${brand.id}`;

        try {
            await loginAs(page, user);
            await page.goto(`/goals?brand_id=${brand.id}`);
            await page.getByLabel('Nombre del objetivo', { exact: true }).fill(goalName);
            await page.getByLabel('Tipo de objetivo', { exact: true }).selectOption('drop');
            await page.getByLabel('Métrica', { exact: true }).selectOption('followers');
            await page.getByLabel('Cuenta', { exact: true }).selectOption({ label: 'Instagram: e2e Instagram' });
            await page.getByLabel('Umbral', { exact: true }).fill('25');
            await page.getByRole('button', { name: 'Crear objetivo', exact: true }).click();
            await expect(page.getByRole('heading', { name: goalName, exact: true })).toBeVisible();
            await page.screenshot({ path: info.outputPath('goal-drop-rule.png') });

            artisan(String.raw`
            $brand = App\Models\Brand::withoutUserScope()->where('uuid', '${brand.id}')->firstOrFail();
            $account = App\Models\SocialAccount::withoutUserScope()->where('brand_id', $brand->id)->where('network', 'instagram')->firstOrFail();
            $closed = min(Carbon\CarbonImmutable::instance(now())->setTimezone($brand->timezone)->subDay()->toDateString(), App\Analytics\Days::closed($account->network)->toDateString());
            $prior = Carbon\CarbonImmutable::parse($closed)->subDay()->toDateString();
            foreach ([$prior => 1000, $closed => 700] as $date => $followers) {
                App\Models\AccountSnapshot::withoutUserScope()->create(['user_id' => $brand->user_id, 'brand_id' => $brand->id, 'social_account_id' => $account->id, 'network' => $account->network, 'date' => $date, 'metrics' => array_replace(App\Analytics\Metric::blankAccount(), [App\Analytics\Metric::FOLLOWERS => $followers]), 'collected_at' => now()]);
            }
            $service = app(App\Services\GoalService::class);
            (new App\Jobs\EvaluateGoals)->handle($service);
            (new App\Jobs\EvaluateGoals)->handle($service);
        `);
            await page.goto('/notifications');
            const heading = page.getByRole('heading', { name: goalName, exact: true });
            const alert = page.getByRole('article').filter({ has: heading });
            await expect(alert).toHaveCount(1);
            await expect(alert).toContainText(/Caída del 30% \(umbral 25(?:\.0+)?%\)/);
            await expect(alert.getByRole('link', { name: 'Ver objetivos' })).toHaveAttribute(
                'href',
                `/goals?brand_id=${brand.id}`,
            );
            await page.screenshot({ path: info.outputPath('goal-drop-single-warning.png') });
        } finally {
            artisan(
                String.raw`$u = App\Models\User::where('email', '${user.email}')->firstOrFail(); $u->notifications()->where('data->type', 'goal_alert')->where('data->brand_id', ${q(brand.id)})->delete();`,
            );
            cleanComposerBrands(user.email);
        }
    },
);
