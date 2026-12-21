/** Resultado de aplicar la identidad de marca, según el campo `kit` de la respuesta del servidor. */
export function kitNotice({ changed, kept_fonts: kept }) {
    const outcome = changed
        ? 'Identidad de marca aplicada.'
        : 'La identidad de marca no cambia nada en este diseño.';
    if (!kept) return outcome;
    const texts = kept === 1 ? 'Un texto conserva su fuente' : `${kept} textos conservan su fuente`;
    return `${outcome} ${texts} porque la de la marca no cabe en su sitio.`;
}
