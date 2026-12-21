import { expect, test, type Page } from '@playwright/test';
import { axeSeriousCritical, borrarMarcasE2e, confirmPasswordIfAsked, e2eUser, expectNoOverflow, loginAs, settle, stamp, watch } from './helpers';

/**
 * (b) Flujos de usuario de punta a punta. Todo lo que se crea lleva el prefijo `e2e-` y se limpia al terminar.
 * Corre secuencialmente (workers: 1): los flujos de un mismo proyecto comparten la marca `e2e-…`.
 * Los flujos con sesión usan el usuario `e2e-sec-*` del proyecto (nunca el demo ni el id 28): crean y borran datos.
 */

const aceptarDialogos = (page: Page) => page.on('dialog', (d) => d.accept());

test('registro: crea la cuenta y pide verificar el correo', { tag: '@responsive' }, async ({ page }, info) => {
    const w = watch(page);
    const email = `e2e-${stamp()}-${info.project.name}@example.test`;
    const password = `E2e-${stamp()}-Pass1!`;

    await page.goto('/register');
    await page.getByLabel('Nombre', { exact: true }).fill('e2e Registro');
    await page.getByLabel('Correo electrónico').fill(email);
    await page.getByLabel('Contraseña', { exact: true }).fill(password);
    await page.getByLabel('Confirmar contraseña').fill(password);
    await page.getByRole('button', { name: /Crear cuenta|Registrarme|Registrar/ }).click();

    await page.waitForURL(/verify-email/);
    await expect(page.getByRole('heading', { level: 1, name: 'Verifica tu correo' })).toBeVisible();
    await expect(page.getByText('verifica tu correo electrónico')).toBeVisible();
    await expectNoOverflow(page);

    // Sin verificar no se entra en el panel.
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/verify-email/);

    // Limpieza: borrar la cuenta recién creada.
    await page.goto('/profile');
    await page.getByRole('button', { name: 'Eliminar cuenta' }).click();
    await page.getByLabel('Contraseña').last().fill(password);
    await page.getByRole('button', { name: 'Eliminar cuenta' }).last().click();
    await page.waitForURL((u) => u.pathname === '/');
    expect(w.errors).toEqual([]);
});

test.describe('con sesión de un usuario e2e-sec-*', () => {
    test.beforeEach(async ({ page }, info) => {
        await loginAs(page, e2eUser(info.project.name));
    });

    test('marca → borrador → calendario/lista → papelera → restaurar → biblioteca', { tag: '@responsive' }, async ({ page }, info) => {
        const w = watch(page);
        aceptarDialogos(page);
        const brand = `e2e-marca-${stamp()}-${info.project.name}`;
        const text = `e2e-borrador-${stamp()}`;

        try {
            // Crear marca
            await page.goto('/brands/create');
            await page.getByLabel('Nombre', { exact: true }).fill(brand);
            await page.getByLabel('Zona horaria').fill('Europe/Madrid');
            await page.getByRole('button', { name: 'Guardar' }).click();
            await page.waitForURL((u) => !u.pathname.endsWith('/create'));
            await page.goto('/brands');
            await expect(page.getByRole('main').getByRole('link', { name: brand })).toBeVisible();
            const brandId = (await page.getByRole('main').getByRole('link', { name: brand }).getAttribute('href'))!.match(/brands\/([a-f0-9-]{36})/)![1];

            // Crear borrador (sin cuentas conectadas basta con texto)
            await page.goto(`/brands/${brandId}/posts/create`);
            await page.getByLabel('Texto').fill(text);
            await axeSeriousCritical(page, 'compositor de un flujo');
            await page.getByRole('button', { name: 'Más acciones de publicación' }).click();
            await page.getByRole('menuitem', { name: 'Guardar borrador' }).click();
            await expect(page.getByRole('heading', { level: 1, name: /Editar publicación/ })).toBeVisible();

            // Verlo en el calendario (lista)
            await page.goto(`/calendar?view=list&brand_id=${brandId}`);
            await expect(page.getByRole('link', { name: text })).toBeVisible();
            await expectNoOverflow(page);
            await axeSeriousCritical(page, 'calendario (lista) con una publicación');

            // Guardar como plantilla desde la lista del calendario
            await page.getByRole('button', { name: /Guardar la publicación [a-f0-9-]{36} como plantilla/ }).click();
            await page.waitForURL(/\/library/);
            await expect(page.getByText('Plantilla guardada.')).toBeVisible();
            await expect(page.getByRole('main').getByRole('listitem').filter({ hasText: text })).toBeVisible();
            await expectNoOverflow(page);

            // Enviarlo a la papelera desde el editor
            await page.goto(`/calendar?view=list&brand_id=${brandId}`);
            await page.getByRole('link', { name: text }).click();
            await page.getByRole('button', { name: 'Eliminar' }).click();
            await page.getByTestId('confirm-dialog').getByRole('button', { name: 'Eliminar publicación' }).click();
            await page.waitForURL((u) => !u.pathname.includes('/posts/'));
            await page.goto('/trash');
            await expect(page.getByText(text)).toBeVisible();
            await expectNoOverflow(page);

            // Restaurar
            await page.getByText(text).locator('xpath=ancestor::li').getByRole('button', { name: 'Restaurar' }).click();
            await settle(page);
            await expect(page.getByText(text)).toHaveCount(0);
            await page.goto(`/calendar?view=list&brand_id=${brandId}`);
            await expect(page.getByRole('link', { name: text })).toBeVisible();

            // «Usar» una plantilla crea un borrador y abre el editor
            await page.goto(`/library?brand_id=${brandId}`);
            await page.getByRole('button', { name: 'Usar' }).first().click();
            await expect(page.getByRole('heading', { level: 1, name: /Editar publicación/ })).toBeVisible();
        } finally {
            await limpiar(page, brand);
        }
        expect(w.errors).toEqual([]);
    });

    test('SmartLink: crear con un bloque, abrir sin sesión y el clic redirige', { tag: '@responsive' }, async ({ page, browser, baseURL }, info) => {
        const w = watch(page);
        aceptarDialogos(page);
        const brand = `e2e-sl-${stamp()}-${info.project.name}`;
        const slug = `e2e-${stamp()}${info.project.name === 'desktop' ? 'd' : info.project.name === 'mobile' ? 'm' : 'n'}`;

        try {
            await page.goto('/brands/create');
            await page.getByLabel('Nombre', { exact: true }).fill(brand);
            await page.getByLabel('Zona horaria').fill('Europe/Madrid');
            await page.getByRole('button', { name: 'Guardar' }).click();
            await page.waitForURL((u) => !u.pathname.endsWith('/create'));
            await page.goto('/brands');
            const brandId = (await page.getByRole('main').getByRole('link', { name: brand }).getAttribute('href'))!.match(/brands\/([a-f0-9-]{36})/)![1];

            await page.goto(`/smartlinks?brand_id=${brandId}`);
            await page.getByLabel('Dirección de tu página').fill(slug);
            await page.getByLabel('Título').fill('e2e Mi página');
            await page.getByRole('button', { name: 'Añadir enlace' }).click();
            await page.getByLabel('Texto del bloque 1').fill('e2e Mi web');
            await page.getByLabel('URL del bloque 1').fill('https://example.com/e2e');
            await page.getByRole('button', { name: 'Guardar', exact: true }).click();
            await expect(page.getByRole('link', { name: new RegExp(`/l/${slug}$`) })).toBeVisible();
            await expectNoOverflow(page);

            // Sin sesión ni cookies.
            const anon = await browser.newContext({ baseURL, viewport: info.project.use.viewport ?? undefined });
            const pub = await anon.newPage();
            const res = await pub.goto(`/l/${slug}`);
            expect(res?.status()).toBe(200);
            expect(res?.headers()['set-cookie'], 'la página pública no debe fijar cookies').toBeUndefined();
            await expect(pub.getByText('e2e Mi web')).toBeVisible();
            await expectNoOverflow(pub);
            // El clic pasa por /l/{slug}/go/{bloque} y redirige al destino (sin seguir la redirección a internet).
            const go = await pub.getByRole('link', { name: 'e2e Mi web' }).getAttribute('href');
            expect(go).toMatch(/\/l\/.+\/go\/[a-f0-9-]{36}$/);
            const redirect = await anon.request.get(go!, { maxRedirects: 0 });
            expect(redirect.status()).toBeGreaterThanOrEqual(301);
            expect(redirect.status()).toBeLessThan(400);
            expect(redirect.headers()['location']).toBe('https://example.com/e2e');
            await anon.close();

            // El clic quedó contado
            await page.goto(`/smartlinks?brand_id=${brandId}`);
            await expect(page.getByText('1 clics')).toBeVisible();
        } finally {
            await page.goto('/brands').catch(() => {});
            await limpiar(page, brand);
        }
        expect(w.errors).toEqual([]);
    });

    test('API keys: crear y revocar', { tag: '@responsive' }, async ({ page, request }, info) => {
        const w = watch(page);
        aceptarDialogos(page);
        const name = `e2e-key-${stamp()}-${info.project.name}`;
        // Una sesión abierta no basta para crear una key: la página pide confirmar la identidad antes del formulario.
        await page.goto('/api-keys');
        await expect(page.getByLabel(/Nombre \(p\. ej\./)).toHaveCount(0);
        await expectNoOverflow(page);
        await page.getByRole('button', { name: 'Confirmar identidad' }).click();
        await page.waitForURL(/\/confirm-password/);
        await confirmPasswordIfAsked(page, e2eUser(info.project.name).password);
        await expect(page).toHaveURL(/\/api-keys$/);

        await page.getByLabel(/Nombre \(p\. ej\./).fill(name);
        // Atajo «Solo lectura»: deja marcadas solo las casillas *:read.
        await page.getByRole('button', { name: 'Solo lectura' }).click();
        await expect(page.getByRole('button', { name: 'Solo lectura' })).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByRole('checkbox', { name: /posts:write/ })).not.toBeChecked();
        await expect(page.getByRole('checkbox', { name: /posts:read/ })).toBeChecked();
        await expect(page.getByRole('checkbox', { name: /media:read/ })).toBeChecked();
        await expect(page.getByRole('checkbox', { name: /media:write/ })).not.toBeChecked();
        await expect(page.getByRole('checkbox', { name: /designs:ai/ })).not.toBeChecked();
        await page.getByRole('button', { name: 'Crear API key' }).click();
        await expect(page.getByTestId('new-key')).toBeVisible();
        await expect(page.getByText(name)).toBeVisible();

        // Instalación por cliente con la key recién creada ya rellena.
        const key = (await page.getByTestId('new-key').textContent())!.trim();
        const headers = { Authorization: `Bearer ${key}` };
        expect((await request.get('/api/v1/media', { headers })).status()).toBe(200);
        expect((await request.post('/api/v1/media/import-url', { headers, data: {} })).status()).toBe(403);
        const install = page.getByTestId('mcp-install');
        await expect(install).toContainText(`claude mcp add --transport http --scope user social-scheduler`);
        await expect(install).toContainText(key);
        for (const [tab, text] of [['Claude Desktop', 'mcp-remote'], ['Codex', 'bearer_token_env_var'], ['OpenCode', '{env:SCHEDULER_MCP_KEY}']]) {
            await page.getByRole('tab', { name: tab }).click();
            await expect(install).toContainText(text);
            // Las plantillas JSON se pegan tal cual en el fichero del cliente: tienen que parsear.
            if (tab !== 'Codex') {
                const blocks = await install.locator('pre').allTextContents();
                expect(() => JSON.parse(blocks[blocks.length - 1])).not.toThrow();
            }
        }

        // El navegador envía Origin = E2E_BASE_URL: tiene que ser APP_URL o estar en MCP_ALLOWED_ORIGINS (McpGuard).
        await page.getByRole('button', { name: 'Probar conexión' }).click();
        await expect(page.getByTestId('mcp-probe')).toContainText(/Conexión correcta: el servidor ofrece \d+ herramientas/);
        await expectNoOverflow(page);

        // La key no queda en el historial: al volver atrás desde otra página ya no se muestra.
        await page.goto('/dashboard');
        await page.goBack();
        await expect(page.getByRole('heading', { name: 'API keys (MCP)' })).toBeVisible();
        await expect(page.getByTestId('new-key')).toHaveCount(0);
        await expect(page.getByTestId('mcp-install')).toContainText('<TU_API_KEY>');

        await page.getByText(name, { exact: true }).locator('xpath=ancestor::li').getByRole('button', { name: 'Revocar' }).click();
        await page.getByTestId('confirm-dialog').getByRole('button', { name: 'Revocar API key' }).click();
        await settle(page);
        await expect(page.getByText(name, { exact: true })).toHaveCount(0);
        expect(w.errors).toEqual([]);
    });
});

/** Borra la marca e2e (y con ella sus publicaciones, plantillas y SmartLink). */
async function limpiar(page: Page, brand: string) {
    await borrarMarcasE2e(page, brand);
}
