/** @import { BulkCorrection, BulkDraft, BulkEdits, BulkMapping, BulkPreviewRow, BulkPublicationState, BulkRunItem, BulkRunSummary, BulkSchedule, BulkTable } from '@/types/studio-bulk' */

/** Más que de sobra para cien filas de texto; un archivo mayor suele ser otro (un vídeo, un Excel con fotos). */
export const MAX_TABLE_BYTES = 2_000_000;

export class BulkTableError extends Error {}

/** @param {number} count @param {string} one @param {string} many */
export const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

/**
 * Texto de un archivo CSV. Excel en español guarda a menudo en Windows-1252 y otras hojas de cálculo en UTF-16.
 * @param {ArrayBuffer} buffer
 */
export function decodeTableFile(buffer) {
    const bytes = new Uint8Array(buffer);
    if (bytes.length > MAX_TABLE_BYTES)
        throw new BulkTableError(
            'El archivo es demasiado grande para un lote. Guarda solo la hoja con los datos, en CSV.',
        );
    if ((bytes[0] === 0x50 && bytes[1] === 0x4b) || (bytes[0] === 0xd0 && bytes[1] === 0xcf)) {
        throw new BulkTableError(
            'Ese archivo es una hoja de cálculo. Guárdala como CSV o copia sus celdas y pégalas aquí.',
        );
    }
    if (bytes[0] === 0xff && bytes[1] === 0xfe) return new TextDecoder('utf-16le').decode(bytes);
    if (bytes[0] === 0xfe && bytes[1] === 0xff) return new TextDecoder('utf-16be').decode(bytes);
    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    } catch {
        return new TextDecoder('windows-1252').decode(bytes);
    }
}

/**
 * Separador de las celdas: el tabulador al pegar desde una hoja de cálculo; en un CSV, el que más se repite en la primera fila. Con una sola
 * columna no hay ninguno, y las comas de sus textos no parten la celda.
 * @param {string} text
 */
export function detectDelimiter(text) {
    const counts = { '\t': 0, ';': 0, ',': 0 };
    let quoted = false;
    let cell = '';
    for (let i = 0; i < text.length; i++) {
        const char = text[i];
        if (quoted) {
            if (char !== '"') continue;
            if (text[i + 1] === '"') i++;
            else quoted = false;
        } else if (char === '\n') break;
        else if (char in counts) {
            counts[/** @type {keyof typeof counts} */ (char)]++;
            cell = '';
        } else if (char === '"' && cell.trim() === '') quoted = true;
        else cell += char;
    }
    if (counts['\t']) return '\t';
    if (!counts[';'] && !counts[',']) return null;
    return counts[';'] >= counts[','] ? ';' : ',';
}

/**
 * Celdas de un texto separado por tabuladores, puntos y coma o comas, con comillas dobles para las celdas de varias líneas.
 * @param {string} text
 * @returns {string[][]}
 */
export function parseCells(text) {
    const content = text.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
    // Excel guarda a veces el separador en una primera línea «sep=;», que no es una fila.
    const declared = content.match(/^sep=([^\n])\n/i);
    const source = declared ? content.slice(declared[0].length) : content;
    const delimiter = declared ? declared[1] : detectDelimiter(source);
    /** @type {string[][]} */
    const rows = [];
    /** @type {string[]} */
    let row = [];
    let cell = '';
    let quoted = false;
    const endCell = () => {
        row.push(cell.trim());
        cell = '';
    };
    const endRow = () => {
        endCell();
        rows.push(row);
        row = [];
    };
    for (let i = 0; i < source.length; i++) {
        const char = source[i];
        if (quoted) {
            if (char !== '"') cell += char;
            else if (source[i + 1] === '"') {
                cell += '"';
                i++;
            } else {
                quoted = false;
                // Google Sheets copia sin escapar «"Hola" y adiós»: esas comillas son parte del texto.
                if (![delimiter, '\n', undefined].includes(source[i + 1])) cell = `"${cell}"`;
            }
        } else if (char === '"' && cell.trim() === '') {
            cell = '';
            quoted = true;
        } else if (char === delimiter) endCell();
        else if (char === '\n') endRow();
        else cell += char;
    }
    if (quoted) throw new BulkTableError('Falta cerrar unas comillas («"»): revisa las celdas que las llevan.');
    if (cell !== '' || row.length) endRow();
    return rows;
}

/** @param {string[]} row */
const isBlank = (row) => row.every((cell) => cell === '');

/**
 * Tabla lista para usar: la primera fila con datos son los nombres de columna. Las filas vacías y las columnas vacías sin nombre se quitan.
 * @param {string[][]} cells
 * @param {{rows: number, columns: number}} limits
 * @returns {BulkTable}
 */
export function buildTable(cells, limits) {
    const used = cells.filter((row) => !isBlank(row));
    if (used.length === 0)
        throw new BulkTableError(
            'Todavía no hay datos: pega las celdas con los nombres de columna en la primera fila.',
        );
    const width = Math.max(...used.map((row) => row.length));
    const kept = Array.from({ length: width }, (_, index) => index).filter((index) =>
        used.some((row) => (row[index] ?? '') !== ''),
    );
    const [columns, ...rows] = used.map((row) => kept.map((index) => row[index] ?? ''));
    const unnamed = columns.indexOf('');
    if (unnamed !== -1)
        throw new BulkTableError(
            `La columna ${kept[unnamed] + 1} no tiene nombre. La primera fila debe llevar los nombres de las columnas.`,
        );
    const names = columns.map((name) => name.replace(/\s+/g, ' '));
    const repeated = names.find(
        (name, index) =>
            names.findIndex((other) => other.toLocaleLowerCase('es') === name.toLocaleLowerCase('es')) !== index,
    );
    if (repeated) throw new BulkTableError(`Hay dos columnas llamadas «${repeated}». Cambia el nombre de una.`);
    if (rows.length === 0)
        throw new BulkTableError(
            'Solo hay una fila. La primera son los nombres de las columnas; añade debajo una fila por diseño.',
        );
    if (names.length > limits.columns)
        throw new BulkTableError(
            `La tabla tiene ${names.length} columnas y un lote admite ${limits.columns}. Quita las que no uses.`,
        );
    if (rows.length > limits.rows)
        throw new BulkTableError(
            `La tabla tiene ${rows.length} filas y un lote admite ${limits.rows}. Divídela en varios lotes.`,
        );
    return {
        columns: names,
        rows,
        skipped: cells.slice(cells.indexOf(used[0]), cells.lastIndexOf(used[used.length - 1]) + 1).filter(isBlank)
            .length,
    };
}

/**
 * Cambia celdas de una fila por nombre de columna. Una fila que se queda vacía sale de la tabla, igual que al leerla.
 * @param {BulkTable} table @param {number} position @param {Record<string, string>} cells
 * @returns {BulkTable}
 */
export function setCells(table, position, cells) {
    const rows = table.rows.map((row, i) =>
        i === position - 1 ? row.map((cell, j) => (cells[table.columns[j]] ?? cell).trim()) : row,
    );
    return { ...table, rows: rows.filter((row) => !isBlank(row)) };
}

/**
 * La tabla como texto que `parseCells` vuelve a leer igual: así las correcciones se ven al volver al primer paso.
 * @param {{columns: string[], rows: string[][]}} table
 */
export const tableText = ({ columns, rows }) =>
    [columns, ...rows]
        .map((row) => row.map((cell) => (/["\t\n,;]/.test(cell) ? `"${cell.replaceAll('"', '""')}"` : cell)).join('\t'))
        .join('\n');

/** @param {BulkTable} table @param {number} position @returns {BulkTable} */
export const removeRow = (table, position) => ({
    ...table,
    rows: table.rows.filter((_, index) => index !== position - 1),
});

/** Columnas que se pueden corregir de una fila: las de sus problemas y sus avisos. @param {Pick<BulkPreviewRow, 'problems' | 'warnings'>} row */
export const fixableColumns = ({ problems, warnings }) => [
    ...new Set([...problems, ...warnings].flatMap(({ column }) => column ?? [])),
];

/**
 * Lo escrito sin la fila que se acaba de guardar o quitar. Si salió de la tabla, las siguientes cambian de número.
 * @param {BulkEdits} edits @param {number} position @param {boolean} removed
 * @returns {BulkEdits}
 */
export const withoutEdit = (edits, position, removed) =>
    Object.fromEntries(
        Object.entries(edits)
            .filter(([row]) => Number(row) !== position)
            .map(([row, cells]) => [removed && Number(row) > position ? Number(row) - 1 : row, cells]),
    );

/**
 * Lo escrito en las celdas que la revisión sigue enseñando.
 * @param {BulkEdits} edits @param {Pick<BulkPreviewRow, 'position' | 'problems' | 'warnings'>[]} rows
 * @returns {BulkEdits}
 */
export const keepEdits = (edits, rows) =>
    Object.fromEntries(
        rows
            .map(
                (row) =>
                    /** @type {const} */ ([
                        row.position,
                        Object.fromEntries(
                            Object.entries(edits[row.position] ?? {}).filter(([column]) =>
                                fixableColumns(row).includes(column),
                            ),
                        ),
                    ]),
            )
            .filter(([, cells]) => Object.keys(cells).length),
    );

/** Filas con algo escrito distinto de lo que hay en la tabla. @param {BulkEdits} edits @param {BulkTable} table */
export const unsavedRows = (edits, { columns, rows }) =>
    Object.keys(edits)
        .map(Number)
        .filter((position) =>
            Object.entries(edits[position]).some(
                ([column, text]) => text.trim() !== rows[position - 1][columns.indexOf(column)],
            ),
        );

/** @returns {BulkPublicationState} */
export const emptyPublication = () => ({
    enabled: false,
    targets: {},
    text_column: '',
    schedule: { mode: 'none', column: '', start_date: '', time: '10:00', every_days: 7, weekdays: [] },
});

/**
 * Mapeo de la pantalla: lo elegido antes se conserva mientras su columna siga existiendo; el resto toma la propuesta del servidor.
 * @param {{key: string}[]} slots @param {BulkMapping} proposal @param {BulkDraft['mapping']} previous @param {string[]} columns
 * @returns {NonNullable<BulkDraft['mapping']>}
 */
export function mergeMapping(slots, proposal, previous, columns) {
    const proposed = new Map(proposal.slots.map(({ slot, column }) => [slot, column]));
    return {
        slots: Object.fromEntries(
            slots.map(({ key }) => [
                key,
                columns.includes(previous?.slots[key] ?? '')
                    ? /** @type {NonNullable<BulkDraft['mapping']>} */ (previous).slots[key]
                    : (proposed.get(key) ?? ''),
            ]),
        ),
        name_column: columns.includes(previous?.name_column ?? '')
            ? /** @type {NonNullable<BulkDraft['mapping']>} */ (previous).name_column
            : (proposal.name_column ?? ''),
    };
}

/** @param {NonNullable<BulkDraft['mapping']>} mapping @returns {BulkMapping} */
export const mappingPayload = ({ slots, name_column }) => ({
    slots: Object.entries(slots)
        .filter(([, column]) => column !== '')
        .map(([slot, column]) => ({ slot, column })),
    name_column: name_column || null,
});

/** @param {BulkPublicationState['schedule']} schedule @returns {BulkSchedule | null} */
function schedulePayload({ mode, column, start_date, time, every_days, weekdays }) {
    if (mode === 'column') return { mode, column };
    if (mode === 'cadence') return { mode, start_date, time, every_days: Number(every_days) };
    if (mode === 'weekdays') return { mode, start_date, time, weekdays: [...weekdays].sort((a, b) => a - b) };
    return null;
}

/** @param {BulkPublicationState} publication */
export const publicationPayload = (publication) =>
    publication.enabled
        ? {
              targets: Object.entries(publication.targets).map(([account_id, { content_type, board }]) => ({
                  account_id,
                  content_type,
                  ...(board ? { options: { pinterest_board_id: board } } : {}),
              })),
              text_column: publication.text_column || null,
              schedule: schedulePayload(publication.schedule),
          }
        : null;

/**
 * Lo que falta por elegir en el paso de publicaciones, por campo.
 * @param {BulkPublicationState} publication
 * @returns {Record<string, string>}
 */
export function publicationErrors(publication) {
    if (!publication.enabled) return {};
    const { mode, column, start_date, time, every_days, weekdays } = publication.schedule;
    /** @type {Record<string, string>} */
    const errors = {};
    if (Object.keys(publication.targets).length === 0) errors.targets = 'Elige al menos una cuenta.';
    if (mode === 'column' && !column) errors.column = 'Elige la columna que tiene las fechas.';
    if (mode === 'cadence' || mode === 'weekdays') {
        if (!start_date) errors.start_date = 'Elige el primer día.';
        if (!time) errors.time = 'Elige la hora.';
    }
    if (
        mode === 'cadence' &&
        !(Number.isInteger(Number(every_days)) && Number(every_days) >= 1 && Number(every_days) <= 365)
    )
        errors.every_days = 'Escribe un número de días entre 1 y 365.';
    if (mode === 'weekdays' && weekdays.length === 0) errors.weekdays = 'Marca al menos un día.';
    return errors;
}

/** Texto del botón y de lo que quedará fuera. @param {{ready: number, with_problems: number}} summary @param {boolean} withDrafts */
export function createSummary({ ready, with_problems: left }, withDrafts) {
    return {
        action: `Crear ${plural(ready, 'diseño', 'diseños')}${withDrafts ? ` y ${plural(ready, 'borrador', 'borradores')}` : ''}`,
        left:
            left === 0
                ? ''
                : left === 1
                  ? '1 fila se queda fuera. Puedes corregirla ahora o después de crear el lote.'
                  : `${left} filas se quedan fuera. Puedes corregirlas ahora o después de crear el lote.`,
    };
}

/**
 * Clave de la petición: se conserva mientras se pida lo mismo, para que un reintento tras un corte devuelva el lote ya creado, y cambia con el contenido.
 * @param {BulkDraft['request']} request @param {unknown} body @param {() => string} newKey
 * @returns {{key: string, body: string}}
 */
export function requestFor(request, body, newKey) {
    const content = JSON.stringify(body);
    return request?.body === content ? request : { key: newKey(), body: content };
}

/** @param {BulkRunSummary} run */
export function runProgress({ counts, total, status }) {
    const done = counts.ready + counts.failed + counts.cancelled;
    return {
        done,
        percent: total === 0 ? 0 : Math.round((done / total) * 100),
        text: [
            `${counts.ready} de ${plural(total, 'fila lista', 'filas listas')}`,
            counts.failed ? plural(counts.failed, 'con un problema', 'con problemas') : '',
            counts.cancelled ? plural(counts.cancelled, 'cancelada', 'canceladas') : '',
        ]
            .filter(Boolean)
            .join(' · '),
        active: status === 'pending' || status === 'processing',
    };
}

/**
 * Corrección de una fila: solo las celdas que han cambiado y, si se movió, la fecha.
 * @param {BulkRunItem} item @param {string[]} columns @param {{values: Record<string, string>, scheduled_at: string}} edited @param {string} original fecha local de partida
 * @returns {BulkCorrection}
 */
export function correction(item, columns, edited, original) {
    const values = Object.entries(edited.values)
        .filter(([column, value]) => value.trim() !== item.values[columns.indexOf(column)])
        .map(([column, value]) => ({ column, value: value.trim() }));
    return {
        id: item.id,
        ...(values.length ? { values } : {}),
        ...(edited.scheduled_at && edited.scheduled_at !== original ? { scheduled_at: edited.scheduled_at } : {}),
    };
}

/** Columnas que se usan en el lote, en el orden de la tabla: las que merece la pena enseñar al corregir una fila. @param {{columns: string[], mapping: BulkMapping, publication: {text_column: string | null, schedule: {column?: string} | null} | null}} run */
export function usedColumns({ columns, mapping, publication }) {
    const used = new Set([
        ...mapping.slots.map(({ column }) => column),
        mapping.name_column,
        publication?.text_column,
        publication?.schedule?.column,
    ]);
    return columns.filter((column) => used.has(column));
}

/** Paso de la pantalla al que pertenece un error del servidor, por su campo. @param {string} field */
export function stepOf(field) {
    if (field.startsWith('source')) return 0;
    if (field.startsWith('mapping')) return 1;
    return field.startsWith('publication') || field === 'export' ? 2 : 3;
}

/** Errores de validación del servidor con la forma de los avisos de la vista previa. @param {{errors?: Record<string, string[]>} | null | undefined} data */
export const validationIssues = (data) =>
    Object.entries(data?.errors ?? {}).flatMap(([field, messages]) => messages.map((message) => ({ field, message })));

/**
 * Lo guardado en la pestaña, sin los huecos ni las cuentas que ya no existan. Devuelve null si no hay nada que recuperar.
 * @param {string | null} stored @param {{key: string}[]} slots @param {{id: string}[]} accounts
 * @returns {BulkDraft | null}
 */
export function restoreDraft(stored, slots, accounts) {
    if (!stored) return null;
    /** @type {BulkDraft} */
    const draft = JSON.parse(stored);
    if (!draft.text.trim()) return null;
    const keys = new Set(slots.map(({ key }) => key));
    const ids = new Set(accounts.map(({ id }) => id));
    if (draft.mapping)
        draft.mapping.slots = Object.fromEntries([...keys].map((key) => [key, draft.mapping?.slots[key] ?? '']));
    draft.publication.targets = Object.fromEntries(
        Object.entries(draft.publication.targets).filter(([id]) => ids.has(id)),
    );
    return draft;
}
