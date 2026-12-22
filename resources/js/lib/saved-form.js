/** Nombres del identificador que el servidor pone a cada elemento nuevo de una lista (bloques de SmartLink; páginas y bloques de Sitios). */
const IDENTIFIERS = ['id', 'key'];

/** @typedef {Record<string, unknown>} Item */
/** @param {unknown} value @returns {value is Item} */
const isObject = (value) => typeof value === 'object' && value !== null;

/**
 * Cada elemento de las listas de `value`, a cualquier profundidad, con su posición.
 * @param {unknown} value
 * @param {string[]} [path]
 * @returns {{ item: Item, path: string[] }[]}
 */
function listItems(value, path = []) {
    if (!isObject(value)) return [];
    return Object.entries(value).flatMap(([name, child]) => [
        ...(Array.isArray(value) && isObject(child) ? [{ item: child, path: [...path, name] }] : []),
        ...listItems(child, [...path, name]),
    ]);
}

/** @param {unknown} value @param {string[]} path */
const at = (value, path) =>
    path.reduce((/** @type {unknown} */ parent, name) => (isObject(parent) ? parent[name] : undefined), value);

/**
 * Para `onSuccess` de un editor que sigue abierto tras guardar: el formulario adopta lo que devuelve el servidor (identificadores,
 * saneado), salvo los campos que se han cambiado mientras se guardaba, que se conservan y quedan pendientes de guardar. Los elementos
 * nuevos de esos campos reciben el identificador que les ha puesto el servidor: sin él, el siguiente guardado los borraría y crearía otros.
 * Se llama al enviar, para recordar lo enviado: `form.post(url, { onSuccess: adoptSaved(form, serverFields) })`.
 * @template {Record<string, unknown>} TFields
 * @param {{ data: () => TFields, defaults: (fields: TFields) => unknown, reset: (...names: string[]) => unknown }} form
 * @param {() => TFields} serverFields Los campos según las props, ya actualizadas cuando termina la visita.
 */
export function adoptSaved(form, serverFields) {
    const snapshot = () =>
        Object.entries(form.data()).map(([name, value]) => /** @type {const} */ ([name, JSON.stringify(value)]));
    const sent = new Map(snapshot());
    // El servidor conserva el orden de lo enviado, aunque aquí se siga reordenando.
    const sentItems = listItems(form.data());

    return () => {
        const saved = serverFields();
        const untouched = snapshot()
            .filter(([name, value]) => sent.get(name) === value)
            .map(([name]) => name);
        for (const { item, path } of sentItems) {
            const stored = at(saved, path);
            for (const name of IDENTIFIERS) if (isObject(stored) && stored[name] != null) item[name] ??= stored[name];
        }
        form.defaults(saved);
        if (untouched.length) form.reset(...untouched); // sin nombres, `reset` los vaciaría todos
    };
}
