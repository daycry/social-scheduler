export const STUDIO_RESIZE_MODES = Object.freeze([
    {
        value: 'contain',
        label: 'Ajustar sin recortar',
        help: 'Escala y centra el contenido conservando sus proporciones. Pueden quedar márgenes.',
    },
    {
        value: 'cover',
        label: 'Llenar y recortar',
        help: 'Escala y centra conservando proporciones. Lo que quede fuera del lienzo no aparecerá en la exportación.',
    },
    {
        value: 'canvas',
        label: 'Solo cambiar lienzo',
        help: 'Cambia las dimensiones del lienzo y conserva posiciones y tamaños de las capas.',
    },
]);
