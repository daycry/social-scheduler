import { shallowReactive } from 'vue';

/**
 * Archivos de Recursos que muestra un formulario: los que envía el servidor, ya guardados, y los elegidos después en el selector.
 * @template {{ id: string, name: string }} Asset
 * @param {() => Asset[]} saved
 */
export function useChosenAssets(saved) {
    /** @type {Map<string, Asset>} */
    const chosen = shallowReactive(new Map());
    return {
        /** @param {string | null | undefined} id */
        assetOf: (id) =>
            id
                ? (saved().find((asset) => asset.id === id) ?? chosen.get(id) ?? { id, name: 'Archivo no disponible' })
                : null,
        /**
         * Recuerda lo elegido y devuelve el id que guarda el formulario.
         * @param {Asset | null} asset
         */
        choose(asset) {
            if (asset) chosen.set(asset.id, asset);
            return asset?.id ?? null;
        },
    };
}
