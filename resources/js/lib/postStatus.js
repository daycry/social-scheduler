/** Etiquetas de los estados de una publicación para filtros y resúmenes: las mismas que `App\Enums\PostStatus::label()`. */
export const POST_STATUSES = /** @type {const} */ ({
    borrador: 'Borrador',
    programada: 'Programada',
    publicando: 'Publicando',
    procesando: 'Procesando',
    publicada: 'Publicada',
    fallida: 'Con error',
});

/** @param {string} status */
export const postStatusLabel = (status) => /** @type {Record<string, string>} */ (POST_STATUSES)[status] ?? status;
