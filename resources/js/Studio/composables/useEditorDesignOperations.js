import { kitNotice } from '../kit-notice.js';
import { ref } from 'vue';
import { validateDocument, findPage } from '../document.js';
import { downloadBlob } from '../download.js';

export function useEditorDesignOperations({
    request,
    documentData,
    name,
    template,
    kitRevision,
    pageId,
    snapshot,
    error,
    run,
    fit,
    reloadCanvas,
    updateFonts,
    ensureAssets,
    revision,
    templateFields,
    unrecognizedFields,
    conflict,
    dirty,
    status,
    automationMessage,
    savedOperation,
    commitHistory,
    resetHistory,
}) {
    const designWidth = ref(documentData.value.width);
    const designHeight = ref(documentData.value.height);
    const resizeMode = ref('contain');
    const templateSaveError = ref('');
    const templateSaveOpen = ref(false);
    const templateName = ref('');
    const templateCreated = ref(null);
    const variantsOpen = ref(false);
    const variantsCreated = ref([]);

    function applySavedDesign(design) {
        documentData.value = validateDocument(design.document);
        revision.value = design.revision;
        kitRevision.value = design.revision;
        name.value = design.name;
        template.value = design.is_template;
        templateFields.value = design.template_fields ?? [];
        unrecognizedFields.value = design.unrecognized_fields ?? [];
        designWidth.value = documentData.value.width;
        designHeight.value = documentData.value.height;
        dirty.value = false;
    }

    async function acceptDesignMutation(design) {
        applySavedDesign(design);
        if (!findPage(documentData.value, pageId.value)) pageId.value = documentData.value.pages[0].id;
        commitHistory();
        try {
            await ensureAssets(design.document);
        } catch (failure) {
            // La mutación ya se guardó. Detener los PATCH hasta recuperar la revisión y sus recursos juntos.
            conflict.value = true;
            status.value = 'Recuperando la versión guardada…';
            try {
                await loadLatestDesign(design.revision);
                fit();
            } catch (retry) {
                status.value = 'No se pudo recuperar la versión guardada';
                throw new Error(status.value + ': ' + retry.message, { cause: failure });
            }
            return;
        }
        if (design.fonts) await updateFonts({ fonts: design.fonts });
        status.value = 'Guardado';
        await reloadCanvas();
        fit();
    }
    function resizeDesign() {
        return savedOperation(async () => {
            const result = await request('POST', 'studio.designs.resize', {
                revision: revision.value,
                width: Number(designWidth.value),
                height: Number(designHeight.value),
                mode: resizeMode.value,
            });
            await acceptDesignMutation(result.design);
            automationMessage.value = 'Tamaño actualizado en todas las páginas.';
        });
    }
    function openTemplateSave() {
        templateName.value = `${name.value.slice(0, 240)} — plantilla`;
        templateCreated.value = null;
        templateSaveError.value = '';
        templateSaveOpen.value = true;
    }
    async function saveTemplate() {
        const result = await savedOperation(async () => {
            const response = await request('POST', 'studio.designs.template', {
                revision: revision.value,
                name: templateName.value.trim(),
            });
            templateCreated.value = response.design;
        }, templateSaveError);
        if (conflict.value) templateSaveOpen.value = false;
        return result;
    }
    function openVariants() {
        return savedOperation(async () => {
            variantsCreated.value = [];
            variantsOpen.value = true;
        });
    }
    function createVariants(payload) {
        return savedOperation(async () => {
            const result = await request('POST', 'studio.designs.variants', { ...payload, revision: revision.value });
            variantsCreated.value = result.designs;
            if (result.kit) automationMessage.value = kitNotice(result.kit);
        });
    }
    function applyBrandKit() {
        return savedOperation(async () => {
            const result = await request('POST', 'studio.designs.apply-kit', { revision: revision.value });
            if (result.kit.changed) await acceptDesignMutation(result.design);
            automationMessage.value = kitNotice(result.kit);
        });
    }

    function downloadLocal() {
        downloadBlob(
            new Blob([JSON.stringify(snapshot(), null, 2)], { type: 'application/json' }),
            `${name.value}-copia-local.json`,
        );
    }
    async function loadLatestDesign(confirmedRevision) {
        const latest = await request('GET', 'studio.designs.show');
        await ensureAssets(latest.design.document, latest.assets);
        if (latest.design.fonts || latest.fonts) await updateFonts({ fonts: latest.design.fonts ?? latest.fonts });
        applySavedDesign(latest.design);
        if (latest.design.revision !== confirmedRevision) {
            pageId.value = documentData.value.pages[0].id;
            resetHistory();
        }
        conflict.value = false;
        status.value = 'Guardado';
        error.value = '';
        await reloadCanvas();
    }
    function recover() {
        return run(loadLatestDesign);
    }

    return {
        designWidth,
        designHeight,
        resizeMode,
        templateSaveError,
        templateSaveOpen,
        templateName,
        templateCreated,
        variantsOpen,
        variantsCreated,
        acceptDesignMutation,
        resizeDesign,
        openTemplateSave,
        saveTemplate,
        openVariants,
        createVariants,
        applyBrandKit,
        downloadLocal,
        recover,
    };
}
