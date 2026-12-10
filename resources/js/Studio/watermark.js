// Coordenadas en píxeles de la publicación, con los mismos topes y redondeos que StudioWatermark::apply.
export function watermarkBox(width, height, imageWidth, imageHeight, settings) {
    const margin = Math.round((Math.min(width, height) * settings.margin) / 100);
    const scale = Math.min(
        (width * settings.size) / 100 / imageWidth,
        Math.max(1, height - 2 * margin) / imageHeight,
        Math.max(1, width - 2 * margin) / imageWidth,
    );
    const w = Math.max(1, Math.round(imageWidth * scale));
    const h = Math.max(1, Math.round(imageHeight * scale));
    const centered = settings.position === 'center';
    const x = centered ? Math.floor((width - w) / 2) : settings.position.endsWith('left') ? margin : width - w - margin;
    const y = centered
        ? Math.floor((height - h) / 2)
        : settings.position.startsWith('top')
          ? margin
          : height - h - margin;
    return { x: Math.max(0, x), y: Math.max(0, y), width: w, height: h, opacity: settings.opacity / 100 };
}
