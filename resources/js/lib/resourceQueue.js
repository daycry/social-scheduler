import { HttpError } from './http.js';

/** @typedef {import('../types/resources').QueueRow} QueueRow */
/** @param {QueueRow[]} rows
 * @param {import('../types/resources').UploadFile} upload
 * @param {(asset: {id:string}, destination:string|null) => Promise<void>} link
 * @param {(id:string) => Promise<void>} release
 * @param {() => void | Promise<void>} onIdle
 * @param {(ms: number) => Promise<unknown>} pause */
export function resourceQueue(
    rows,
    upload,
    link,
    release,
    onIdle = () => {},
    pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
) {
    let active = 0;
    /** Espera común cuando el servidor limita las altas por minuto. @type {Promise<unknown> | null} */
    let cooldown = null;
    /** @param {QueueRow} row */
    async function run(row) {
        const controller = new AbortController();
        row.controller = controller;
        row.error = '';
        try {
            if (row.resume) {
                row.state = 'subiendo';
                row.asset = await row.resume(controller.signal);
                row.resume = null;
                row.reserved = null;
            } else if (!row.asset) {
                row.state = 'subiendo';
                if (row.reserved) {
                    await release(row.reserved);
                    row.reserved = null;
                }
                row.asset = await upload(
                    row.file,
                    {
                        signal: controller.signal,
                        onInitiated: (id) => {
                            row.reserved = id;
                        },
                        onProgress: (bytes, total) => {
                            row.progress = Math.round((bytes * 100) / total);
                        },
                    },
                    row.destination,
                );
                row.reserved = null;
            }
            controller.signal.throwIfAborted();
            row.state = 'vinculando';
            await link(row.asset, row.destination);
            row.state = 'listo';
        } catch (failure) {
            if (!controller.signal.aborted && failure instanceof HttpError && failure.status === 429 && row.waits < 5) {
                row.waits++;
                row.state = 'pendiente';
                cooldown ??= pause((failure.retryAfter ?? 15) * 1000).finally(() => {
                    cooldown = null;
                });
                return;
            }
            row.state = controller.signal.aborted ? 'cancelado' : 'error';
            row.error = controller.signal.aborted
                ? 'Subida cancelada.'
                : failure instanceof Error
                  ? failure.message
                  : String(failure);
            if (
                !controller.signal.aborted &&
                failure instanceof Error &&
                'resume' in failure &&
                typeof failure.resume === 'function'
            ) {
                row.resume = /** @type {QueueRow['resume']} */ (failure.resume);
                return;
            }
            if (row.resume && !controller.signal.aborted && failure instanceof TypeError) return;
            if (
                row.resume &&
                !controller.signal.aborted &&
                failure instanceof Error &&
                'status' in failure &&
                failure.status === 503
            )
                return;
            row.resume = null;
            if (controller.signal.aborted && row.asset) {
                row.reserved = row.asset.id;
                row.asset = null;
            }
            if (row.reserved) {
                try {
                    await release(row.reserved);
                    row.reserved = null;
                } catch (cleanup) {
                    row.error += ' · ' + (cleanup instanceof Error ? cleanup.message : String(cleanup));
                }
            }
        } finally {
            row.controller = null;
        }
    }
    async function worker() {
        active++;
        try {
            let row;
            while ((row = rows.find((item) => item.state === 'pendiente'))) {
                if (cooldown) await cooldown;
                else await run(row);
            }
        } finally {
            active--;
            if (!active) await onIdle();
        }
    }
    function drain() {
        return Promise.all(Array.from({ length: 3 - active }, worker));
    }
    return {
        rows,
        /** @param {File[]} files @param {string|null} destination */
        add(files, destination) {
            if (files.length > 50) throw new Error('Elige hasta 50 archivos por lote.');
            rows.push(
                ...files.map(
                    (file) =>
                        /** @type {QueueRow} */ ({
                            file,
                            destination,
                            state: 'pendiente',
                            progress: 0,
                            error: '',
                            controller: null,
                            waits: 0,
                            reserved: null,
                            resume: null,
                            asset: null,
                        }),
                ),
            );
            return drain();
        },
        /** @param {QueueRow} row */
        retry(row) {
            if (!['error', 'cancelado'].includes(row.state) || row.controller) return;
            row.state = 'pendiente';
            row.waits = 0;
            return drain();
        },
        retryFailed() {
            return Promise.all(rows.filter((row) => row.state === 'error').map((row) => this.retry(row)));
        },
        /** Retira de la lista lo que ya no necesita atención. */
        clearFinished() {
            for (let i = rows.length - 1; i >= 0; i--) {
                if (rows[i].state === 'listo' || (rows[i].state === 'cancelado' && !rows[i].controller))
                    rows.splice(i, 1);
            }
        },
        /** @param {QueueRow} row */
        async cancel(row) {
            if (row.resume && !row.controller && row.reserved) {
                row.resume = null;
                row.state = 'cancelado';
                try {
                    await release(row.reserved);
                    row.reserved = null;
                } catch (failure) {
                    row.error = failure instanceof Error ? failure.message : String(failure);
                }
            }
            if (row.state === 'pendiente') {
                row.state = 'cancelado';
                row.error = 'Subida cancelada.';
            }
            if (row.state === 'subiendo') row.controller?.abort();
        },
    };
}
