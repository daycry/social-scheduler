import { computed, inject, onScopeDispose, provide, reactive, shallowReactive } from 'vue';
import { resourceQueue } from '../lib/resourceQueue.js';
import { uploadMedia, fieldErrorDetails } from '../lib/http.js';
import { studioRequest } from '../Studio/api.js';

export function useResourceUploads(rows, brandId, linked, idle) {
    return resourceQueue(
        rows,
        (file, options, folder) =>
            uploadMedia(file, {
                ...options,
                errorDetails: fieldErrorDetails,
                storeUrl: route('brands.resources.upload', {
                    brand: brandId,
                    ...(folder ? { folder_id: folder } : {}),
                }),
            }),
        async (asset, folder) => {
            await studioRequest('POST', route('brands.resources.action', brandId), {
                action: 'attach',
                media_id: asset.id,
                parent_id: folder,
            });
            linked(asset, folder);
        },
        (id) => studioRequest('DELETE', route('media.destroy', id)),
        idle,
    );
}

const pickerUploads = Symbol('pickerUploads');

function brandQueue(brandId) {
    const rows = reactive([]);
    const listeners = new Set();
    const queue = useResourceUploads(
        rows,
        brandId,
        (asset, folder) => listeners.forEach((listener) => listener.linked(asset, folder)),
        () => Promise.all(Array.from(listeners, (listener) => listener.idle())),
    );
    const uploading = computed(() => rows.some(row => ['pendiente', 'subiendo', 'vinculando'].includes(row.state)));
    return { rows, queue, listeners, uploading };
}

// La página mantiene las transferencias incluso cuando desmonta un panel o su diálogo.
export function providePickerUploads() {
    const brands = shallowReactive(new Map());
    provide(pickerUploads, (brandId) => {
        if (!brands.has(brandId)) brands.set(brandId, brandQueue(brandId));
        return brands.get(brandId);
    });
    onScopeDispose(() => {
        for (const { rows, queue } of brands.values()) rows.forEach(queue.cancel);
    });
    return { uploading: computed(() => Array.from(brands.values()).some(brand => brand.uploading.value)) };
}

export function usePickerUploads(brandId, linked, idle) {
    const getQueue = inject(pickerUploads, null);
    const { rows, queue, listeners, uploading } = getQueue ? getQueue(brandId) : brandQueue(brandId);
    const listener = { linked, idle };
    listeners.add(listener);
    return {
        rows,
        queue,
        uploading,
        detach: () => {
            listeners.delete(listener);
            if (!getQueue) rows.forEach(queue.cancel);
        },
    };
}
