export function downloadBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename.replace(/[\\/:*?"<>|\r\n]/g, '_');
    link.rel = 'noopener';
    document.body.append(link);
    link.click();
    link.remove();
    // El navegador captura el blob al iniciar la descarga. Libera la URL después del clic.
    setTimeout(() => URL.revokeObjectURL(url), 1_000);
}
