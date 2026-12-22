import { isPublicId } from '../../resources/js/Studio/public-id.js';
import fs from 'node:fs/promises';
import path from 'node:path';
import { createHash } from 'node:crypto';

export const STUDIO_RENDER_ORIGIN = 'https://studio-renderer.invalid';
const origin = STUDIO_RENDER_ORIGIN;

export async function prepareStudioRenderInput(input, directory, fileSystem = fs) {
    const output = path.resolve(directory ?? '');
    // Called only by the server with its unique attempt directory. No file URL or user supplied script is loaded.
    if (
        !path.isAbsolute(directory ?? '') ||
        !/[/\\]studio-(?:exports[/\\][1-9]\d*[/\\][1-9]\d*|previews[/\\][1-9]\d*)[/\\][a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(
            output,
        )
    )
        throw new Error('Directorio de render no válido.');
    const resources = new Map();
    let resourceBytes = 0;
    // Los bytes de recursos y fuentes llegan como copias en la carpeta del trabajo, nunca en el JSON de entrada.
    const readResource = async (kind, { id, file, bytes }) => {
        if (
            !isPublicId(id) ||
            file !== `resources/${kind}-${id}` ||
            !Number.isSafeInteger(bytes) ||
            bytes < 1 ||
            resources.has(`${origin}/${kind}s/${id}`)
        )
            throw new Error('Recurso de render no válido.');
        resourceBytes += bytes;
        if (resourceBytes > 64_000_000) throw new Error('Los recursos y fuentes superan el tamaño permitido.');
        const filename = path.join(output, file);
        const stat = await fileSystem.lstat(filename);
        if (
            stat.isSymbolicLink() ||
            !stat.isFile() ||
            stat.size !== bytes ||
            (await fileSystem.realpath(filename)) !== path.join(await fileSystem.realpath(output), file)
        )
            throw new Error('Archivo de recurso no válido.');
        const body = await fileSystem.readFile(filename);
        if (body.length !== bytes) throw new Error('Archivo de recurso incompleto.');
        return body;
    };
    const assets = [];
    for (const { file, bytes, ...asset } of input.assets ?? []) {
        if (!/^(?:image\/(?:png|jpeg|webp)|video\/(?:mp4|quicktime))$/.test(asset.mime ?? ''))
            throw new Error('Recurso de render no válido.');
        const body = await readResource('asset', { id: asset.id, file, bytes });
        const url = `${origin}/assets/${asset.id}`;
        resources.set(url, { body, mime: asset.mime });
        assets.push({ ...asset, studio_url: url, preview_url: url });
    }
    input.assets = assets;
    const fonts = [];
    for (const { file, bytes, ...font } of input.fonts ?? []) {
        if (font.mime !== 'font/woff2' || font.format !== 'woff2' || bytes !== font.size || bytes > 8 * 1024 * 1024)
            throw new Error('Fuente de render no válida.');
        const body = await readResource('font', { id: font.id, file, bytes });
        if (
            body.subarray(0, 4).toString() !== 'wOF2' ||
            !/^[a-f0-9]{64}$/i.test(font.sha256 ?? '') ||
            createHash('sha256').update(body).digest('hex') !== font.sha256.toLowerCase()
        )
            throw new Error('El hash o los bytes de la fuente no son válidos.');
        const url = `${origin}/fonts/${font.id}`;
        resources.set(url, { body, mime: 'font/woff2' });
        fonts.push({ ...font, file_url: url });
    }
    input.fonts = fonts;
    // Dataset bytes have a separate budget and never travel in stdin or page script text.
    const chartFiles = input.chartFiles ?? [];
    if (!Array.isArray(chartFiles) || chartFiles.length > 32) throw new Error('Lista de datos no válida.');
    let chartBytes = 0;
    const chartIdentities = new Set();
    for (const descriptor of chartFiles) {
        if (
            !descriptor ||
            Object.keys(descriptor).sort().join(',') !== 'bytes,id,name,revision,sha256' ||
            !isPublicId(descriptor.id) ||
            !Number.isSafeInteger(descriptor.revision) ||
            descriptor.revision < 1 ||
            !Number.isSafeInteger(descriptor.bytes) ||
            descriptor.bytes < 1 ||
            descriptor.bytes > 52_000_000 ||
            typeof descriptor.sha256 !== 'string' ||
            !/^[a-f0-9]{64}$/.test(descriptor.sha256) ||
            descriptor.name !== `datasets/${descriptor.id}-${descriptor.revision}-${descriptor.sha256}.json`
        )
            throw new Error('Descriptor de datos no válido.');
        const identity = `${descriptor.id}:${descriptor.revision}`;
        if (chartIdentities.has(identity)) throw new Error('Referencia de datos duplicada.');
        chartIdentities.add(identity);
        chartBytes += descriptor.bytes;
        if (chartBytes > 64_000_000) throw new Error('Los datos superan 64 MB.');
    }
    if (chartFiles.length) {
        // Check every ancestor, including output and datasets: realpath alone would hide junctions.
        for (let parent = path.join(output, 'datasets'); ; parent = path.dirname(parent)) {
            const stat = await fileSystem.lstat(parent);
            if (stat.isSymbolicLink() || !stat.isDirectory()) throw new Error('Raíz de datos no válida.');
            if (path.dirname(parent) === parent) break;
        }
        if ((await fileSystem.realpath(output)) !== output) throw new Error('Raíz de exportación no válida.');
    }
    if (Object.hasOwn(input, 'chartFiles')) input.chartDescriptors = [];
    for (const descriptor of chartFiles) {
        const filename = path.join(output, descriptor.name);
        const stat = await fileSystem.lstat(filename);
        if (
            stat.isSymbolicLink() ||
            !stat.isFile() ||
            stat.size !== descriptor.bytes ||
            (await fileSystem.realpath(filename)) !== filename
        )
            throw new Error('Archivo de datos no válido.');
        const body = await fileSystem.readFile(filename);
        if (body.length !== descriptor.bytes || createHash('sha256').update(body).digest('hex') !== descriptor.sha256)
            throw new Error('Los datos no coinciden con la revisión.');
        const { id, revision, sha256, bytes } = descriptor;
        const url = `${origin}/datasets/${id}-${revision}-${sha256}.json`;
        resources.set(url, { body, mime: 'application/json' });
        input.chartDescriptors.push({ id, revision, sha256, bytes, url });
    }
    delete input.chartFiles;
    return { input, output, resources };
}
