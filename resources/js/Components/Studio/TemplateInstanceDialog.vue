<script setup>
import { computed, ref, watch } from 'vue';
import FormatPresetSelect from './FormatPresetSelect.vue';
import ResizeModeSelect from './ResizeModeSelect.vue';
import StudioDialog from './StudioDialog.vue';
import TemplateFields from './TemplateFields.vue';

const props = defineProps({ modelValue: Boolean, template: Object, busy: Boolean, error: String });
const emit = defineEmits(['update:modelValue', 'create']);
const name = ref('');
const fields = ref({});
const applyKit = ref(false);
const width = ref(0);
const height = ref(0);
const mode = ref('contain');
const resized = computed(() => width.value !== props.template?.document.width || height.value !== props.template?.document.height);
watch(() => [props.modelValue, props.template?.id], () => {
    if (!props.modelValue || !props.template) return;
    name.value = `${props.template.name.slice(0, 240)} — copia`;
    fields.value = Object.fromEntries((props.template.template_fields ?? []).map(key => [key, '']));
    applyKit.value = false;
    width.value = props.template.document.width;
    height.value = props.template.document.height;
    mode.value = 'contain';
}, { immediate: true });
function create() {
    if (props.busy) return;
    emit('create', { revision: props.template.revision, name: name.value.trim(), fields: { ...fields.value }, apply_brand_kit: applyKit.value, ...(resized.value && { width: width.value, height: height.value, mode: mode.value }) });
}
</script>

<template>
    <StudioDialog
        :model-value="modelValue"
        title="Usar plantilla"
        @update:model-value="value => { if (!busy) emit('update:modelValue', value); }"
    >
        <form class="space-y-5" @submit.prevent="create">
            <p class="text-sm leading-relaxed text-foreground-subtle"
                >Crea un diseño independiente a partir de
                <strong class="break-words font-medium text-foreground-secondary">{{ template?.name }}</strong>. La
                plantilla conserva su contenido.</p
            >
            <fieldset class="min-w-0 space-y-5" :disabled="busy">
                <label class="block text-sm font-medium"
                    >Nombre del nuevo diseño<input
                        v-model="name"
                        class="field mt-1 min-w-0"
                        maxlength="255"
                        required
                        autofocus
                /></label>
                <TemplateFields
                    v-model="fields"
                    :names="template?.template_fields ?? []"
                    title="Contenido de la plantilla"
                />
                <p
                    v-if="template?.unrecognized_fields?.length"
                    class="break-words rounded-xl bg-warning-soft p-3 text-sm text-warning-ink"
                    >Estas llaves no son campos y saldrán tal cual: {{ template.unrecognized_fields.join(', ') }}.
                    Corrígelas en «Editar plantilla».</p
                >
                <FormatPresetSelect v-model:width="width" v-model:height="height" class="text-sm font-medium" />
                <ResizeModeSelect v-if="resized" v-model="mode" />
                <label class="flex items-start gap-3 text-sm"
                    ><input
                        v-model="applyKit"
                        type="checkbox"
                        class="mt-0.5"
                        aria-label="Aplicar identidad de marca"
                    /><span
                        >Aplicar identidad de marca<span
                            class="mt-1 block text-xs leading-relaxed text-foreground-subtle"
                            >Actualiza los colores, las tipografías y los logotipos vinculados al kit de esta
                            marca.</span
                        ></span
                    ></label
                >
            </fieldset>
            <p v-if="error" role="alert" class="rounded-xl bg-danger-soft p-3 text-sm text-danger-ink">{{ error }}</p>
            <div class="flex flex-wrap justify-end gap-2 border-t border-border-subtle pt-4"
                ><button type="button" class="btn-secondary" :disabled="busy" @click="emit('update:modelValue', false)"
                    >Cancelar</button
                ><button
                    type="submit"
                    class="btn-primary"
                    :disabled="busy || !name.trim()"
                    >{{ busy ? 'Creando…' : 'Crear diseño' }}</button
                ></div
            >
        </form>
    </StudioDialog>
</template>
