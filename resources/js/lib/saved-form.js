/**
 * Para `onSuccess` de un editor que sigue abierto tras guardar: el formulario adopta lo que devuelve el servidor (identificadores,
 * saneado), salvo los campos que se han cambiado mientras se guardaba, que se conservan y quedan pendientes de guardar.
 * Se llama al enviar, para recordar lo enviado: `form.post(url, { onSuccess: adoptSaved(form, serverFields) })`.
 * @template {Record<string, unknown>} TFields
 * @param {{ data: () => TFields, defaults: (fields: TFields) => unknown, reset: (...names: string[]) => unknown }} form
 * @param {() => TFields} serverFields Los campos según las props, ya actualizadas cuando termina la visita.
 */
export function adoptSaved(form, serverFields) {
    const snapshot = () => Object.entries(form.data()).map(([name, value]) => /** @type {const} */ ([name, JSON.stringify(value)]));
    const sent = new Map(snapshot());

    return () => {
        const untouched = snapshot().filter(([name, value]) => sent.get(name) === value).map(([name]) => name);
        form.defaults(serverFields());
        if (untouched.length) form.reset(...untouched); // sin nombres, `reset` los vaciaría todos
    };
}
