/**
 * Agrupa una lista por la clave de cada elemento, sin perder el orden.
 *
 * @template Item
 * @param {Item[]} items
 * @param {(item: Item) => string} key
 * @returns {Map<string, Item[]>}
 */
export function groupBy(items, key) {
    /** @type {Map<string, Item[]>} */
    const groups = new Map();
    for (const item of items) {
        const name = key(item);
        const group = groups.get(name);
        if (group) group.push(item);
        else groups.set(name, [item]);
    }
    return groups;
}
