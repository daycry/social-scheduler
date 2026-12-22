import fs from 'node:fs/promises';
import path from 'node:path';

/** Deja los bytes (`data`) de cada recurso o fuente en la carpeta del render, como hace `StudioRenderResources`, y devuelve sus descriptores. */
export async function stageRenderResources(directory, kind, items) {
    return Promise.all(items.map(async ({ data, file_url: _, ...item }) => {
        const file = `resources/${kind}-${item.id}`;
        await fs.mkdir(path.join(directory, 'resources'), { recursive: true });
        await fs.writeFile(path.join(directory, file), data, { flag: 'wx' });
        return { ...item, file, bytes: data.length };
    }));
}
