import { expect, test, type Page } from '@playwright/test';
import fs from 'node:fs';
import crypto from 'node:crypto';
import { artisan, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, stamp } from './helpers';
import isolation from './isolated/datasets/isolation.cjs';
import osEnvironment from './isolated/datasets/os-environment.cjs';
import fixtures from './isolated/charts/fixtures.cjs';
import { environment, runRoot } from './isolated/runtime';
import path from 'node:path';
import {
    chartDialog,
    chartSelect,
    setup,
    dataset,
    choose,
    configure,
    apply,
    edit,
    read,
    save,
    capture,
    audit,
    clientExports,
    uploadFont,
    web,
} from './support/studio-chart-ui';
import { delivered, observeSvg, privateFontReference } from './support/studio-chart-observer';
osEnvironment.applyTo(environment);
const policies = new WeakMap<Page, any>(),
    isolated = (info: { title: string }) => info.title.startsWith('E2E28.04');
// E2E28.01 and E2E28.03 are standard Playwright tests (real UI, page.route for the slow response, download event for exports).
// E2E28.02 lives in studio-boards.spec.ts. E2E28.01 needs a longer timeout: 10 kinds x ~9 s on the single-process PHP server.
test.beforeEach(async ({ page }, info) => {
    if (!isolated(info)) {
        return;
    }
    const policy = isolation.state();
    policies.set(page, policy);
    await isolation.install(page, policy);
});
test.afterEach(async ({ page }, info) => {
    // E2E28.04 keeps the isolation network audit; the standard tests (28.01, 28.03) only need the viewport and the cleanup.
    const failures: unknown[] = [];
    const attempt = async (action: () => any) => {
        try {
            return await action();
        } catch (error) {
            failures.push(error);
        }
    };
    try {
        if (isolated(info))
            await attempt(() => {
                const network = isolation.assess(policies.get(page));
                fs.writeFileSync(info.outputPath('network-observer.json'), JSON.stringify(network, null, 2));
                expect(network.issues).toEqual([]);
            });
        await attempt(() => expectNoOverflow(page));
    } finally {
        await attempt(() => cleanComposerBrands(e2eUser(info.project.name).email));
    }
    if (failures.length) throw new AggregateError(failures, 'Chart evidence cleanup or assertions failed');
});

// Standard client export check: the real Download button, observed with Playwright's download event.
async function downloadExports(page: Page, kind: string, font: { css_family: string }) {
    await page.getByRole('button', { name: 'Exportar', exact: true }).click();
    const dlg = page.getByRole('dialog', { name: 'Exportar diseño', exact: true });
    for (const format of ['svg', 'png']) {
        await chartSelect(dlg, 'Formato').selectOption(format);
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            dlg.getByRole('button', { name: 'Descargar', exact: true }).click(),
        ]);
        expect(download.suggestedFilename()).toMatch(new RegExp(`\.${format}$`));
        const bytes = fs.readFileSync((await download.path())!);
        if (format === 'svg') {
            const xml = bytes.toString('utf8');
            expect(xml, `${kind} svg`).toContain('<svg');
            expect(xml).toContain('QA 2026');
            expect(xml, `${kind} svg uses the private font`).toContain(font.css_family);
        } else {
            expect(bytes.subarray(0, 8).toString('hex'), `${kind} png signature`).toBe('89504e470d0a1a0a');
            expect(bytes.length).toBeGreaterThan(1000);
        }
    }
    await dlg.getByRole('button', { name: 'Cerrar exportación', exact: true }).click();
    await expect(dlg).not.toBeVisible();
}

test('E2E28.01 ten real variants pinned saved dataset controls shared preview save reopen undo SVG PNG private font', async ({
    page,
}, info) => {
    test.setTimeout(420_000); // 10 kinds x (configure, save, edit, undo, reload, export): ~9 s each on the single-process PHP server; not a hang.
    const { brand, id } = await setup(page, info),
        table = fixtures.fixture(),
        saved = await dataset(page, brand, table),
        font = await uploadFont(page, info);
    for (const kind of fixtures.kinds) {
        await choose(page, saved.id);
        const series = /grouped|stacked|proportional/.test(kind) ? ['s0', 's1'] : ['s0'];
        await configure(page, kind, series, font);
        await capture(page, info, `${kind}-preview.png`);
        const previewUrl = await chartDialog(page)
            .getByRole('img', { name: 'Vista previa del gráfico con los datos guardados', exact: true })
            .getAttribute('src');
        expect(previewUrl).toMatch(/^data:image\/png;base64,/);
        fs.writeFileSync(
            info.outputPath(`${kind}-preview-render.png`),
            Buffer.from(previewUrl!.split(',')[1], 'base64'),
        );
        await apply(page);
        const snapshot = await read(page, id),
            layer = snapshot.document.pages[0].elements.at(-1);
        expect(layer.chart.options.kind).toBe(kind);
        expect(layer.chart.binding.dataset).toMatchObject({ id: saved.id, revision: 1 });
        expect(layer.chart.binding.dataset.sha256).toMatch(/^[a-f0-9]{64}$/);
        expect(layer.chart.style).toMatchObject({
            font_id: font.id,
            fontFamily: font.family,
            title: 'QA 2026 é Ω',
            subtitle: 'Datos originales',
            source: 'Fixture propia',
            x_title: 'Categorías',
            y_title: 'Valores',
            fontSize: 18,
            fontWeight: Math.round(font.weight / 100) * 100,
            fontStyle: 'normal',
            text_color: '#172133',
            axis_color: '#506070',
            grid_color: '#dce4ec',
            background: '#f4f7fa',
            legend: true,
            show_grid: true,
            show_axis: true,
            category_labels: true,
            legend_position: 'right',
            value_labels: kind.includes('proportional') ? 'percentage' : 'raw',
            label_position: 'outside',
            category_label_limit: 12,
        });
        expect(layer.chart.options).toMatchObject({
            kind,
            palette: fixtures.palette,
            tick_count: 7,
            band_gap: 0.25,
            series_gap: 0.15,
            domain_min: kind.includes('proportional') ? 0 : -100,
            domain_max: 100,
        });
        expect(layer.chart.binding).toMatchObject({
            category_column: 'category',
            series_columns: series,
            precision: 'safe',
        });
        await edit(page);
        await chartDialog(page).getByRole('tab', { name: '2 · Estilo', exact: true }).click();
        await chartDialog(page).getByLabel('Título', { exact: true }).fill('Cambio para deshacer');
        await apply(page);
        await page.getByRole('button', { name: 'Deshacer', exact: true }).click();
        await save(page);
        expect((await read(page, id)).document.pages[0].elements.at(-1).chart.style.title).toBe('QA 2026 é Ω');
        await page.reload();
        expect((await read(page, id)).document.pages[0].elements.at(-1).chart).toEqual(layer.chart);
        await downloadExports(page, kind, font);
        // Keep exactly one chart per export, and remove via real editor history action.
        await page.getByRole('tab', { name: 'Capas', exact: true }).click();
        await page.getByTestId('studio-layer').locator('button[aria-pressed]').click();
        await page.getByRole('button', { name: 'Eliminar elemento', exact: true }).click();
        await save(page);
        expect((await read(page, id)).document.pages[0].elements).toHaveLength(0);
    }
    const fontFile = await page.request.get(`/brands/${brand}/studio/fonts/${font.id}/file`);
    expect(fontFile.status()).toBe(200);
    expect(fontFile.headers()['content-type']).toMatch(/^font\/woff2/);
    expect((await fontFile.body()).subarray(0, 4).toString()).toBe('wOF2');
});

// E2E28.02 (server SVG/PNG/PDF + brand and actor boundary) is replaced by the standard test in studio-boards.spec.ts:
// 'a chart bound to a saved table is exported on the server as SVG, PNG and PDF' (also asserts the 404 for another brand and another actor).

test('E2E28.03 invalid precision negative proportions cancel original typed table keyboard Inspector focus accessibility', async ({
    page,
}, info) => {
    const { brand, id } = await setup(page, info),
        table = fixtures.fixture({ negative: true }),
        saved = await dataset(page, brand, table);
    await choose(page, saved.id);
    const d = chartDialog(page);
    await d.getByRole('button', { name: 'Ver datos del gráfico', exact: true }).click();
    const accessible = d.getByRole('table', {
        name: 'Categorías y series seleccionadas, tipos y valores originales',
        exact: true,
    });
    await expect(accessible).toContainText('Texto: Año 2020 é');
    await expect(accessible).toContainText('Número: -20');
    await expect(accessible).toContainText('Vacío (null)');
    await expect(accessible).toContainText('Número: 0');
    await expect(accessible).toContainText('Número: 2026');
    await expect(accessible.getByText('Texto: Año 2020 é', { exact: true })).toHaveCount(2);
    expect(await accessible.locator('tbody th').allTextContents()).toEqual(['r0', 'r1', 'r2', 'r3']);
    await chartSelect(d, 'Tipo de gráfico').selectOption('column-proportional');
    await expect(d.getByRole('alert').filter({ hasText: /\S/ })).toContainText(/negativ/i);
    await expect(d.getByRole('button', { name: 'Insertar gráfico', exact: true })).toBeDisabled();
    await chartSelect(d, 'Tipo de gráfico').selectOption('column');
    await expect(d.getByRole('button', { name: 'Insertar gráfico', exact: true })).toBeEnabled();
    await audit(page, info, 'chart-modal', 'dialog[aria-label="Diseñar gráfico"]');
    await chartSelect(d, 'Tipo de gráfico').focus();
    await expect(chartSelect(d, 'Tipo de gráfico')).toBeFocused();
    await page.keyboard.press('Tab');
    expect(await d.evaluate((el) => el.contains(document.activeElement))).toBe(true);
    await page.keyboard.press('Shift+Tab');
    await expect(chartSelect(d, 'Tipo de gráfico')).toBeFocused();
    const indicator = await chartSelect(d, 'Tipo de gráfico').evaluate((el: Element) => {
        const s = getComputedStyle(el);
        return {
            outline: Number.parseFloat(s.outlineWidth) > 0 && s.outlineStyle !== 'none',
            shadow: s.boxShadow !== 'none',
        };
    });
    expect(indicator.outline || indicator.shadow).toBe(true);
    fs.writeFileSync(info.outputPath('focus-indicator.json'), JSON.stringify(indicator));
    await capture(page, info, 'errors-table-modal.png');
    await d.getByRole('button', { name: 'Cancelar', exact: true }).click();
    await expect(d).not.toBeVisible();
    await expect(page.getByRole('button', { name: 'Tablas de datos', exact: true })).toBeFocused();
    expect((await read(page, id)).document.pages[0].elements).toHaveLength(0);
    const delayedTable = fixtures.fixture(),
        delayed = await dataset(page, brand, delayedTable, 'Delayed chart preview');
    await page.getByRole('button', { name: 'Tablas de datos', exact: true }).click();
    const library = page.getByRole('dialog', { name: 'Tablas de datos de marca', exact: true });
    await library.getByTestId(`dataset-open-${delayed.id}`).click();
    await expect(
        library.getByRole('button', { name: 'Usar revisión guardada para gráfico', exact: true }),
    ).toBeEnabled();
    // Slow response: the real server answer is fetched, then held until the test releases it (standard page.route, no harness).
    const exportPath = `/brands/${brand}/studio/datasets/${delayed.id}/export`,
        rootButton = page.getByRole('button', { name: 'Tablas de datos', exact: true });
    const exactExport = (url: URL) =>
        url.pathname === exportPath &&
        JSON.stringify([...url.searchParams.entries()].sort()) ===
            JSON.stringify([
                ['format', 'json'],
                ['revision', '1'],
            ]);
    let routed = 0,
        captured = false,
        release!: () => void;
    const gate = new Promise<void>((resolve) => {
        release = resolve;
    });
    await page.route(
        (url) => exactExport(url),
        async (route) => {
            routed++;
            const real = await route.fetch();
            captured = true;
            await gate;
            await route.fulfill({ response: real });
        },
    );
    const requests: string[] = [],
        observeRequest = (request: any) => {
            if (request.method() === 'GET' && new URL(request.url()).pathname === exportPath)
                requests.push(request.url());
        };
    page.on('request', observeRequest);
    try {
        const responsePromise = page.waitForResponse(
            (response) => response.request().method() === 'GET' && exactExport(new URL(response.url())),
        );
        await library.getByRole('button', { name: 'Usar revisión guardada para gráfico', exact: true }).click();
        await expect.poll(() => captured).toBe(true);
        await expect(d.getByRole('button', { name: 'Insertar gráfico', exact: true })).toBeDisabled();
        await d.getByRole('button', { name: 'Cancelar', exact: true }).click();
        await expect(d).not.toBeVisible();
        await expect(rootButton).toBeFocused();
        expect((await read(page, id)).document.pages[0].elements).toHaveLength(0);
        release();
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(response.headers()['content-type']).toMatch(/^application\/json/i);
        expect(await response.json()).toEqual(delayedTable);
        // The late answer must not reopen the cancelled dialog, steal the focus nor insert anything.
        await expect(d).not.toBeVisible();
        await expect(rootButton).toBeFocused();
        await expect(page.getByTestId('studio-layer')).toHaveCount(0);
        expect((await read(page, id)).document.pages[0].elements).toHaveLength(0);
        await choose(page, delayed.id);
        const preview = d.getByRole('img', { name: 'Vista previa del gráfico con los datos guardados', exact: true });
        await expect(preview).toBeVisible();
        await expect(d.getByRole('button', { name: 'Insertar gráfico', exact: true })).toBeEnabled();
        await d.getByRole('button', { name: 'Ver datos del gráfico', exact: true }).click();
        const original = d.getByRole('table', {
            name: 'Categorías y series seleccionadas, tipos y valores originales',
            exact: true,
        });
        await expect(original.locator('tbody tr')).toHaveCount(4);
        expect(await original.locator('tbody td').allTextContents()).toEqual(
            delayedTable.rows.flatMap((row: any) =>
                row.values
                    .slice(0, 2)
                    .map((cell: any) =>
                        cell === null ? 'Vacío (null)' : `${typeof cell === 'number' ? 'Número' : 'Texto'}: ${cell}`,
                    ),
            ),
        );
        expect(await original.locator('tbody th').allTextContents()).toEqual(
            delayedTable.rows.map((row: any) => row.id),
        );
        await d.getByRole('button', { name: 'Cancelar', exact: true }).click();
        await expect(d).not.toBeVisible();
        await expect(rootButton).toBeFocused();
        expect(routed, 'the slow export is requested once and reused from cache on reopen').toBe(1);
        expect(requests).toHaveLength(1);
        expect((await read(page, id)).document.pages[0].elements).toHaveLength(0);
    } finally {
        release();
        page.off('request', observeRequest);
        await page.unroute((url) => exactExport(url)).catch(() => {});
    }
    const raw = JSON.stringify(fixtures.fixture()).replace('10,20', '9007199254740993,20');
    const response = await web(
        page,
        'POST',
        `/brands/${brand}/studio/datasets`,
        `{"name":"Precision raw","table":${raw}}`,
    );
    expect(response.status).toBe(201);
    await choose(page, JSON.parse(response.text).dataset.id);
    await expect(d.getByRole('alert').filter({ hasText: /\S/ })).toContainText(/precisi/i);
    await chartSelect(d, 'Precisión').selectOption('approximate');
    await expect(d.getByRole('button', { name: 'Insertar gráfico', exact: true })).toBeEnabled();
    await d.getByRole('button', { name: 'Ver datos del gráfico', exact: true }).click();
    await expect(d.getByRole('table')).toContainText('9007199254740993');
    await apply(page);
    await edit(page);
    await d.getByRole('tab', { name: '2 · Estilo', exact: true }).click();
    await chartSelect(d, 'Tipografía').selectOption('local:Inter');
    await d.getByLabel('Tamaño de letra', { exact: true }).fill('22');
    await chartSelect(d, 'Peso').selectOption('700');
    await chartSelect(d, 'Estilo').selectOption('italic');
    await chartSelect(d, 'Etiquetas de valores').selectOption('raw');
    await chartSelect(d, 'Posición de etiquetas').selectOption('inside');
    for (const name of ['Mostrar leyenda', 'Mostrar rejilla', 'Mostrar ejes', 'Mostrar categorías'])
        await d.getByLabel(name, { exact: true }).uncheck();
    await apply(page);
    expect((await read(page, id)).document.pages[0].elements.at(-1).chart.style).toMatchObject({
        fontFamily: 'Inter',
        fontSize: 22,
        fontWeight: 700,
        fontStyle: 'italic',
        legend: false,
        show_grid: false,
        show_axis: false,
        category_labels: false,
        value_labels: 'raw',
        label_position: 'inside',
    });
    await page.getByRole('tab', { name: 'Propiedades', exact: true }).click();
    await expect(
        page.getByRole('button', { name: 'Editar configuración y datos del gráfico', exact: true }),
    ).toBeVisible();
    await expect(page.getByLabel('Color de relleno', { exact: true })).toHaveCount(0);
    await audit(page, info, 'inspector', 'section[aria-label="Propiedades del elemento"]');
    await capture(page, info, 'inspector.png');
    const empty = await dataset(
        page,
        brand,
        {
            columns: [
                { id: 'category', label: 'Año' },
                { id: 's0', label: 'Serie 1' },
            ],
            rows: [],
        },
        'Historical empty B4',
    );
    await choose(page, empty.id);
    await configure(page, 'column-grouped', ['s0']);
    await apply(page);
    const before = (await read(page, id)).document.pages[0].elements.at(-1);
    expect(before.chart.binding.dataset.revision).toBe(1);
    const advanced = await web(page, 'PUT', `/brands/${brand}/studio/datasets/${empty.id}`, {
        name: 'Current now has rows',
        revision: 1,
        table: {
            columns: [
                { id: 'category', label: 'Año' },
                { id: 's0', label: 'Serie 1' },
            ],
            rows: [{ id: 'new_row', values: ['Current only', 25] }],
        },
    });
    expect(advanced.status).toBe(200);
    expect(JSON.parse(advanced.text).dataset.revision).toBe(2);
    await page.reload();
    await page.getByRole('tab', { name: 'Capas', exact: true }).click();
    const layers = page.getByTestId('studio-layer');
    await expect(layers).toHaveCount(2);
    // The historical chart was inserted last, so it is the frontmost layer.
    await layers.first().locator('button[aria-pressed]').click();
    await edit(page);
    await d.getByRole('button', { name: 'Ver datos del gráfico', exact: true }).click();
    await expect(d.getByRole('table').locator('tbody tr')).toHaveCount(0);
    await expect(d.getByRole('status').filter({ hasText: '0 filas' })).toBeVisible();
    await expect(chartSelect(d, 'Categoría')).toHaveValue('category');
    await expect(d.getByLabel('Serie 1', { exact: true })).toBeChecked();
    await expect(d.getByRole('button', { name: 'Aplicar gráfico', exact: true })).toBeEnabled();
    await audit(page, info, 'empty-historic', 'dialog[aria-label="Diseñar gráfico"]');
    await capture(page, info, 'empty-historic.png');
    await apply(page);
    const after = (await read(page, id)).document.pages[0].elements.at(-1);
    expect(after.chart).toEqual(before.chart);
    fs.writeFileSync(
        info.outputPath('empty-historic.json'),
        JSON.stringify(
            {
                current_revision: 2,
                historical_rows: 0,
                reference_before: before.chart.binding.dataset,
                reference_after: after.chart.binding.dataset,
                style_before: before.chart.style,
                style_after: after.chart.style,
                category: after.chart.binding.category_column,
                series: after.chart.binding.series_columns,
            },
            null,
            2,
        ),
    );
});

test('E2E28.04 real 1000 rows twelve series twelve thousand bars shared SVG PNG semantic independent oracle guarded', async ({
    page,
}, info) => {
    const { brand, id } = await setup(page, info),
        table = fixtures.fixture({ dense: true });
    expect(table.rows).toHaveLength(1000);
    expect(table.columns).toHaveLength(13);
    const saved = await dataset(page, brand, table, '1000 rows 12 series');
    await choose(page, saved.id);
    await configure(
        page,
        'column-grouped',
        Array.from({ length: 12 }, (_, i) => `s${i}`),
    );
    await apply(page);
    const snapshot = await read(page, id),
        layer = snapshot.document.pages[0].elements[0];
    expect(Buffer.byteLength(JSON.stringify(snapshot.document))).toBeLessThanOrEqual(2 * 1024 * 1024);
    const observation = await clientExports(page, info, 'dense-12000', layer, table);
    expect(observation.items.filter((i: { id: string }) => i.id.startsWith(`${layer.id}:bar:`))).toHaveLength(12000);
    await capture(page, info, 'dense-screen.png');
    const pageNegative = structuredClone(snapshot.document);
    pageNegative.pages[0].elements = [
        { ...layer, id: 'budget-a' },
        { ...layer, id: 'budget-b' },
    ];
    const docNegative = structuredClone(snapshot.document);
    docNegative.pages = Array.from({ length: 9 }, (_, i) => ({
        ...docNegative.pages[0],
        id: `budget-page-${i}`,
        elements: [{ ...layer, id: `budget-layer-${i}` }],
    }));
    const budgets = [];
    for (const [scope, document] of [
        ['page', pageNegative],
        ['document', docNegative],
    ] as const) {
        const bytes = Buffer.byteLength(JSON.stringify(document));
        expect(bytes).toBeLessThan(2 * 1024 * 1024);
        expect(document.pages.every((p: any) => p.elements.length <= 500)).toBe(true);
        const route = `/brands/${brand}/studio/designs`,
            expected = isolation.expectHttp(policies.get(page), 'POST', route, 422);
        const result = await web(page, 'POST', route, { name: `QA budget ${scope}`, document });
        expect(result.status).toBe(422);
        expected.asserted = true;
        const failure = JSON.parse(result.text);
        expect(JSON.stringify(failure)).toContain('presupuesto de gráficos');
        expect(Object.keys(failure.errors)).toContain(scope === 'page' ? 'document.pages.0' : 'document');
        budgets.push({
            scope,
            bytes,
            pages: document.pages.length,
            layers: document.pages.map((p: any) => p.elements.length),
            expected_primitives_per_chart: 25100,
            status: result.status,
            error: JSON.parse(result.text),
        });
    }
    fs.writeFileSync(info.outputPath('budget-negative.json'), JSON.stringify(budgets, null, 2));
    fs.writeFileSync(
        info.outputPath('stress-scope.json'),
        JSON.stringify(
            {
                rows: 1000,
                series: 12,
                bars: 12000,
                fixture_json_bytes: Buffer.byteLength(JSON.stringify(table)),
                large_52MB_stress: false,
                quota_lru_scaled_policy_only: true,
            },
            null,
            2,
        ),
    );
});
