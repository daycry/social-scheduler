import { isPublicId } from './public-id.js';
import { StudioDocumentError } from './document.js';
import { libraryFontFace, studioFontLibraryFamily, studioFontLibraryUrl } from './font-library.js';

export { studioFontGroups, studioFontWeightChoices } from './font-library.js';

const STUDIO_FONT_LIMITS = Object.freeze({
    fileBytes: 8 * 1024 * 1024,
    documentBytes: 32 * 1024 * 1024,
    cacheBytes: 64 * 1024 * 1024,
    faces: 64,
});
const stores = new WeakMap();
const libraryStores = new WeakMap();
const list = (fonts) =>
    fonts instanceof Map
        ? fonts
        : new Map((Array.isArray(fonts) ? fonts : Object.values(fonts ?? {})).map((font) => [font.id, font]));
const elementStyle = (element) => (element.type === 'chart' ? (element.chart?.style ?? {}) : element);
let clock = 0;

export const isActiveStudioFont = (font) => font.status === 'ready' && !font.archived_at;

export function studioFontFamily(font) {
    if (!isPublicId(font?.id) || !/^[a-f0-9]{64}$/i.test(font?.sha256 ?? ''))
        throw new StudioDocumentError('La fuente privada no tiene una identidad válida.');
    return `StudioFont_${font.id.toLowerCase().replaceAll('-', '')}_${font.sha256.toLowerCase().slice(0, 16)}`;
}

export function resolveStudioFont(style, fonts) {
    const resources = list(fonts);
    if (style.font_id != null) {
        const font = resources.get(style.font_id);
        if (!font)
            throw new StudioDocumentError(`La fuente privada ${style.font_id} ya no está disponible en esta marca.`);
        return font;
    }
    const family = style.fontFamily ?? 'Arial';
    const weight = style.fontWeight ?? 400;
    const fontStyle = style.fontStyle ?? 'normal';
    const closest = [...resources.values()]
        .filter((font) => isActiveStudioFont(font) && font.family === family)
        .sort(
            (a, b) =>
                Math.abs(a.weight - weight) - Math.abs(b.weight - weight) ||
                b.weight - a.weight ||
                Number(b.style === fontStyle) - Number(a.style === fontStyle) ||
                a.id.localeCompare(b.id),
        )[0];
    if (!closest || closest.weight === weight) return closest;

    const weights = studioFontLibraryFamily(family)?.weights;
    if (weights && weight >= weights[0] && weight <= weights.at(-1)) return;
    return closest;
}

export function studioFontWeightStyle(style, fonts, fontWeight) {
    const { font_id, ...next } = style;
    // Keep the family of an explicitly selected file when switching back to family resolution.
    const previous = list(fonts).get(font_id);
    return { ...next, fontFamily: previous?.family ?? style.fontFamily ?? 'Arial', fontWeight };
}

function checked(font) {
    const family = studioFontFamily(font);
    if (
        font.status !== 'ready' ||
        font.mime !== 'font/woff2' ||
        font.format !== 'woff2' ||
        !Number.isSafeInteger(font.size) ||
        font.size < 1 ||
        font.size > STUDIO_FONT_LIMITS.fileBytes
    )
        throw new StudioDocumentError(`La fuente ${font.id} no está disponible o supera 8 MiB.`);
    if (
        !['normal', 'italic'].includes(font.style) ||
        !Number.isInteger(font.weight) ||
        font.weight < 100 ||
        font.weight > 900 ||
        (font.css_family && font.css_family !== family)
    )
        throw new StudioDocumentError(`Los estilos de la fuente ${font.id} no son válidos.`);
    const origin = globalThis.location?.origin ?? 'http://localhost';
    let url;
    try {
        url = new URL(font.file_url, origin);
    } catch {
        throw new StudioDocumentError('La fuente necesita una URL privada de la aplicación.');
    }
    if (
        !font.file_url ||
        !['http:', 'https:'].includes(url.protocol) ||
        url.origin !== origin ||
        url.username ||
        url.password
    )
        throw new StudioDocumentError('La fuente necesita una URL privada del mismo origen de la aplicación.');
    return { family, url: url.href };
}

function storeFor(set) {
    if (!stores.has(set)) stores.set(set, new Map());
    return stores.get(set);
}

function remove(set, store, record) {
    if (record.face) set.delete(record.face);
    store.delete(record.family);
}

function makeRoom(set, store, bytes) {
    const used = () => [...store.values()].reduce((sum, record) => sum + record.size, 0);
    const unused = [...store.values()]
        .filter((record) => record.refs === 0 && record.face)
        .sort((a, b) => a.touched - b.touched);
    while ((used() + bytes > STUDIO_FONT_LIMITS.cacheBytes || store.size >= STUDIO_FONT_LIMITS.faces) && unused.length)
        remove(set, store, unused.shift());
    if (used() + bytes > STUDIO_FONT_LIMITS.cacheBytes || store.size >= STUDIO_FONT_LIMITS.faces)
        throw new StudioDocumentError(
            'Hay demasiadas fuentes abiertas. Cierra otros diseños o reduce las fuentes utilizadas.',
        );
}

async function bytesFor(font, url, signal) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        redirect: 'error',
        signal,
        headers: { Accept: 'font/woff2' },
    });
    if (!response.ok || !response.body) throw new StudioDocumentError(`No se pudo leer la fuente ${font.id}.`);
    const chunks = [];
    let size = 0;
    const reader = response.body.getReader();
    try {
        while (true) {
            const { done, value } = await reader.read();
            if (done) break;
            size += value.byteLength;
            if (size > font.size || size > STUDIO_FONT_LIMITS.fileBytes)
                throw new StudioDocumentError(`La fuente ${font.id} supera el tamaño declarado.`);
            chunks.push(value);
        }
    } catch (error) {
        await reader.cancel().catch(() => {});
        throw error;
    } finally {
        reader.releaseLock();
    }
    if (size !== font.size) throw new StudioDocumentError(`La fuente ${font.id} está incompleta.`);
    const bytes = new Uint8Array(size);
    let offset = 0;
    for (const chunk of chunks) {
        bytes.set(chunk, offset);
        offset += chunk.byteLength;
    }
    if (String.fromCharCode(...bytes.subarray(0, 4)) !== 'wOF2')
        throw new StudioDocumentError(`La fuente ${font.id} no contiene un archivo WOFF2 válido.`);
    return bytes.buffer;
}

async function recordFor(font, { timeout = 20000 } = {}) {
    const { family, url } = checked(font);
    const set = globalThis.document?.fonts;
    if (!set || typeof globalThis.FontFace !== 'function')
        throw new StudioDocumentError('Este navegador no permite cargar las fuentes privadas del diseño.');
    const store = storeFor(set);
    let record = store.get(family);
    if (!record) {
        makeRoom(set, store, font.size);
        record = {
            family,
            id: font.id,
            size: font.size,
            style: font.style,
            weight: font.weight,
            bytes: null,
            face: null,
            refs: 0,
            touched: ++clock,
            promise: null,
        };
        store.set(family, record);
        record.promise = (async () => {
            const controller = new AbortController();
            let timer;
            const deadline = new Promise((_, reject) => {
                timer = setTimeout(() => {
                    controller.abort();
                    reject(new StudioDocumentError(`La fuente ${font.id} tardó demasiado en cargarse.`));
                }, timeout);
            });
            try {
                const bytes = await Promise.race([bytesFor(font, url, controller.signal), deadline]);
                const face = new FontFace(family, bytes, { weight: String(font.weight), style: font.style });
                await Promise.race([face.load(), deadline]);
                if (controller.signal.aborted || face.status !== 'loaded')
                    throw new StudioDocumentError(`No se pudo cargar la fuente ${font.id}.`);
                set.add(face);
                record.face = face;
                record.bytes = bytes;
                return record;
            } catch (error) {
                store.delete(family);
                if (error instanceof StudioDocumentError) throw error;
                throw new StudioDocumentError(
                    `No se pudo cargar la fuente ${font.id}. Comprueba el archivo y vuelve a intentarlo.`,
                );
            } finally {
                clearTimeout(timer);
            }
        })();
    }
    record.touched = ++clock;
    return record.promise;
}

function abortable(promise, signal) {
    if (signal?.aborted) return Promise.reject(new DOMException('Carga cancelada', 'AbortError'));
    if (!signal) return promise;
    return new Promise((resolve, reject) => {
        const cancel = () => {
            signal.removeEventListener('abort', cancel);
            reject(new DOMException('Carga cancelada', 'AbortError'));
        };
        signal.addEventListener('abort', cancel, { once: true });
        promise.then(
            (value) => {
                signal.removeEventListener('abort', cancel);
                resolve(value);
            },
            (error) => {
                signal.removeEventListener('abort', cancel);
                reject(error);
            },
        );
    });
}

/** Explicit preview loads one selected resource, never every font in a library listing. */
export async function loadStudioFont(font, options = {}) {
    return (await abortable(recordFor(font, options), options.signal)).family;
}

function fontResources(elements, fonts) {
    const resources = list(fonts);
    const needed = new Set();
    const library = new Map();
    const collect = (items) =>
        items.forEach((element) => {
            if (element.type === 'text' || element.type === 'chart') {
                const style = elementStyle(element);
                const font = resolveStudioFont(style, resources);
                if (font) needed.add(font);
                else {
                    const face = libraryFontFace(style);
                    if (face) library.set(face.file, face);
                }
            }
            if (element.type === 'group') collect(element.elements);
        });
    collect(elements);
    let bytes = 0;
    for (const font of needed) {
        checked(font);
        bytes += font.size;
        if (bytes > STUDIO_FONT_LIMITS.documentBytes)
            throw new StudioDocumentError('Las fuentes del diseño superan 32 MiB. Reduce las familias utilizadas.');
    }
    return { privateFonts: [...needed], library };
}

export function usedStudioFonts(elements, fonts = []) {
    return fontResources(elements, fonts).privateFonts;
}

async function libraryRecord({ file, family, style, weights }, { timeout = 20000 } = {}) {
    const set = globalThis.document?.fonts;
    const url = studioFontLibraryUrl(file);
    if (!set || typeof globalThis.FontFace !== 'function' || !url) {
        throw new StudioDocumentError(`No se pudo preparar la fuente del Estudio ${file}.`);
    }
    if (!libraryStores.has(set)) libraryStores.set(set, new Map());
    const store = libraryStores.get(set);
    if (!store.has(file)) {
        const weight = weights.join(' ');
        store.set(
            file,
            (async () => {
                const signal = AbortSignal.timeout(timeout);
                const response = await fetch(url, { signal, redirect: 'error' });
                if (!response.ok) throw new Error('WOFF2 no disponible');
                const bytes = await response.arrayBuffer();
                if (
                    String.fromCharCode(...new Uint8Array(bytes, 0, Math.min(4, bytes.byteLength))) !== 'wOF2' ||
                    bytes.byteLength > STUDIO_FONT_LIMITS.fileBytes
                )
                    throw new Error('WOFF2 inválido');
                const face = new FontFace(family, bytes, { weight, style });
                await abortable(face.load(), signal);
                set.add(face);
                return { file, family, style, weight, bytes };
            })().catch((error) => {
                store.delete(file);
                throw new StudioDocumentError(`No se pudo cargar la fuente del Estudio ${file}.`, { cause: error });
            }),
        );
    }
    return store.get(file);
}

function requestedRecords({ privateFonts, library }, options) {
    return Promise.all([
        ...privateFonts.map((font) => recordFor(font, options)),
        ...Array.from(library.values(), (font) => libraryRecord(font, options)),
    ]);
}

export async function ensureStudioFonts(elements, fonts = [], options = {}) {
    await abortable(requestedRecords(fontResources(elements, fonts), options), options.signal);
}

/** Each canvas holds its own references; disposing one never unloads another editor's font. */
export function createStudioFontRegistry(initial = []) {
    let resources = list(initial);
    let disposed = false;
    const held = new Set();
    return {
        setFonts(next) {
            resources = list(next);
        },
        family(element) {
            return this.style(element).fontFamily;
        },
        style(element) {
            const style = elementStyle(element);
            const font = resolveStudioFont(style, resources);
            if (font) {
                const { family } = checked(font);
                return {
                    fontFamily: family,
                    fontWeight: Math.max(style.fontWeight ?? font.weight, font.weight),
                    fontStyle: font.style,
                };
            }
            const { fontFamily = 'Arial', fontWeight = 400, fontStyle = 'normal' } = style;
            const face = libraryFontFace(style);
            if (!face) return { fontFamily, fontWeight, fontStyle };
            const [min, max] = face.weights;
            const weight = max === undefined ? Math.max(min, fontWeight) : Math.max(min, Math.min(max, fontWeight));
            return { fontFamily: face.family, fontWeight: weight, fontStyle };
        },
        async ensure(elements, options = {}) {
            if (disposed) throw new StudioDocumentError('El diseño ya está cerrado.');
            const records = await abortable(
                requestedRecords(fontResources(elements, resources), options),
                options.signal,
            );
            if (disposed) throw new DOMException('Carga cancelada', 'AbortError');
            for (const record of records)
                if (!held.has(record)) {
                    if (!record.file) record.refs++;
                    held.add(record);
                }
        },
        releaseUnused(elements) {
            const { privateFonts, library } = fontResources(elements, resources);
            const ids = new Set(privateFonts.map((font) => font.id));
            for (const record of held)
                if (record.file ? !library.has(record.file) : !ids.has(record.id)) {
                    held.delete(record);
                    if (record.file) continue;
                    record.refs--;
                    const set = globalThis.document?.fonts;
                    if (record.refs === 0 && set) remove(set, storeFor(set), record);
                }
        },
        svgFaces() {
            return [...held].map((record) => ({
                family: record.family,
                style: record.style,
                weight: record.weight,
                bytes: record.bytes,
            }));
        },
        dispose() {
            if (disposed) return;
            disposed = true;
            for (const record of held) {
                if (record.file) continue;
                record.refs--;
                if (record.refs === 0) {
                    const set = globalThis.document?.fonts;
                    if (set) remove(set, storeFor(set), record);
                }
            }
            held.clear();
        },
    };
}
