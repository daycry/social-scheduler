import fs from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { openStudioRenderer } from './static-renderer.mjs';
import { prepareStudioRenderInput } from './render-input.mjs';

async function renderToDirectory(directory) {
    const chunks = [];
    let size = 0;
    for await (const chunk of process.stdin) {
        size += chunk.length;
        if (size > 90_000_000) throw new Error('El trabajo supera el tamaño de entrada permitido.');
        chunks.push(chunk);
    }
    const request = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    const { input, output, resources } = await prepareStudioRenderInput(request, directory);
    const renderer = await openStudioRenderer(resources);
    try {
        const files = await renderer.render(input);
        await fs.mkdir(output, { recursive: true });
        for (const [index, file] of files.entries()) {
            if (!new RegExp(`^page-${String(index + 1).padStart(3, '0')}\\.(png|jpg|webp|pdf|svg)$`).test(file.name)) throw new Error('Archivo de salida no válido.');
            const bytes = Buffer.from(file.data, 'base64');
            if (bytes.length < 1 || bytes.length > 64_000_000) throw new Error('Tamaño de salida no válido.');
            await fs.writeFile(path.join(output, file.name), bytes, { flag: 'wx' });
        }
        process.stdout.write(JSON.stringify({ files: files.map(({ name, mime }) => ({ name, mime })) }));
    } finally {
        await renderer.close();
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    await renderToDirectory(process.argv[2]);
}
