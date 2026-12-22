/** Fotos de muestra de las plantillas, de 768 px de lado. StudioDocument::TEMPLATE_PHOTOS repite los nombres. */
export const TEMPLATE_PHOTO_SIZE = 768;

// Cada foto viaja dentro del paquete: las exportaciones aisladas usan los mismos píxeles que el editor.
const loaders = {
    'desk-before': () => import('./template-catalog/desk-before.webp?inline'),
    'desk-after': () => import('./template-catalog/desk-after.webp?inline'),
    'stoneware-cup': () => import('./template-catalog/stoneware-cup.webp?inline'),
};

export const TEMPLATE_PHOTOS = Object.freeze(Object.keys(loaders));
export const loadTemplatePhoto = async (name) => (await loaders[name]()).default;
