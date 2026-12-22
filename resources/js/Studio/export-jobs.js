import { requestJson } from '../lib/http.js';

/** Native jobs always use the immutable server revision, never the browser's static frame renderer. */
export function createStudioExportClient({ request = requestJson, url = (name, id) => route(name, id) } = {}) {
    return {
        async start(designId, options) {
            const { revision, format, pages, scale, quality, transparent = false, watermark, frame_times } = options;
            // La transparencia solo se envía en las imágenes con marca de agua: el vídeo y el PPTX nunca la admiten.
            const result = await request('POST', url('studio.exports.render', designId), {
                json: {
                    revision,
                    format,
                    pages,
                    scale,
                    quality,
                    transparent: watermark === true && transparent === true,
                    ...(watermark === undefined ? {} : { watermark }),
                    ...(watermark === true && frame_times ? { frame_times } : {}),
                },
            });
            return result.export;
        },
        list: (designId, page = 1, signal) =>
            request('GET', `${url('studio.exports.index', designId)}?page=${page}`, { signal }),
        async cancel(id) {
            return (await request('POST', url('studio.exports.cancel', id), { json: {} })).export;
        },
        async retry(id) {
            return (await request('POST', url('studio.exports.retry', id), { json: {} })).export;
        },
        saveResources: (id) => request('POST', url('studio.exports.resources', id), { json: {} }),
        post: (id, postId) =>
            request('POST', url('studio.exports.post', id), { json: postId ? { post_id: postId } : {} }),
    };
}

/** Poll a whole history page, stop on terminal results, and fence every view against late responses. */
export function createExportMonitor({
    load,
    onUpdate,
    onState = () => {},
    schedule = setTimeout,
    cancel = clearTimeout,
    now = Date.now,
    interval = 2000,
    timeout = 300000,
}) {
    let generation = 0,
        active = false,
        timer,
        startedAt,
        inFlight,
        controller;
    let state = { loading: false, paused: false, error: '' };
    const notify = (patch) => {
        state = { ...state, ...patch };
        onState(state);
    };
    const clear = () => {
        cancel(timer);
        timer = undefined;
    };
    async function tick(token) {
        if (!active || token !== generation) return false;
        if (inFlight) {
            await inFlight;
            return tick(token);
        }
        if (now() - startedAt > timeout) {
            notify({ loading: false, paused: true });
            return false;
        }
        let finish;
        inFlight = new Promise((resolve) => {
            finish = resolve;
        });
        controller = new AbortController();
        notify({ loading: true });
        try {
            const data = await load({ signal: controller.signal });
            if (!active || token !== generation) return false;
            onUpdate(data);
            if (data.exports.some((job) => ['pending', 'processing'].includes(job.status)))
                timer = schedule(() => tick(token), interval);
            return true;
        } catch (error) {
            if (active && token === generation)
                notify({ paused: true, error: error.message || 'No se pudo consultar el historial.' });
            return false;
        } finally {
            inFlight = null;
            controller = null;
            if (active && token === generation) notify({ loading: false });
            finish();
        }
    }
    function stop() {
        generation++;
        active = false;
        clear();
        controller?.abort();
        notify({ loading: false });
    }
    return {
        start() {
            stop();
            active = true;
            startedAt = now();
            notify({ loading: true, paused: false, error: '' });
            return tick(generation);
        },
        refresh() {
            if (!active || inFlight) return Promise.resolve(false);
            clear();
            startedAt = now();
            notify({ paused: false, error: '' });
            return tick(generation);
        },
        stop,
    };
}
