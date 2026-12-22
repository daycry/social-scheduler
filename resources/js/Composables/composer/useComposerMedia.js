import { computed, onBeforeUnmount, ref } from 'vue';

const targetMediaItem = (id) => ({ id, alt: '', cover_id: null });

/** Trabaja con el formulario reactivo del compositor y refs para el post y la configuración de medios. */
export function useComposerMedia({ form, post, initialMedia = [], mediaMetaSource, altMaxSource }) {
    // Metadatos de la media elegida (para mostrar nombre/duración y la previsualización).
    const mediaItems = ref([...(post.value?.media ?? initialMedia)]);
    // Archivos que solo usa un destino o que se quitaron de la media común.
    const extraAssets = ref([...(post.value?.target_media_assets ?? [])]);
    const objectUrls = [];
    const previews = ref({});
    onBeforeUnmount(() => objectUrls.forEach((u) => URL.revokeObjectURL(u)));

    const onUploaded = (asset, file) => {
        // Idempotente: un sondeo repetido (o un doble evento) no duplica la media en la lista ni en la publicacion.
        if (form.media.includes(asset.id) || mediaItems.value.some((m) => m.id === asset.id)) return;
        mediaItems.value.push(asset);
        form.media.push(asset.id);
        if (file && (asset.kind === 'image' || asset.kind === 'video')) {
            const url = URL.createObjectURL(file);
            objectUrls.push(url);
            previews.value[asset.id] = url;
        }
    };
    const removeMedia = (id) => {
        if (
            post.value?.studio_origin_url &&
            post.value.media?.some((asset) => asset.id === id) &&
            !form.detached_media.includes(id)
        ) {
            form.detached_media.push(id);
        }
        const gone = mediaItems.value.find((m) => m.id === id);
        if (gone) extraAssets.value = [...extraAssets.value.filter((asset) => asset.id !== id), gone];
        mediaItems.value = mediaItems.value.filter((m) => m.id !== id);
        form.media = form.media.filter((m) => m !== id);
    };
    const move = (index, delta) => {
        const to = index + delta;
        if (to < 0 || to >= form.media.length) return;
        [form.media[index], form.media[to]] = [form.media[to], form.media[index]];
    };
    const mediaById = (id) => mediaItems.value.find((m) => m.id === id) ?? extraAssets.value.find((m) => m.id === id);

    // Media por destino (T-17). Un destino sin `media` hereda la común; «Personalizar» la copia para editarla sola; «Volver a la común»
    // la descarta. La media EFECTIVA de un destino es lo que se valida, se previsualiza y se publica.
    const mediaMeta = computed(() => mediaMetaSource.value ?? {});
    const altMax = computed(() => altMaxSource.value ?? 1000);
    const hasOwnMedia = (target) => Array.isArray(target?.media);
    const effectiveMedia = (target) => (hasOwnMedia(target) ? target.media : form.media.map(targetMediaItem));
    const customizeMedia = (target) => {
        target.media = form.media.map(targetMediaItem);
    };
    const unlinkRemovedTargetMedia = (target, ids) => {
        if (!post.value?.studio_origin_url) return;
        const saved = post.value.targets.find(
            (item) => item.account_id === target.account_id && item.content_type === target.content_type,
        );
        if (!saved) return;
        const inherited = saved.media ?? post.value.media;
        const removed = inherited.map((asset) => asset.id).filter((id) => ids.includes(id));
        if (removed.length) target.detached_media = [...new Set([...(target.detached_media ?? []), ...removed])];
    };
    const resetMedia = (target) => {
        if (post.value?.studio_origin_url) {
            const common = new Set(form.media);
            const removed = (target.media ?? []).map((asset) => asset.id).filter((id) => !common.has(id));
            unlinkRemovedTargetMedia(target, removed);
            // Al volver a heredar, se descartan las marcas de los archivos que siguen en la lista común.
            target.detached_media = (target.detached_media ?? []).filter((id) => !common.has(id));
        }
        target.media = null;
    };
    const moveTargetMedia = (target, index, delta) => {
        const to = index + delta;
        if (!hasOwnMedia(target) || to < 0 || to >= target.media.length) return;
        [target.media[index], target.media[to]] = [target.media[to], target.media[index]];
    };
    const removeTargetMedia = (target, index) => {
        const [removed] = target.media.splice(index, 1);
        if (removed) unlinkRemovedTargetMedia(target, [removed.id]);
    };
    // La media propia del destino también se elige entre los Recursos de la marca.
    const addTargetMedia = (target, asset) => {
        if (!asset || target.media.some((item) => item.id === asset.id)) return;
        const known = mediaById(asset.id);
        if (known) Object.assign(known, asset);
        else extraAssets.value.push(asset);
        target.media.push(targetMediaItem(asset.id));
    };
    const addableMedia = (target) =>
        mediaItems.value.filter((asset) => !target.media?.some((item) => item.id === asset.id));

    return {
        mediaItems,
        previews,
        onUploaded,
        removeMedia,
        move,
        mediaById,
        mediaMeta,
        altMax,
        hasOwnMedia,
        effectiveMedia,
        customizeMedia,
        resetMedia,
        moveTargetMedia,
        removeTargetMedia,
        addTargetMedia,
        addableMedia,
    };
}
