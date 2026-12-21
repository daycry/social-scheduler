export const LAYER_TYPES = { text: 'Texto', rect: 'Rectángulo', ellipse: 'Elipse', triangle: 'Triángulo', line: 'Línea', path: 'Dibujo', image: 'Imagen', video: 'Vídeo', group: 'Grupo', chart: 'Gráfico', table: 'Tabla', connector: 'Conector' };

/** Nombre de una capa para quien la lee: el que le han puesto, un extracto de su texto o su tipo; nunca el identificador interno. */
export function layerLabel(element) {
    if (element.name) return element.name;
    const type = LAYER_TYPES[element.type] ?? 'Elemento';
    const text = typeof element.text === 'string' ? element.text.replace(/\s+/g, ' ').trim() : '';
    return text ? `${type} «${text.length > 30 ? `${text.slice(0, 30).trimEnd()}…` : text}»` : type;
}
