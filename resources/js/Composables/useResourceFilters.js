import { computed, reactive, ref } from 'vue';

const criteria = ['search', 'kind', 'date_from', 'date_to', 'min_size', 'max_size', 'unused', 'origin'];

/**
 * Filtros de Recursos y dónde se aplican. Con un criterio activo se busca en toda la marca, salvo que se pida solo la carpeta
 * abierta; el servidor entiende «toda la marca» cuando no recibe `folder_id`.
 * @param {import('vue').Ref<string>} selected carpeta elegida, `root` o `unclassified`
 * @param {Record<string, unknown>} [initial]
 */
export function useResourceFilters(selected, initial = {}) {
    const filters = reactive(
        /** @type {Record<string, any>} */ (
            Object.fromEntries([...criteria, 'sort'].map((key) => [key, initial[key] ?? '']))
        ),
    );
    const everywhere = ref(!initial.folder_id);
    // Un tamaño de 0 no filtra nada.
    const applied = computed(() => criteria.filter((key) => filters[key] && filters[key] !== '0'));
    const active = computed(() => applied.value.length > 0);
    const folder = computed(() => (['root', 'unclassified'].includes(selected.value) ? null : selected.value));
    const parameters = computed(() => ({
        ...Object.fromEntries(applied.value.map((key) => [key, filters[key]])),
        ...(filters.sort && filters.sort !== 'recent' ? { sort: filters.sort } : {}),
        ...(selected.value === 'unclassified'
            ? { scope: 'unclassified' }
            : folder.value && !(active.value && everywhere.value)
              ? { folder_id: folder.value }
              : {}),
    }));

    return {
        filters,
        active,
        everywhere,
        folder,
        parameters,
        /** @param {string} key @param {unknown} value */
        change(key, value) {
            const before = active.value;
            filters[key] = value;
            if (!before && active.value) everywhere.value = true;
        },
        reset() {
            for (const key of criteria) filters[key] = '';
        },
        /** Elegir una carpeta con un filtro puesto lo limita a ella. */
        narrow() {
            everywhere.value = false;
        },
    };
}
