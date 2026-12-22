import { StudioDocumentError } from './document.js';

/**
 * Pone una fotografía en el marco de un elemento de imagen: lo cubre entero, recortada al centro, sin moverlo ni cambiarle el tamaño.
 * El servidor hace el mismo cálculo al crear diseños en lote (`BulkDocument::cover`); los dos comparten los casos de
 * tests/Fixtures/studio/photo-cover.json.
 */
export function coverPhoto(source, { id, width, height }) {
    if (!(width > 0 && height > 0)) throw new StudioDocumentError('Faltan las dimensiones de la fotografía.');
    const frameWidth = source.width * (source.scaleX ?? 1),
        frameHeight = source.height * (source.scaleY ?? 1);
    const scale = Math.max(frameWidth / width, frameHeight / height);
    const cropWidth = frameWidth / scale,
        cropHeight = frameHeight / scale;
    const next = {
        ...source,
        asset_id: id,
        width: cropWidth,
        height: cropHeight,
        cropX: Math.max(0, (width - cropWidth) / 2),
        cropY: Math.max(0, (height - cropHeight) / 2),
        scaleX: scale,
        scaleY: scale,
    };
    delete next.template_photo;
    return next;
}
