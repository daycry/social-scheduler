<script setup>
import { computed, ref, useId } from 'vue';
import AttachmentResourceStatus from '@/Components/Composer/AttachmentResourceStatus.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import AiNotConfigured from '@/Components/AiNotConfigured.vue';
import InfoNote from '@/Components/InfoNote.vue';
import { useAiStatus } from '@/Composables/useAiStatus';
import { useDeferredDialog } from '@/Composables/useDeferredDialog';
import { useConfirm } from '@/Composables/useConfirm';
import { useComposerContext } from '@/Composables/useComposer';
import { focusEditedBlock } from '@/lib/form-errors';
import { HttpError } from '@/lib/http';

/**
 * Media por destino (T-17). Por defecto cada red publica la media común; «Personalizar media para esta red» copia esa lista para que
 * la red tenga su propia selección, orden, texto alternativo y portada. «Volver a la media común» descarta la propia. Lo que se
 * valida, se previsualiza y se publica es siempre la media EFECTIVA de la red.
 *
 * «Generar» (T-82) propone el texto alternativo de una imagen con la IA (`StudioAiText::describe`): lo pone en el campo, que sigue siendo
 * editable antes de guardar. Sin IA configurada el botón queda inactivo y explica por qué.
 */
const props = defineProps({ row: { type: Object, required: true } });
const {
    form, editable, mediaById, mediaMeta, altMax, hasOwnMedia, customizeMedia, resetMedia, moveTargetMedia, removeTargetMedia,
    addTargetMedia, addableMedia, brand,
} = useComposerContext();

const target = computed(() => props.row.target);
const own = computed(() => hasOwnMedia(target.value));
const meta = computed(() => mediaMeta.value[target.value.content_type] ?? { alt: false, cover: false });
const covers = computed(() => [...form.media, ...(target.value.media ?? []).map((m) => m.cover_id).filter(Boolean)]
    .map((id) => mediaById(id)).filter((m, i, all) => m && m.kind === 'image' && all.findIndex((x) => x.id === m.id) === i));
const idBase = computed(() => `target-media-${props.row.key}`);
const name = (id) => mediaById(id)?.name ?? `Archivo ${id}`;
const isVideo = (id) => mediaById(id)?.kind === 'video';
const ownList = ref(null);
const moveOwn = (index, delta) => {
    moveTargetMedia(target.value, index, delta);
    focusEditedBlock(ownList.value, index + delta, delta);
};
const pickerButton = ref(null);
const picker = useDeferredDialog(() => import('./MediaLibraryPicker.vue'));

const ask = useConfirm();
const { enabled, vision, loaded, call } = useAiStatus();
const altNoteId = useId();
const altBusy = ref(null); // id de la media cuyo alt se está generando
const altErrors = ref({}); // mensaje por id de media
const altUnavailable = computed(() => !enabled.value || !vision.value);
const hasAltField = computed(() => meta.value.alt && target.value.media.some((m) => !isVideo(m.id)));
const generateAlt = async (item) => {
    altErrors.value = { ...altErrors.value, [item.id]: '' };
    // Un texto alternativo ya escrito no se sobrescribe sin confirmar (y la confirmación va antes de gastar un uso de IA).
    if (item.alt?.trim() && !(await ask({ title: 'Reemplazar texto alternativo', message: 'Ya has escrito un texto alternativo para este archivo. ¿Reemplazarlo por el generado?', confirmLabel: 'Reemplazar' }))) return;
    altBusy.value = item.id;
    try {
        const data = await call('ai.alt', { media_id: item.id }, {
            errorMessage: (data) => data?.errors?.media_id?.[0] ?? data?.message ?? 'No se pudo generar el texto alternativo.',
        });
        if (data?.text) item.alt = data.text.slice(0, altMax.value);
    } catch (failure) {
        altErrors.value = { ...altErrors.value, [item.id]: failure instanceof HttpError ? failure.message : 'No se pudo contactar con el asistente.' };
    } finally {
        altBusy.value = null;
    }
};
function addFromResources(chosen) {
    for (const asset of chosen) addTargetMedia(target.value, { ...asset, in_resources: true, preview_url: route('media.file', asset.id, false) });
    picker.close();
}
const onAdd = (e) => {
    addTargetMedia(target.value, mediaById(e.target.value));
    e.target.value = '';
};
</script>

<template>
    <section
        class="mt-4 rounded-sm border border-border p-3"
        :aria-labelledby="`${idBase}-title`"
        data-testid="target-media-panel"
    >
        <h3
            :id="`${idBase}-title`"
            class="flex flex-wrap items-center gap-2 text-sm font-medium text-foreground-strong"
        >
            Media de {{ row.label }}
            <span
                v-if="own"
                class="rounded-sm bg-accent-marker px-1.5 text-xs text-accent-strong"
                data-testid="target-media-own"
                >media propia</span
            >
            <span
                v-else
                class="rounded-sm bg-surface-hover px-1.5 text-xs text-foreground-secondary"
                data-testid="target-media-inherited"
                >media común</span
            >
        </h3>

        <template v-if="!own">
            <p class="mt-1 text-xs text-foreground-secondary"
                >Esta red publica la media común ({{ form.media.length }}
                {{ form.media.length === 1 ? 'archivo' : 'archivos' }}).</p
            >
            <button
                v-if="editable"
                type="button"
                class="btn btn-secondary mt-2 px-3 py-1 text-sm"
                data-testid="target-media-customize"
                @click="customizeMedia(target)"
                >Personalizar media para esta red</button
            >
        </template>

        <template v-else>
            <p class="mt-1 text-xs text-foreground-secondary">Solo esta red publica estos archivos, en este orden.</p>
            <p
                v-if="!target.media.length"
                class="mt-2 text-sm text-foreground-secondary"
                data-testid="target-media-empty"
                >Esta red no publicará ningún archivo.</p
            >
            <ul v-else ref="ownList" class="mt-2 space-y-2">
                <li
                    v-for="(item, i) in target.media"
                    :key="item.id"
                    class="rounded-sm border border-border p-2 text-sm"
                    data-testid="target-media-item"
                    :data-block-index="i"
                    :data-media-id="item.id"
                >
                    <MediaThumbnail :asset="mediaById(item.id)" class="mb-1 w-16 rounded-sm" />
                    <div class="flex items-center justify-between gap-2">
                        <span class="min-w-0 break-all">{{ i + 1 }}. {{ name(item.id) }}</span>
                        <span v-if="editable" class="shrink-0 space-x-2">
                            <button
                                type="button"
                                class="text-foreground-secondary disabled:opacity-40"
                                :aria-label="`Subir el archivo ${i + 1} de ${row.label}`"
                                data-block-shift="-1"
                                :disabled="i === 0"
                                @click="moveOwn(i, -1)"
                                >↑</button
                            >
                            <button
                                type="button"
                                class="text-foreground-secondary disabled:opacity-40"
                                :aria-label="`Bajar el archivo ${i + 1} de ${row.label}`"
                                data-block-shift="1"
                                :disabled="i === target.media.length - 1"
                                @click="moveOwn(i, 1)"
                                >↓</button
                            >
                            <button
                                type="button"
                                class="text-danger"
                                :aria-label="`Quitar el archivo ${i + 1} de ${row.label}`"
                                @click="removeTargetMedia(target, i)"
                                >Quitar</button
                            >
                        </span>
                    </div>
                    <AttachmentResourceStatus :asset="mediaById(item.id)" :manage="!form.media.includes(item.id)" />
                    <div v-if="meta.alt && !isVideo(item.id)" class="mt-2">
                        <label
                            :for="`${idBase}-alt-${item.id}`"
                            class="block text-xs font-medium text-foreground-strong"
                            >Texto alternativo ({{ row.label }})</label
                        >
                        <textarea
                            :id="`${idBase}-alt-${item.id}`"
                            v-model="item.alt"
                            rows="2"
                            :maxlength="altMax"
                            :disabled="!editable"
                            class="field mt-1 w-full text-sm"
                            :data-testid="`target-media-alt-${item.id}`"
                        />
                        <button
                            v-if="editable"
                            type="button"
                            class="btn btn-secondary mt-1 px-3 py-1 text-sm"
                            :disabled="altUnavailable || altBusy !== null"
                            :aria-describedby="loaded && altUnavailable ? altNoteId : undefined"
                            :aria-label="`Generar texto alternativo del archivo ${i + 1} de ${row.label}`"
                            :data-testid="`target-media-alt-generate-${item.id}`"
                            @click="generateAlt(item)"
                            >{{ altBusy === item.id ? 'Generando…' : 'Generar' }}</button
                        >
                        <p
                            v-if="altErrors[item.id]"
                            class="mt-1 text-xs text-danger"
                            role="alert"
                            >{{ altErrors[item.id] }}</p
                        >
                    </div>
                    <div v-if="meta.cover && isVideo(item.id)" class="mt-2">
                        <label
                            :for="`${idBase}-cover-${item.id}`"
                            class="block text-xs font-medium text-foreground-strong"
                            >Portada del vídeo ({{ row.label }})</label
                        >
                        <select
                            :id="`${idBase}-cover-${item.id}`"
                            v-model="item.cover_id"
                            :disabled="!editable"
                            class="field mt-1 w-full text-sm"
                            :data-testid="`target-media-cover-${item.id}`"
                        >
                            <option :value="null">Sin portada propia</option>
                            <option v-for="c in covers" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                    </div>
                </li>
            </ul>
            <template v-if="editable && hasAltField && loaded">
                <AiNotConfigured
                    v-if="!enabled"
                    :id="altNoteId"
                    class="mt-2 text-xs"
                    data-testid="target-media-alt-unconfigured"
                />
                <InfoNote
                    v-else-if="!vision"
                    :id="altNoteId"
                    class="mt-2 text-xs"
                    data-testid="target-media-alt-novision"
                    >El modelo de IA configurado no admite imágenes, así que no se puede generar el texto alternativo.
                    Escríbelo a mano.</InfoNote
                >
            </template>

            <div v-if="editable" class="mt-2 flex flex-wrap items-center gap-2">
                <template v-if="addableMedia(target).length">
                    <label :for="`${idBase}-add`" class="text-xs font-medium text-foreground-strong"
                        >Añadir archivo a esta red</label
                    >
                    <select :id="`${idBase}-add`" class="field text-sm" data-testid="target-media-add" @change="onAdd">
                        <option value="">Elige un archivo</option>
                        <option v-for="m in addableMedia(target)" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                </template>
                <button
                    ref="pickerButton"
                    type="button"
                    class="btn-secondary"
                    @pointerenter="picker.prepare"
                    @focus="picker.prepare"
                    @click="picker.show"
                    >Elegir de Recursos para esta red</button
                >
                <component
                    :is="picker.component"
                    v-if="picker.open"
                    multiple
                    :brand-id="brand.id"
                    :selected-ids="target.media.map(item => item.id)"
                    :return-focus-to="pickerButton"
                    @close="picker.close"
                    @select="addFromResources"
                />
                <button
                    type="button"
                    class="btn btn-secondary px-3 py-1 text-sm"
                    data-testid="target-media-reset"
                    @click="resetMedia(target)"
                    >Volver a la media común</button
                >
            </div>
        </template>
    </section>
</template>
