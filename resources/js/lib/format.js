/** @typedef {string | number | Date | null | undefined} DateValue */
/** @typedef {(value: DateValue) => string} DateFormatter */

/**
 * Formatea el instante en la zona de la marca o en la del navegador si no hay marca.
 * @param {string | null | undefined} timeZone
 * @param {Intl.DateTimeFormatOptions} options
 * @param {string} [fallback]
 * @returns {DateFormatter}
 */
export function createDateFormatter(timeZone, options, fallback = '') {
    let formatter;
    try {
        formatter = new Intl.DateTimeFormat('es-ES', { ...options, timeZone: timeZone || undefined });
    } catch (error) {
        if (!(error instanceof RangeError) || !timeZone) throw error;
        formatter = new Intl.DateTimeFormat('es-ES', { ...options, timeZone: 'UTC' });
    }

    return (value) => {
        if (!value) return fallback;
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? fallback : formatter.format(date);
    };
}

/**
 * Fecha `YYYY-MM-DD` de un instante en una zona (o en la del navegador si no hay).
 * @param {string | null | undefined} timeZone
 * @param {Date} [instant]
 */
export const dateIn = (timeZone, instant = new Date()) =>
    new Intl.DateTimeFormat('en-CA', {
        timeZone: timeZone || undefined,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(instant);

/**
 * Último segundo del día `YYYY-MM-DD` en una zona, en UTC (ISO). Sin zona válida se usa la del navegador.
 * @param {string} day
 * @param {string | null | undefined} timeZone
 */
export function endOfDay(day, timeZone) {
    const local = new Date(`${day}T23:59:59`);
    if (!timeZone) return local.toISOString();
    const wanted = Date.parse(`${day}T23:59:59Z`);
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone,
        hourCycle: 'h23',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
    /** @param {number} instant */
    const wall = (instant) => {
        const part = Object.fromEntries(parts.formatToParts(instant).map(({ type, value }) => [type, value]));
        return Date.parse(`${part.year}-${part.month}-${part.day}T${part.hour}:${part.minute}:${part.second}Z`);
    };
    // Dos pasadas: la primera corrige con el desfase aproximado y la segunda con el del propio día (cambio de hora).
    let instant = wanted;
    for (let i = 0; i < 2; i++) instant += wanted - wall(instant);
    return new Date(instant).toISOString();
}

/**
 * @param {Intl.DateTimeFormatOptions} options
 * @param {string} [fallback]
 * @returns {(value: DateValue, timeZone: string | null | undefined) => string}
 */
export function createZonedDateFormatter(options, fallback = '') {
    /** @type {Map<string | null | undefined, DateFormatter>} */
    const formatters = new Map();
    return (value, timeZone) => {
        if (!formatters.has(timeZone)) formatters.set(timeZone, createDateFormatter(timeZone, options, fallback));
        return /** @type {DateFormatter} */ (formatters.get(timeZone))(value);
    };
}
