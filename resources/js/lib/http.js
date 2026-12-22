const xsrfCookieName = 'XSRF-TOKEN';
const xsrfHeader = 'X-' + xsrfCookieName;
const defaultAppUrl = 'http://localhost/';

/** @typedef {{message?: string, errors?: Record<string, unknown>, asset?: {error?: string | null}, [key: string]: unknown}} HttpErrorData */
/** @typedef {{ok: boolean, status: number, headers: Pick<Headers, 'get'>, json: () => Promise<unknown>}} JsonResponse */
/** @typedef {{id: string, status: string, error?: string | null}} MediaAsset */
/** @typedef {{mode: 'local', url: string} | {mode: 'single', url: string, headers?: HeadersInit} | {mode: 'multipart', part_size: number, parts: {number: number, url: string}[]}} UploadTicket */
/** @typedef {{asset: MediaAsset, upload: UploadTicket}} MediaUploadStart */
/** @typedef {{asset?: MediaAsset}} MediaUploadResult */
/** @typedef {(data: HttpErrorData | null, status: number) => string | null | undefined} ErrorMessage */
/** @typedef {{json?: unknown, body?: BodyInit, signal?: AbortSignal, headers?: HeadersInit, csrf?: () => string, fetchImpl?: typeof fetch}} SessionOptions */
/** @typedef {{headers?: HeadersInit, session?: boolean, csrf: () => string, fetchImpl: typeof fetch, signal?: AbortSignal, onProgress?: (bytes: number) => void}} PutOptions */
/** @typedef {Omit<SessionOptions, 'body' | 'headers' | 'json'> & {storeUrl?: string, completeUrl?: (id: string) => string, onProgress?: (loaded: number, size: number) => void, onStatus?: (status: string) => void, onInitiated?: (id: string) => void}} UploadOptions */

export class HttpError extends Error {
    /**
     * @param {string} message
     * @param {number} status
     * @param {HttpErrorData | null} [data]
     * @param {ErrorOptions} [options]
     */
    constructor(message, status, data = {}, options) {
        super(message, options);
        this.name = 'HttpError';
        this.status = status;
        this.data = data;
        this.errors = data?.errors ?? {};
        /** Segundos que pide esperar el servidor. @type {number | null} */
        this.retryAfter = null;
    }
}

/** Corte de red: sigue siendo un `TypeError`, como el de `fetch`, para quien reintenta. */
class NetworkError extends TypeError {
    /** @param {unknown} cause */
    constructor(cause) {
        super('No se pudo conectar. Inténtalo de nuevo.', { cause });
        this.name = 'NetworkError';
    }
}

/** La red se puede cortar al pedir y también al leer la respuesta. @template T @param {Promise<T>} transfer @returns {Promise<T>} */
const overNetwork = (transfer) =>
    transfer.catch((error) => {
        throw error instanceof TypeError ? new NetworkError(error) : error;
    });

export function readXsrfCookie(cookie = globalThis.document?.cookie ?? '') {
    const prefix = xsrfCookieName + '=';
    const token = cookie
        .split(';')
        .map((part) => part.trimStart())
        .find((part) => part.startsWith(prefix));
    if (!token) return '';
    try {
        return decodeURIComponent(token.slice(prefix.length));
    } catch {
        return '';
    }
}

/** @param {string | URL} url */
function requestUrl(url) {
    return new URL(url, globalThis.location?.href ?? defaultAppUrl);
}

/** @param {string | URL} url */
function sameOrigin(url) {
    return requestUrl(url).origin === requestUrl('').origin;
}

/** @param {HeadersInit | undefined} headers @param {() => string} csrf */
function sessionHeaders(headers, csrf) {
    const result = new Headers(headers);
    if (!result.has('Accept')) result.set('Accept', 'application/json');
    if (!result.has('X-Requested-With')) result.set('X-Requested-With', 'XMLHttpRequest');
    result.set(xsrfHeader, csrf());
    return result;
}

/** @param {string} method @param {string | URL} url @param {SessionOptions} [options] */
async function sessionFetch(
    method,
    url,
    { json, body, signal, headers, csrf = readXsrfCookie, fetchImpl = globalThis.fetch } = {},
) {
    if (!sameOrigin(url)) throw new Error('La petición de sesión debe usar el origen de la aplicación.');
    if (json !== undefined && body !== undefined) throw new TypeError('Usa un solo cuerpo por petición.');
    const outgoing = sessionHeaders(headers, csrf);
    if (json !== undefined && !outgoing.has('Content-Type')) outgoing.set('Content-Type', 'application/json');
    return overNetwork(
        fetchImpl(url, {
            method,
            credentials: 'same-origin',
            redirect: 'error',
            signal,
            headers: outgoing,
            body: json === undefined ? body : JSON.stringify(json),
        }),
    );
}

/** @param {Pick<JsonResponse, "json">} response */
async function readJson(response) {
    try {
        return await overNetwork(response.json());
    } catch (error) {
        if (!(error instanceof SyntaxError)) throw error;
        return null;
    }
}

/** Errores de validación de todos los campos, sin repetir. @param {HttpErrorData | null | undefined} data */
export function fieldErrorDetails(data) {
    const messages = Object.values(data?.errors ?? {})
        .flat()
        .filter((value) => typeof value === 'string');
    return [...new Set(messages)].join(' ');
}

/** Con la sesión caducada (401) o el token vencido (419) Laravel responde en inglés, y repetir la acción no lo arregla. */
const SESSION_EXPIRED =
    'La sesión ha caducado. Recarga la página para continuar; si tienes texto sin guardar, cópialo antes.';

/** El mensaje del servidor, si trae uno que se pueda leer. @param {HttpErrorData | null} data */
export const serverMessage = (data) => (typeof data?.message === 'string' ? data.message.trim() : '');

/** @param {JsonResponse} response @param {ErrorMessage} [errorMessage] */
async function assertOk(response, errorMessage) {
    if (response.ok) return;
    const data = /** @type {HttpErrorData | null} */ (await readJson(response));
    const message = [401, 419].includes(response.status)
        ? SESSION_EXPIRED
        : errorMessage?.(data, response.status) ||
          fieldErrorDetails(data) ||
          serverMessage(data) ||
          'No se pudo completar la operación.';
    const error = new HttpError(message, response.status, data);
    error.retryAfter = Number(response.headers.get('Retry-After')) || null;
    throw error;
}

/**
 * Petición a la aplicación con la sesión web. Devuelve el JSON de la respuesta (`null` si no trae) y lanza:
 *  - `HttpError` si el servidor la rechaza, con un mensaje para la persona, el estado, los datos y la espera que pide;
 *  - un `TypeError` con mensaje legible si se corta la red;
 *  - el motivo de la cancelación si se aborta `signal`.
 * @param {string} method @param {string | URL} url @param {SessionOptions & {errorMessage?: ErrorMessage}} [options]
 */
export async function requestJson(method, url, options) {
    return readJson(await request(method, url, options));
}

/** Como `requestJson`, con el cuerpo tal cual llega. @type {(...args: Parameters<typeof requestJson>) => Promise<string>} */
export async function requestText(method, url, options) {
    return overNetwork((await request(method, url, options)).text());
}

/** @type {(...args: Parameters<typeof requestJson>) => Promise<Response>} */
async function request(method, url, { errorMessage, ...options } = {}) {
    const response = await sessionFetch(method, url, options);
    await assertOk(response, errorMessage);
    return response;
}

/** Clave de idempotencia nueva: reenviar la misma acción con la misma clave no la repite. */
export function newIdempotencyKey() {
    return `web-${crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`}`;
}

/**
 * @param {string} url
 * @param {Blob} body
 * @param {Headers} headers
 * @param {AbortSignal | undefined} signal
 * @param {(bytes: number) => void} onProgress
 * @returns {Promise<JsonResponse>}
 */
function putWithProgress(url, body, headers, signal, onProgress) {
    return new Promise((resolve, reject) => {
        signal?.throwIfAborted();
        const xhr = new XMLHttpRequest();
        const abort = () => xhr.abort();
        /** @param {() => void} callback */
        const finish = (callback) => {
            signal?.removeEventListener('abort', abort);
            xhr.upload.onprogress = null;
            callback();
        };
        xhr.open('PUT', url);
        for (const [name, value] of headers) xhr.setRequestHeader(name, value);
        xhr.upload.onprogress = (event) => {
            if (event.lengthComputable) onProgress(event.loaded);
        };
        xhr.onload = () =>
            finish(() =>
                resolve({
                    ok: xhr.status >= 200 && xhr.status < 300,
                    status: xhr.status,
                    headers: { get: (name) => xhr.getResponseHeader(name) },
                    json: async () => JSON.parse(xhr.responseText),
                }),
            );
        xhr.onerror = () => finish(() => reject(new TypeError('Error de red durante la subida.')));
        xhr.onabort = () => finish(() => reject(signal?.reason ?? new DOMException('Subida cancelada.', 'AbortError')));
        signal?.addEventListener('abort', abort, { once: true });
        try {
            xhr.send(body);
        } catch (error) {
            finish(() => reject(error));
        }
    });
}

/** @param {string} url @param {Blob} body @param {PutOptions} options */
async function putMedia(url, body, { headers, session = false, csrf, fetchImpl, signal, onProgress }) {
    const outgoing = session ? sessionHeaders(headers, csrf) : new Headers(headers);
    if (!session) {
        outgoing.delete(xsrfHeader);
        outgoing.delete('X-Requested-With');
    } else if (!sameOrigin(url)) {
        throw new Error('La subida local debe usar el origen de la aplicación.');
    }
    // XHR envía cookies a su propio origen incluso con withCredentials=false.
    // Un objeto firmado del mismo origen se sube con fetch y credenciales omitidas.
    if (onProgress && (session || !sameOrigin(url))) {
        return putWithProgress(url, body, outgoing, signal, onProgress);
    }
    const response = await overNetwork(
        fetchImpl(url, {
            method: 'PUT',
            body,
            headers: outgoing,
            signal,
            credentials: session ? 'same-origin' : 'omit',
            redirect: 'error',
        }),
    );
    if (response.ok) onProgress?.(body.size);
    return response;
}

const extensionMimes = new Map(
    Object.entries({
        jpg: 'image/jpeg',
        jpeg: 'image/jpeg',
        png: 'image/png',
        webp: 'image/webp',
        mp4: 'video/mp4',
        mov: 'video/quicktime',
        m4a: 'audio/mp4',
        aac: 'audio/aac',
        ogg: 'audio/ogg',
        mp3: 'audio/mpeg',
        wav: 'audio/wav',
        pdf: 'application/pdf',
    }),
);

/** @param {File} file */
export function mediaMime(file) {
    return file.type || extensionMimes.get(/\.([^.]+)$/.exec(file.name.toLowerCase())?.[1] ?? '') || '';
}

/** @param {File} file @param {UploadOptions} [options] */
export async function uploadMedia(
    file,
    {
        storeUrl = route('media.store'),
        completeUrl = (id) => route('media.complete', id),
        signal,
        onProgress,
        onStatus = () => {},
        onInitiated,
        csrf = readXsrfCookie,
        fetchImpl = globalThis.fetch,
    } = {},
) {
    const mime = mediaMime(file);
    const transport = { signal, csrf, fetchImpl };
    /** @type {((bytes: number) => void) | undefined} */
    const report = onProgress ? (bytes) => onProgress(bytes, file.size) : undefined;
    /** @param {string} fallback @param {string} [tooLarge] @returns {ErrorMessage} */
    const mediaError = (fallback, tooLarge) => (data, status) =>
        fieldErrorDetails(data) || (status === 413 && tooLarge) || data?.message || data?.asset?.error || fallback;
    signal?.throwIfAborted();
    onStatus('Preparando el archivo…');
    const { asset, upload } = /** @type {MediaUploadStart} */ (
        await requestJson('POST', storeUrl, {
            ...transport,
            // Si el cliente gestiona la reserva, necesita su UUID incluso si cancela mientras llega el ticket.
            signal: onInitiated ? undefined : signal,
            json: { name: file.name, mime, size: file.size },
            errorMessage: mediaError('No se pudo preparar la subida.'),
        })
    );

    onInitiated?.(asset.id);
    signal?.throwIfAborted();
    /** @param {{number:number,etag:string}[]} parts @param {AbortSignal} [retrySignal] */
    async function complete(parts, retrySignal) {
        const data = /** @type {MediaUploadResult | null} */ (
            await requestJson('POST', completeUrl(asset.id), {
                ...transport,
                signal: retrySignal,
                json: parts.length ? { parts } : {},
                errorMessage: mediaError('No se pudo completar la subida.'),
            })
        );
        return validated(data?.asset);
    }
    /** @param {MediaAsset | undefined} ready */
    function validated(ready) {
        if (ready?.status !== 'listo')
            throw new HttpError(ready?.error || 'El fichero no es válido.', 422, { asset: ready });
        return ready;
    }
    /** @type {{number:number,etag:string}[]} */
    const parts = [];
    /** @param {unknown} failure */
    function retryValidation(failure) {
        if (
            mime.startsWith('audio/') &&
            (failure instanceof TypeError || (failure instanceof HttpError && failure.status === 503))
        ) {
            throw Object.assign(failure, {
                resume: (/** @type {AbortSignal} */ retrySignal) => complete(parts, retrySignal),
            });
        }
        throw failure;
    }
    let ready;
    if (upload.mode === 'local') {
        onStatus('Subiendo el archivo…');
        const response = await putMedia(upload.url, file, {
            ...transport,
            session: true,
            headers: mime ? { 'Content-Type': mime } : undefined,
            onProgress: report,
        });
        await assertOk(
            response,
            mediaError('La subida fue rechazada.', 'El archivo supera el tamaño que admite el servidor.'),
        ).catch(retryValidation);
        ready = /** @type {MediaUploadResult | null} */ (await readJson(response))?.asset;
    } else {
        if (upload.mode === 'single') {
            onStatus('Subiendo el archivo…');
            const response = await putMedia(upload.url, file, {
                ...transport,
                headers: upload.headers,
                onProgress: report,
            });
            if (!response.ok) throw new HttpError('El almacenamiento rechazó la subida.', response.status);
        } else if (upload.mode === 'multipart') {
            let done = 0;
            for (const part of upload.parts) {
                const start = (part.number - 1) * upload.part_size;
                const body = file.slice(start, Math.min(start + upload.part_size, file.size));
                onStatus(`Subiendo parte ${part.number} de ${upload.parts.length}…`);
                const response = await putMedia(part.url, body, {
                    ...transport,
                    onProgress: report ? (bytes) => report(done + bytes) : undefined,
                });
                const etag = response.headers.get('ETag');
                if (!response.ok || !etag)
                    throw new HttpError('No se pudo confirmar una parte de la subida.', response.status);
                parts.push({ number: part.number, etag });
                done += body.size;
            }
        } else {
            throw new HttpError('El modo de subida no está disponible.', 422);
        }
        onStatus('Validando el archivo…');
        return complete(parts, signal).catch(retryValidation);
    }
    return validated(ready);
}
