import { expect, type Page, type TestInfo } from '@playwright/test';
import fs from 'node:fs';
import crypto from 'node:crypto';
import path from 'node:path';
import AxeBuilder from '@axe-core/playwright';
import { artisan, cleanComposerBrands, e2eUser, expectNoOverflow, loginAs, stamp } from '../helpers';
import { delivered, observeSvg, privateFontReference } from './studio-chart-observer';
import fixtures from '../isolated/charts/fixtures.cjs';
import controls from './studio-chart-controls.cjs';
export const chartSelect = controls.chartSelect;
export const chartDialog = (page: Page) => page.getByRole('dialog', { name: 'Diseñar gráfico', exact: true });
export const datasetsDialog = (page: Page) =>
    page.getByRole('dialog', { name: 'Tablas de datos de marca', exact: true });
export function assertReadableAxisTicks(svg: any, layer: any) {
    const ticks = svg.items.filter((item: any) => item.id.startsWith(`${layer.id}:tick:`));
    expect(ticks.map((item: any) => item.text)).toEqual(['-100', '-66.7', '-33.3', '0', '33.3', '66.7', '100']);
    expect(layer).toMatchObject({ width: 800, height: 500 });
    for (const tick of ticks) {
        const effective = Number.parseFloat(tick.fontSize) * Math.hypot(tick.matrix[0], tick.matrix[1]);
        expect(effective, `Effective SVG axis font for ${tick.text}`).toBeGreaterThanOrEqual(12);
    }
}
export async function web(page: Page, method: string, url: string, body?: any) {
    return page.evaluate(
        async ({ method, url, body }) => {
            const token = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
            const response = await fetch(url, {
                method,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
                ...(body === undefined ? {} : { body: typeof body === 'string' ? body : JSON.stringify(body) }),
            });
            return { status: response.status, text: await response.text() };
        },
        { method, url, body },
    );
}
export async function setup(page: Page, info: TestInfo) {
    const user = e2eUser(info.project.name);
    cleanComposerBrands(user.email);
    const brand = artisan(
        `$u=App\\Models\\User::where('email','${user.email}')->firstOrFail();$b=App\\Models\\Brand::factory()->for($u)->create(['name'=>'e2e-composer-charts-${stamp()}']);echo 'CHART_BRAND:'.$b->uuid;`,
    ).match(/CHART_BRAND:([a-f0-9-]{36})/)![1];
    await loginAs(page, user);
    await page.goto(`/studio?brand_id=${brand}`);
    await page.getByRole('button', { name: 'Nuevo diseño', exact: true }).click();
    await page
        .getByRole('dialog', { name: 'Nuevo diseño', exact: true })
        .getByRole('button', { name: 'Crear diseño', exact: true })
        .click();
    await expect(page).toHaveURL(/\/studio\/designs\/[a-f0-9-]{36}\/edit$/);
    return { user, brand, id: page.url().match(/designs\/([a-f0-9-]{36})/)![1] };
}
export async function read(page: Page, id: string) {
    const result = await web(page, 'GET', `/studio/designs/${id}`);
    expect(result.status).toBe(200);
    return JSON.parse(result.text).design;
}
export async function save(page: Page) {
    await page.getByRole('button', { name: 'Guardar ahora', exact: true }).click();
    await expect(page.getByTestId('studio-save-status')).toHaveText('Guardado');
}
export async function dataset(page: Page, brand: string, table: any, name = 'Analítica é 2026') {
    const result = await web(page, 'POST', `/brands/${brand}/studio/datasets`, { name, table });
    expect(result.status).toBe(201);
    return JSON.parse(result.text).dataset;
}
export async function choose(page: Page, id: string) {
    await page.getByRole('button', { name: 'Tablas de datos', exact: true }).click();
    const d = datasetsDialog(page);
    await d.getByTestId(`dataset-open-${id}`).click();
    const select = d.getByRole('button', { name: 'Usar revisión guardada para gráfico', exact: true });
    await expect(select).toBeEnabled();
    await select.click();
    await expect(chartDialog(page)).toBeVisible();
}
export async function edit(page: Page) {
    await page.getByRole('tab', { name: 'Propiedades', exact: true }).click();
    await page.getByRole('button', { name: 'Editar configuración y datos del gráfico', exact: true }).click();
    await expect(chartDialog(page)).toBeVisible();
}
export async function configure(page: Page, kind: string, series: string[], font?: { id: string }) {
    const d = chartDialog(page);
    await expect(d.getByRole('button', { name: /^(Insertar|Aplicar) gráfico$/ })).toBeEnabled();
    const tableReads: string[] = [];
    const observer = (request: any) => {
        if (
            request.method() === 'GET' &&
            /^\/brands\/[a-f0-9-]{36}\/studio\/datasets\/[a-f0-9-]{36}\/table$/.test(new URL(request.url()).pathname)
        )
            tableReads.push(new URL(request.url()).pathname);
    };
    page.on('request', observer);
    await d.getByRole('tab', { name: '1 · Datos', exact: true }).click();
    await chartSelect(d, 'Tipo de gráfico').selectOption(kind);
    await chartSelect(d, 'Categoría').selectOption('category');
    for (const [index] of series.entries()) await d.getByLabel(`Serie ${index + 1}`, { exact: true }).setChecked(true);
    await d.getByRole('tab', { name: '2 · Estilo', exact: true }).click();
    for (const [label, value] of Object.entries({
        Título: 'QA 2026 é Ω',
        Subtítulo: 'Datos originales',
        'Fuente de datos': 'Fixture propia',
        'Título del eje X': 'Categorías',
        'Título del eje Y': 'Valores',
        'Paleta propia · hex separados por comas': fixtures.palette.join(', '),
        'Tamaño de letra': '18',
        'Color del texto': '#172133',
        'Color de ejes': '#506070',
        'Color de rejilla': '#dce4ec',
        Fondo: '#f4f7fa',
        'Límite visual de categoría': '12',
        'Número de marcas del eje': '7',
        'Separación de categorías': '0.25',
        'Separación de series': '0.15',
    }))
        await d.getByLabel(label, { exact: true }).fill(value);
    if (font) {
        await chartSelect(d, 'Tipografía').selectOption(`font:${font.id}`);
    } else {
        await chartSelect(d, 'Peso').selectOption('400');
    }
    await chartSelect(d, 'Estilo').selectOption('normal');
    await chartSelect(d, 'Posición de leyenda').selectOption('right');
    await chartSelect(d, 'Etiquetas de valores').selectOption(kind.includes('proportional') ? 'percentage' : 'raw');
    await chartSelect(d, 'Posición de etiquetas').selectOption('outside');
    for (const label of ['Mostrar leyenda', 'Mostrar rejilla', 'Mostrar ejes', 'Mostrar categorías']) {
        await d.getByLabel(label, { exact: true }).uncheck();
        await d.getByLabel(label, { exact: true }).check();
    }
    await d
        .getByLabel('Mínimo del dominio · vacío = automático', { exact: true })
        .fill(kind.includes('proportional') ? '0' : '-100');
    await d.getByLabel('Máximo del dominio · vacío = automático', { exact: true }).fill('100');
    await expect(
        d.getByRole('img', { name: 'Vista previa del gráfico con los datos guardados', exact: true }),
    ).toBeVisible();
    await expect(d.getByRole('button', { name: /^(Insertar|Aplicar) gráfico$/ })).toBeEnabled();
    page.off('request', observer);
    expect(tableReads, 'Changing chart controls must reuse the completed saved resource').toEqual([]);
}
export async function apply(page: Page) {
    await chartDialog(page)
        .getByRole('button', { name: /^(Insertar|Aplicar) gráfico$/ })
        .click();
    await expect(chartDialog(page)).not.toBeVisible();
    await save(page);
}
export async function capture(page: Page, info: TestInfo, name: string) {
    await expectNoOverflow(page);
    await page.screenshot({ path: info.outputPath(name), fullPage: true });
}
export async function audit(page: Page, info: TestInfo, name: string, selector: string) {
    const report = await new AxeBuilder({ page }).include(selector).analyze();
    fs.writeFileSync(info.outputPath(`axe-${name}.json`), JSON.stringify(report, null, 2));
    expect(report.violations).toEqual([]);
    expect(report.incomplete).toEqual([]);
}
export async function clientExports(page: Page, info: TestInfo, name: string, layer: any, table: any) {
    await page.getByRole('button', { name: 'Exportar', exact: true }).click();
    const d = page.getByRole('dialog', { name: 'Exportar diseño', exact: true });
    const outputs: any[] = [];
    let svg: any,
        xml = '';
    for (const format of ['svg', 'png']) {
        await chartSelect(d, 'Formato').selectOption(format);
        const result = await delivered(
            page,
            () => d.getByRole('button', { name: 'Descargar', exact: true }).click(),
            info.outputPath(`${name}.${format}`),
        );
        outputs.push({ format, ...result.meta });
        if (format === 'svg') {
            xml = result.bytes.toString('utf8');
            svg = await observeSvg(page, xml, layer, table);
            if (name === 'column' || name === 'bar') assertReadableAxisTicks(svg, layer);
        }
    }
    if (layer.chart.style.font_id) {
        const font = JSON.parse(fs.readFileSync(info.outputPath('font-metadata.json'), 'utf8'));
        await privateFontReference(page, xml, svg, font, info.outputPath(name));
    }
    fs.writeFileSync(info.outputPath(`${name}-svg-observer.json`), JSON.stringify(svg, null, 2));
    fs.writeFileSync(info.outputPath(`${name}-deliveries.json`), JSON.stringify(outputs, null, 2));
    await d.getByRole('button', { name: 'Cerrar exportación', exact: true }).click();
    return svg;
}
export async function uploadFont(page: Page, info: TestInfo, format = 'ttf') {
    await page.getByRole('button', { name: 'Tipografías de marca', exact: true }).click();
    const d = page.getByRole('dialog', { name: 'Tipografías de marca', exact: true });
    await d.getByLabel('Nombre de la tipografía').fill('QA C3 Space Grotesk');
    const pending = page.waitForResponse(
        (r) =>
            r.request().method() === 'POST' &&
            /\/brands\/[a-f0-9-]{36}\/studio\/fonts$/.test(new URL(r.url()).pathname),
    );
    await d
        .getByLabel('Subir tipografía', { exact: true })
        .setInputFiles(path.resolve(`tests/Fixtures/fonts/SpaceGrotesk-Variable.${format}`));
    const response = await pending;
    expect(response.status()).toBe(201);
    const font = (await response.json()).font;
    expect(font.status).toBe('ready');
    expect(font.format).toBe('woff2');
    await d.getByRole('button', { name: `Vista previa de tipografía ${font.name}`, exact: true }).click();
    await expect
        .poll(
            () =>
                page.evaluate(
                    (family) =>
                        Array.from(document.fonts).some((face) => face.family === family && face.status === 'loaded'),
                    font.css_family,
                ),
            { timeout: 15000, message: 'Exact private FontFace must finish loading before continuing' },
        )
        .toBe(true);
    await expect(d.getByText('Una idea con personalidad. Aa Bb 0123', { exact: true })).toBeVisible({ timeout: 5000 });
    await d.getByRole('button', { name: 'Cerrar tipografías de marca', exact: true }).click();
    const original = fs.readFileSync(path.resolve(`tests/Fixtures/fonts/SpaceGrotesk-Variable.${format}`));
    fs.writeFileSync(
        info.outputPath('font-upload-source.json'),
        JSON.stringify(
            { format, bytes: original.length, sha256: crypto.createHash('sha256').update(original).digest('hex') },
            null,
            2,
        ),
    );
    fs.writeFileSync(info.outputPath('font-metadata.json'), JSON.stringify(font, null, 2));
    return font;
}
