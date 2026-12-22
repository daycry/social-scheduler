import { expect, test } from '@playwright/test';
import { axeSeriousCritical, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, seedAnalyticsSnapshots, seedComposerBrand, seedExtraAccount, seedHashtagHistory, settle, stamp, watch, type ComposerBrand } from './helpers';

/**
 * Las cifras de YouTube no se suman con las de otras redes ni entre canales: van aparte, con el aviso de lo que calcula la aplicación.
 * Marca sembrada con Instagram (30 visualizaciones) y dos canales (2100 y 3300).
 */
test.describe.configure({ mode: 'serial' });

let brand: ComposerBrand;
const notice = 'No son cifras de YouTube.';

test.beforeEach(async ({ page }, info) => {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    brand = seedComposerBrand(user.email, `yt-${stamp()}-${info.project.name}`);
    seedAnalyticsSnapshots(brand.id, 10, 100);
    seedExtraAccount(brand.id, 'youtube', 'Canal A');
    seedExtraAccount(brand.id, 'youtube', 'Canal B');
    seedAnalyticsSnapshots(brand.id, 700, 5000, 3, { network: 'youtube', name: 'Canal A' });
    seedAnalyticsSnapshots(brand.id, 1100, 6000, 3, { network: 'youtube', name: 'Canal B' });
    await loginAs(page, user);
});

test.afterEach(async ({}, info) => {
    cleanComposerBrands(e2eUser(info.project.name).email);
});

test('Resumen y Todas las marcas: totales sin YouTube y un bloque por canal con su aviso', { tag: '@responsive' }, async ({ page }) => {
    const w = watch(page);
    for (const [name, url] of [['resumen', `/dashboard?brand_id=${brand.id}`], ['todas', '/dashboard/todas-las-marcas']] as const) {
        await page.goto(url);
        await settle(page);
        await expect(page.locator('[data-card="views"]')).toContainText('30');
        await expect(page.locator('[data-card="views"]')).not.toContainText('YouTube');
        await expect(page.getByTestId(name === 'resumen' ? 'apart-note' : 'all-brands-note')).toContainText('YouTube');
        await expect(page.locator('[data-channel]')).toHaveCount(2);
        const [first, second] = ['Canal A', 'Canal B'].map((title) => page.locator('[data-channel]').filter({ hasText: `YouTube · ${title}` }));
        await expect(first.locator('[data-channel-card="views"]')).toContainText('2100');
        await expect(second.locator('[data-channel-card="views"]')).toContainText('3300');
        await expect(first.getByTestId('metrics-notice')).toContainText(notice);
        await expectNoOverflow(page);
        await axeSeriousCritical(page, `Cifras aparte (${name})`);
    }
    expect(w.errors, w.errors.join('\n')).toEqual([]);
});

test('La página de YouTube es de un canal y se puede cambiar', { tag: '@responsive' }, async ({ page }) => {
    await page.goto(`/dashboard/youtube?brand_id=${brand.id}`);
    await settle(page);
    await expect(page.locator('h1')).toContainText('YouTube · Canal A');
    await expect(page.locator('[data-metric="views"]')).toContainText('2100');
    await expect(page.getByTestId('metrics-notice')).toContainText(notice);

    await page.getByTestId('channel-select').selectOption({ label: 'Canal B' });
    await page.waitForURL(/account=/);
    await settle(page);
    await expect(page.locator('h1')).toContainText('YouTube · Canal B');
    await expect(page.locator('[data-metric="views"]')).toContainText('3300');

    // El periodo rápido conserva el canal elegido.
    await page.getByRole('button', { name: '30 días' }).click();
    await page.waitForURL(/from=/);
    await settle(page);
    await expect(page.locator('h1')).toContainText('Canal B');
    await expectNoOverflow(page);
    await axeSeriousCritical(page, 'Página de un canal de YouTube');

    await page.goto(`/dashboard/instagram?brand_id=${brand.id}`);
    await settle(page);
    await expect(page.getByTestId('metrics-notice')).toHaveCount(0);
});

test('Competidores de YouTube sin puestos y objetivos con la nota de lo que no suman', { tag: '@responsive' }, async ({ page }) => {
    await page.goto(`/competitors?brand_id=${brand.id}&network=youtube`);
    await settle(page);
    await expect(page.getByTestId('metrics-notice')).toContainText(notice);
    await expect(page.getByRole('columnheader', { name: 'Pos.' })).toHaveCount(0);
    await page.goto(`/competitors?brand_id=${brand.id}`);
    await settle(page);
    await expect(page.getByRole('columnheader', { name: 'Pos.' })).toBeVisible();

    await page.goto(`/goals?brand_id=${brand.id}`);
    await settle(page);
    await expect(page.getByTestId('goal-apart')).toContainText('no incluye YouTube');
    await page.getByLabel('Cuenta', { exact: true }).selectOption({ label: 'YouTube: Canal A' });
    await expect(page.getByTestId('goal-apart')).toHaveCount(0);
    await axeSeriousCritical(page, 'Objetivos con canales');
});

test('Las etiquetas de YouTube salen en su propia lista, con su aviso', { tag: '@responsive' }, async ({ page }) => {
    seedHashtagHistory(brand.id);
    seedHashtagHistory(brand.id, 'youtube');
    await page.goto(`/brands/${brand.id}/posts/create`);
    await settle(page);
    await page.getByRole('button', { name: /^Instagram: e2e Instagram/ }).click();
    await page.getByTestId('hashtags-open').click();

    const groups = page.getByTestId('hashtags-group');
    await expect(groups).toHaveCount(2);
    const youtube = groups.filter({ has: page.getByRole('heading', { name: 'YouTube' }) });
    await expect(youtube.getByRole('button', { name: /^#oferta/ })).toBeVisible();
    await expect(youtube.getByTestId('metrics-notice')).toContainText(notice);
    await expect(groups.filter({ hasNot: page.getByRole('heading', { name: 'YouTube' }) }).getByTestId('metrics-notice')).toHaveCount(0);
    await expectNoOverflow(page);
    await axeSeriousCritical(page, 'Etiquetas de YouTube');
});
