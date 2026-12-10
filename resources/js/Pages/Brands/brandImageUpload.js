export async function uploadBrandImage({
    file,
    mimes,
    maxBytes,
    maxPixels,
    limitHint,
    decode = (image) => globalThis.createImageBitmap(image),
    upload,
    filterAsset,
    attach,
    remove,
}) {
    if (!mimes.includes(file.type) || (maxBytes && file.size > maxBytes)) throw new Error(limitHint);
    if (maxPixels) {
        let bitmap;
        try {
            bitmap = await decode(file);
        } catch (cause) {
            throw new Error('No se pudieron leer las dimensiones de la imagen.', { cause });
        }
        try {
            if (bitmap.width * bitmap.height > maxPixels) throw new Error(limitHint);
        } finally {
            bitmap.close();
        }
    }

    let id;
    try {
        const media = await upload(file, (allocated) => {
            id = allocated;
        });
        id = media.id;
        if (!filterAsset(media)) throw new Error(limitHint);
        return await attach(media.id);
    } catch (failure) {
        if (id) {
            try {
                await remove(id);
            } catch (cleanup) {
                throw new Error(`${failure.message} No se pudo borrar el archivo subido. ${cleanup.message}`);
            }
        }
        throw failure;
    }
}
