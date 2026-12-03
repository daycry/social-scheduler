// SVG path data uses only ASCII whitespace and allows compact signed coordinates and arc flags.
const arities = { M: 2, L: 2, H: 1, V: 1, C: 6, S: 4, Q: 4, T: 2, A: 7, Z: 0 };
const maxLength = 20000;
const maxOperand = 32000;
const pathError = 'Indica un trazado SVG válido con comandos M L H V C S Q T A Z y números finitos.';
const rangeError = 'Los operandos deben estar entre -32000 y 32000 y los radios de arco entre 0 y 32000.';

export function maskPathError(d) {
    if (typeof d !== 'string') return 'El trazado debe ser texto.';
    if ([...d].length > maxLength) {
        return `El trazado SVG debe tener hasta ${maxLength} caracteres.`;
    }

    const spaces = /[ \t\r\n]*/y;
    const number = /[-+]?(?:[0-9]*\.[0-9]+|[0-9]+\.?)(?:[eE][-+]?[0-9]+)?/y;
    let offset = 0;
    let command = '';
    let read = 0;
    let arity = 0;
    for (;;) {
        spaces.lastIndex = offset;
        spaces.exec(d);
        offset = spaces.lastIndex;
        const next = d[offset];
        const complete = arity === 0 || (read >= arity && read % arity === 0);
        if (next === undefined) return command && complete ? null : pathError;
        if (/[MLHVCSQTAZ]/i.test(next)) {
            const letter = next.toUpperCase();
            if (!complete || (!command && letter !== 'M')) return pathError;
            command = letter;
            arity = arities[command];
            read = 0;
            offset++;
            continue;
        }
        if (!arity) return pathError;
        if (next === ',') {
            if (read === 0) return pathError;
            spaces.lastIndex = offset + 1;
            spaces.exec(d);
            offset = spaces.lastIndex;
        }
        const slot = read % arity;
        if (command === 'A' && (slot === 3 || slot === 4)) {
            if (d[offset] !== '0' && d[offset] !== '1') return pathError;
            offset++;
        } else {
            number.lastIndex = offset;
            const operand = number.exec(d);
            const value = Number(operand?.[0]);
            if (!Number.isFinite(value)) return pathError;
            const minimum = command === 'A' && slot < 2 ? 0 : -maxOperand;
            if (value < minimum || value > maxOperand) return rangeError;
            offset = number.lastIndex;
        }
        read++;
    }
}
