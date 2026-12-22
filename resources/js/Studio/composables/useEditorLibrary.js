import { ref } from 'vue';

export function useEditorLibrary({
    initialAssets,
    initialFonts,
    error,
    leftPanel,
    getAdapter,
    run,
    isActive,
    loadDesign,
}) {
    const localAssets = ref(initialAssets ?? []);
    const localFonts = ref([...initialFonts]);

    const imageJobSource = ref(null);
    const aiPresetId = ref(null);
    const aiPresetToken = ref(0);
    const imageJobToken = ref(0);
    const imageBusy = ref(false);
    async function updateFonts({ fonts = [], deletedIds = [] }) {
        if (!isActive()) return;
        const next = new Map(localFonts.value.map((font) => [font.id, font]));
        fonts.forEach((font) => next.set(font.id, font));
        deletedIds.forEach((id) => next.delete(id));
        localFonts.value = [...next.values()];
        await run(async () => {
            await getAdapter()?.setFonts(localFonts.value);
        });
    }
    function mergeAssets(assets) {
        if (!isActive()) return;
        const ids = new Set(assets.map((asset) => asset.id));
        localAssets.value = [...assets, ...localAssets.value.filter((asset) => !ids.has(asset.id))];
        getAdapter()?.setAssets(localAssets.value);
    }
    function registerAsset(asset) {
        mergeAssets([asset]);
    }
    async function ensureAssets(document, available) {
        const known = new Set(localAssets.value.map((asset) => asset.id));
        const missing = (node) =>
            node &&
            typeof node === 'object' &&
            ((node.asset_id && !known.has(node.asset_id)) || Object.values(node).some(missing));
        if (missing(document)) {
            mergeAssets(available ?? (await loadDesign()).assets);
        }
    }

    function removeBackground(assetId) {
        if (!isActive() || imageBusy.value) return;
        const asset = localAssets.value.find((entry) => entry.id === assetId && entry.kind === 'image');
        if (!asset) {
            error.value = 'Selecciona una imagen de los recursos de esta marca.';
            return;
        }
        imageJobSource.value = asset;
        imageJobToken.value++;
        leftPanel.value = 'assets';
    }
    function editWithAi(assetId) {
        if (!isActive()) return;
        aiPresetId.value = assetId;
        aiPresetToken.value++;
        leftPanel.value = 'ai';
    }

    return {
        localAssets,
        localFonts,
        imageJobSource,
        aiPresetId,
        aiPresetToken,
        imageJobToken,
        imageBusy,
        updateFonts,
        registerAsset,
        ensureAssets,
        removeBackground,
        editWithAi,
    };
}
