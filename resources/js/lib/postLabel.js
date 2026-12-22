const LENGTH = 60;

/**
 * Nombre de una publicación en botones y campos: extracto del texto y, si se conoce, su fecha. Distingue filas sin anunciar el UUID.
 * @param {string | null | undefined} text
 * @param {string | null} [date]
 */
export function postLabel(text, date = null) {
    const line = (text ?? '').replace(/\s+/g, ' ').trim();
    const letters = Array.from(line);
    const excerpt = letters.length > LENGTH ? `${letters.slice(0, LENGTH).join('').trimEnd()}…` : line;
    return `«${excerpt || 'Sin texto'}»${date ? ` (${date})` : ''}`;
}

/** @import { CalendarItem } from '@/types/calendar' */
/** @param {CalendarItem} item */
export const itemDate = (item) => (item.local_date ? `${item.local_date} ${item.local_time}` : 'Sin fecha');
/** Nombre de una publicación del calendario. @param {CalendarItem} item */
export const itemName = (item) => postLabel(item.text, itemDate(item));
