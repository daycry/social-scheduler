const number = new Intl.NumberFormat('es', { maximumFractionDigits: 1 });
const units = ['B', 'KB', 'MB', 'GB', 'TB'];

/** @param {number | null | undefined} bytes */
export function formatBytes(bytes) {
    let value = bytes ?? 0;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return number.format(value) + ' ' + units[unit];
}

/** Minutos y segundos (`0:07`, `12:34`) o, desde una hora, `1:02:03`. @param {number} seconds */
export function formatDuration(seconds) {
    const total = Math.max(0, Math.round(seconds));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const rest = String(total % 60).padStart(2, '0');
    return hours ? hours + ':' + String(minutes).padStart(2, '0') + ':' + rest : minutes + ':' + rest;
}

/** @param {number} total @param {string} one @param {string} many */
export const count = (total, one, many) => total + ' ' + (total === 1 ? one : many);

/** @type {Partial<Record<string, string>>} */
export const kindLabels = { image: 'Imagen', video: 'Vídeo', audio: 'Audio', pdf: 'Documento PDF' };

/** @type {Partial<Record<string, string>>} */
export const kindIcons = { image: 'image', video: 'video', audio: 'music', pdf: 'doc' };

/** Tipos que admite Recursos (`config/media.php`). */
export const resourceTypes = [
    'image/jpeg',
    'image/png',
    'image/webp',
    'video/mp4',
    'video/quicktime',
    'audio/mpeg',
    'audio/wav',
    'audio/mp4',
    'audio/aac',
    'audio/ogg',
    'application/pdf',
];
