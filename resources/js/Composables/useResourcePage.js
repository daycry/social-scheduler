import { ref } from 'vue';
import { studioRequest } from '@/Studio/api';

/** `received` recibe la primera página y `failed`, el error de una carga. */
export function useResourcePage(url, parameters, initial = {}, received = () => {}, failed = () => {}) {
    const assets = ref(initial.media ?? []);
    const cursor = ref(initial.next_cursor ?? null);
    const loading = ref(false);
    const error = ref('');
    let request;
    let timer;
    let currentQuery = new URLSearchParams(parameters()).toString();

    async function load(append = false, retain = false, added = new Set()) {
        if (append && (loading.value || !cursor.value)) return;
        clearTimeout(timer);
        request?.abort();
        const current = new AbortController();
        request = current;
        loading.value = true;
        error.value = '';
        const params = new URLSearchParams(parameters());
        const query = params.toString();
        const previous = new Set(retain && query === currentQuery ? assets.value.map((item) => item.id) : []);
        let target = previous.size;
        if (!append && !retain) {
            assets.value = [];
            cursor.value = null;
        }
        try {
            const items = append ? [...assets.value] : [];
            const seen = new Set(items.map((item) => item.id));
            let next = append ? cursor.value : null;
            let firstPage;
            do {
                if (next) params.set('cursor', next);
                if (firstPage) params.set('limit', String(Math.min(firstPage.media.length, target - items.length)));
                const result = await studioRequest('GET', url() + '?' + params, undefined, { signal: current.signal });
                if (current.signal.aborted) return;
                firstPage ??= result;
                for (const item of result.media) {
                    if (seen.has(item.id)) continue;
                    if (added.has(item.id) && !previous.has(item.id)) target++;
                    items.push(item);
                    seen.add(item.id);
                }
                next = result.next_cursor;
            } while (next && items.length < target);
            assets.value = items;
            cursor.value = next;
            currentQuery = query;
            received(firstPage);
            return true;
        } catch (failure) {
            if (current.signal.aborted) return;
            error.value = failure.message;
            failed(failure);
        } finally {
            if (!current.signal.aborted) loading.value = false;
        }
    }

    /** Completa las vistas previas que se estaban generando sin mover la lista. */
    async function updateThumbnails(signal) {
        const params = new URLSearchParams(parameters());
        for (const asset of assets.value.filter((item) => item.thumbnail_pending).slice(0, 50)) params.append('ids[]', asset.id);
        params.set('limit', '50');
        const { media } = await studioRequest('GET', url() + '?' + params, undefined, { signal });
        const fresh = new Map(media.map((item) => [item.id, item]));
        for (const asset of assets.value) {
            const { thumbnail_url, resource_thumbnail_url, thumbnail_pending } = fresh.get(asset.id) ?? asset;
            Object.assign(asset, { thumbnail_url, resource_thumbnail_url, thumbnail_pending });
        }
    }

    return {
        assets,
        cursor,
        loading,
        error,
        refresh: (retain = false, added) => load(false, retain, added),
        more: () => load(true),
        updateThumbnails,
        search: () => {
            currentQuery = null;
            clearTimeout(timer);
            request?.abort();
            cursor.value = null;
            loading.value = true;
            error.value = '';
            timer = setTimeout(() => load(false, true), 250);
        },
        abort: () => {
            clearTimeout(timer);
            request?.abort();
            loading.value = false;
        },
    };
}
