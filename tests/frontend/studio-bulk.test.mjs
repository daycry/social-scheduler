import assert from 'node:assert/strict';
import test from 'node:test';
import {
    buildTable, correction, createSummary, decodeTableFile, detectDelimiter, emptyPublication, keepEdits, mappingPayload, mergeMapping, parseCells,
    publicationErrors, publicationPayload, removeRow, requestFor, restoreDraft, runProgress, setCells, stepOf, tableText, unsavedRows, usedColumns, withoutEdit, validationIssues,
} from '../../resources/js/Studio/bulk.js';

const limits = { rows: 100, columns: 30 };
const table = (text, max = limits) => buildTable(parseCells(text), max);

test('las celdas pegadas desde una hoja de cálculo se leen con sus saltos de línea y comillas', () => {
    const read = table('Título\tPrecio\tFoto\r\n"Pan\nde pueblo"\t1,20 €\tpan.jpg\r\n"Leche ""fresca"""\t0,95 €\tleche.jpg\r\n');
    assert.deepEqual(read, { columns: ['Título', 'Precio', 'Foto'], rows: [['Pan\nde pueblo', '1,20 €', 'pan.jpg'], ['Leche "fresca"', '0,95 €', 'leche.jpg']], skipped: 0 });
});

test('un CSV se separa por punto y coma o por coma, y una sola columna no se parte', () => {
    assert.equal(detectDelimiter('a;b,c;d'), ';');
    assert.equal(detectDelimiter('"uno;dos",b'), ',');
    assert.equal(detectDelimiter('Título\nHola, mundo; adiós'), null);
    assert.deepEqual(table('\uFEFFTítulo;Precio\nPan;1,20').rows, [['Pan', '1,20']]);
    assert.deepEqual(table('Título\nHola, mundo').rows, [['Hola, mundo']]);
    assert.deepEqual(table('a\tb\n"Hola" y adiós\t2').rows, [['"Hola" y adiós', '2']]);
    assert.throws(() => parseCells('a,b\n"sin cerrar,2'), /comillas/);
});

test('las filas y columnas vacías se quitan y se cuentan solo las intermedias', () => {
    const read = table('\t\t\nTítulo\t\tPrecio\t\nPan\t\t1\t\n\t\t\t\nLeche\t\t2\t\n\t\t\t\n');
    assert.deepEqual(read, { columns: ['Título', 'Precio'], rows: [['Pan', '1'], ['Leche', '2']], skipped: 1 });
});

test('una tabla que no sirve explica qué cambiar', () => {
    assert.throws(() => table('  \n'), /Todavía no hay datos/);
    assert.throws(() => table('Título\tPrecio'), /Solo hay una fila/);
    assert.throws(() => table('Título\t\nPan\t1'), /La columna 2 no tiene nombre/);
    assert.throws(() => table('Título\tTÍTULO\nPan\t1'), /dos columnas llamadas «TÍTULO»/);
    assert.throws(() => table('a\n1\n2\n3', { rows: 2, columns: 30 }), /tiene 3 filas y un lote admite 2/);
    assert.throws(() => table('a\tb\n1\t2', { rows: 2, columns: 1 }), /tiene 2 columnas y un lote admite 1/);
});

test('un CSV guardado por Excel en Windows-1252 o UTF-16 conserva sus tildes, y un .xlsx se rechaza', () => {
    const bytes = (...values) => new Uint8Array(values).buffer;
    assert.equal(decodeTableFile(bytes(0x54, 0xed, 0x74, 0x75, 0x6c, 0x6f)), 'Título');
    assert.equal(decodeTableFile(new TextEncoder().encode('Título').buffer), 'Título');
    assert.equal(decodeTableFile(bytes(0xff, 0xfe, 0xed, 0x00, 0x61, 0x00)), 'ía');
    assert.throws(() => decodeTableFile(bytes(0x50, 0x4b, 3, 4)), /hoja de cálculo/);
    assert.throws(() => decodeTableFile(new ArrayBuffer(2_000_001)), /demasiado grande/);
});

test('corregir o quitar una fila no toca las demás y una fila que se vacía sale de la tabla', () => {
    const source = table('a\tb\n1\t2\n3\t');
    assert.deepEqual(setCells(source, 2, { b: ' 4 ' }).rows, [['1', '2'], ['3', '4']]);
    assert.deepEqual(setCells(source, 2, { a: '' }).rows, [['1', '2']]);
    assert.deepEqual(removeRow(source, 1).rows, [['3', '']]);
    assert.deepEqual(source.rows, [['1', '2'], ['3', '']]);
});

test('el mapeo toma la propuesta del servidor y conserva lo elegido mientras exista la columna', () => {
    const slots = [{ key: 'text:a' }, { key: 'image:b' }, { key: 'text:c' }];
    const proposal = { slots: [{ slot: 'text:a', column: 'Título' }], name_column: 'Nombre' };
    const first = mergeMapping(slots, proposal, null, ['Título', 'Foto', 'Nombre']);
    assert.deepEqual(first, { slots: { 'text:a': 'Título', 'image:b': '', 'text:c': '' }, name_column: 'Nombre' });
    const chosen = { slots: { ...first.slots, 'text:a': 'Foto', 'image:b': 'Vieja' }, name_column: 'Título' };
    assert.deepEqual(mergeMapping(slots, proposal, chosen, ['Título', 'Foto', 'Nombre']), { slots: { 'text:a': 'Foto', 'image:b': '', 'text:c': '' }, name_column: 'Título' });
    assert.deepEqual(mappingPayload({ slots: { 'text:a': 'Título', 'image:b': '' }, name_column: '' }), { slots: [{ slot: 'text:a', column: 'Título' }], name_column: null });
});

test('las publicaciones envían solo el modo de fechas elegido y avisan de lo que falta', () => {
    const publication = emptyPublication();
    assert.equal(publicationPayload(publication), null);
    assert.deepEqual(publicationErrors(publication), {});
    publication.enabled = true;
    publication.schedule = { ...publication.schedule, mode: 'weekdays', time: '' };
    assert.deepEqual(Object.keys(publicationErrors(publication)), ['targets', 'start_date', 'time', 'weekdays']);
    publication.targets = { cuenta: { content_type: 'pinterest_pin', board: '9' } };
    publication.schedule = { mode: 'weekdays', column: 'Fecha', start_date: '2026-12-22', time: '09:30', every_days: 7, weekdays: [5, 1] };
    assert.deepEqual(publicationErrors(publication), {});
    assert.deepEqual(publicationPayload(publication), {
        targets: [{ account_id: 'cuenta', content_type: 'pinterest_pin', options: { pinterest_board_id: '9' } }], text_column: null,
        schedule: { mode: 'weekdays', start_date: '2026-12-22', time: '09:30', weekdays: [1, 5] },
    });
    publication.schedule.mode = 'cadence';
    publication.schedule.every_days = '';
    assert.deepEqual(Object.keys(publicationErrors(publication)), ['every_days']);
    publication.schedule.mode = 'none';
    assert.equal(publicationPayload(publication).schedule, null);
});

test('el botón dice cuántos diseños y borradores se crean y cuántas filas quedan fuera', () => {
    assert.deepEqual(createSummary({ ready: 1, with_problems: 0 }, false), { action: 'Crear 1 diseño', left: '' });
    const { action, left } = createSummary({ ready: 19, with_problems: 1 }, true);
    assert.equal(action, 'Crear 19 diseños y 19 borradores');
    assert.match(left, /^1 fila se queda fuera/);
});

test('la clave se mantiene al reintentar lo mismo y cambia con el contenido', () => {
    let next = 0;
    const key = () => `k${++next}`;
    const first = requestFor(null, { a: 1 }, key);
    assert.equal(requestFor(first, { a: 1 }, key), first);
    assert.equal(requestFor(JSON.parse(JSON.stringify(first)), { a: 1 }, key).key, 'k1');
    assert.equal(requestFor(first, { a: 2 }, key).key, 'k2');
});

test('el progreso se lee en texto y cuenta lo terminado', () => {
    assert.deepEqual(runProgress({ total: 4, status: 'processing', counts: { pending: 1, exporting: 0, ready: 1, failed: 1, cancelled: 1 } }), {
        done: 3, percent: 75, text: '1 de 4 filas listas · 1 con un problema · 1 cancelada', active: true,
    });
    assert.equal(runProgress({ total: 1, status: 'completed', counts: { pending: 0, exporting: 0, ready: 1, failed: 0, cancelled: 0 } }).text, '1 de 1 fila lista');
});

test('una corrección lleva solo lo que ha cambiado', () => {
    const item = { id: 'i', values: ['Pan', '1', 'x.jpg'] };
    assert.deepEqual(correction(item, ['Título', 'Precio', 'Foto'], { values: { Título: 'Pan', Foto: 'y.jpg ' }, scheduled_at: '2026-12-22T10:00' }, '2026-12-22T10:00'), { id: 'i', values: [{ column: 'Foto', value: 'y.jpg' }] });
    assert.deepEqual(correction(item, ['Título', 'Precio', 'Foto'], { values: {}, scheduled_at: '2026-12-23T10:00' }, ''), { id: 'i', scheduled_at: '2026-12-23T10:00' });
    assert.deepEqual(usedColumns({ columns: ['a', 'b', 'c', 'd'], mapping: { slots: [{ slot: 's', column: 'c' }], name_column: null }, publication: { text_column: 'a', schedule: null } }), ['a', 'c']);
});

test('la tabla corregida vuelve a texto y se lee igual', () => {
    const source = { columns: ['Título, grande', 'Precio'], rows: [['"Hola" y adiós', 'uno\tdos'], ['a;b', 'tres\ncuatro'], ['', 'x']] };
    assert.deepEqual(table(tableText(source)), { ...source, skipped: 0 });
    const single = { columns: ['Frase, corta'], rows: [['uno, dos; tres']] };
    assert.deepEqual(table(tableText(single)), { ...single, skipped: 0 });
});

test('cada error del servidor lleva a su paso', () => {
    assert.deepEqual(['source.rows', 'mapping.slots', 'publication.targets.0', 'export', 'design', 'run'].map(stepOf), [0, 1, 2, 2, 3, 3]);
    assert.deepEqual(validationIssues({ errors: { source: ['Uno', 'Dos'] } }), [{ field: 'source', message: 'Uno' }, { field: 'source', message: 'Dos' }]);
    assert.deepEqual(validationIssues(null), []);
});

test('al recargar se recupera el trabajo sin huecos ni cuentas que ya no existen', () => {
    assert.equal(restoreDraft(null, [], []), null);
    const publication = { ...emptyPublication(), enabled: true, targets: { a: { content_type: 'x', board: '' }, b: { content_type: 'x', board: '' } } };
    const stored = JSON.stringify({ step: 3, text: 'a\n1', mapping: { slots: { uno: 'a', viejo: 'a' }, name_column: '' }, publication, name: '', images: {}, request: { key: 'k', body: '{}' } });
    const draft = restoreDraft(stored, [{ key: 'uno' }, { key: 'dos' }], [{ id: 'a' }]);
    assert.deepEqual(draft.mapping.slots, { uno: 'a', dos: '' });
    assert.deepEqual(Object.keys(draft.publication.targets), ['a']);
    assert.equal(draft.request.key, 'k');
    assert.equal(restoreDraft(JSON.stringify({ step: 0, text: ' ', mapping: null, publication }), [], []), null);
});

test('unas pulgadas en la cabecera no esconden los separadores que las siguen', () => {
    assert.equal(detectDelimiter('Tamaño 5"\tTexto\n1\t2'), '\t');
    assert.equal(detectDelimiter('Medida 5";Precio, IVA;Foto'), ';');
    assert.equal(detectDelimiter('"Dice ""a;b;c""",Precio'), ',');
    assert.deepEqual(table('Tamaño 5"\tTexto\n1\t2'), { columns: ['Tamaño 5"', 'Texto'], rows: [['1', '2']], skipped: 0 });
});

test('la línea «sep=» de Excel fija el separador y no es una fila', () => {
    assert.deepEqual(table('sep=;\r\nA, con coma;B\r\n1;2'), { columns: ['A, con coma', 'B'], rows: [['1', '2']], skipped: 0 });
    assert.deepEqual(table('\uFEFFSEP=|\nA|B\n1|2').columns, ['A', 'B']);
    assert.deepEqual(table('sep=\tA\n1\t2').columns, ['sep=', 'A']);
});

test('guardar o quitar una fila conserva lo escrito en las demás, también cuando cambian de número', () => {
    const edits = { 1: { a: 'uno' }, 3: { a: 'tres', b: 'x' }, 4: { a: 'cuatro' } };
    assert.deepEqual(withoutEdit(edits, 3, false), { 1: { a: 'uno' }, 4: { a: 'cuatro' } });
    assert.deepEqual(withoutEdit(edits, 3, true), { 1: { a: 'uno' }, 3: { a: 'cuatro' } });
    assert.deepEqual(withoutEdit(edits, 2, true), { 1: { a: 'uno' }, 2: { a: 'tres', b: 'x' }, 3: { a: 'cuatro' } });
});

test('solo cuenta como sin guardar lo que se ve y es distinto de la tabla', () => {
    const source = table('a\tb\n1\t2\n3\t4\n5\t6');
    const problem = (column) => ({ code: 'x', column, message: '' });
    const rows = [
        { position: 1, problems: [problem('a')], warnings: [] },
        { position: 2, problems: [], warnings: [problem('b')] },
        { position: 3, problems: [], warnings: [] },
    ];
    assert.deepEqual(keepEdits({ 1: { a: 'x', b: 'y' }, 2: { b: 'z' }, 3: { a: 'w' } }, rows), { 1: { a: 'x' }, 2: { b: 'z' } });
    assert.deepEqual(unsavedRows({ 1: { a: '1 ' }, 2: { b: 'z' } }, source), [2]);
});
