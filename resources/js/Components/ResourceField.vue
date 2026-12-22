<script setup>
import { nextTick, ref } from 'vue';
import FormField from '@/Components/FormField.vue';
import MediaThumbnail from '@/Components/MediaThumbnail.vue';
import ResourcePickerButton from '@/Components/ResourcePickerButton.vue';

/** Campo de formulario con un archivo de Recursos: miniatura y nombre del elegido, y botones para cambiarlo o quitarlo. */
defineProps({
    /** Nombre accesible del campo; distinto para cada uno de la página. */
    label: { type: String, required: true },
    asset: { type: Object, default: null },
    brandId: { type: String, required: true },
    kind: String,
    error: String,
    /** Sin «Quitar» cuando el formulario ya ofrece quitar el elemento entero. */
    required: Boolean,
});
const emit = defineEmits(['select']);
const picker = ref(null);

async function clear() {
    emit('select', null);
    await nextTick();
    picker.value?.focus();
}
</script>

<template>
    <div>
        <FormField :error="error" v-slot="{ group }">
            <div v-bind="group" role="group" :aria-label="label" class="flex min-w-0 flex-wrap items-center gap-3">
                <template v-if="asset">
                    <MediaThumbnail :asset="asset" square plain class="w-14 shrink-0" />
                    <span class="min-w-0 flex-1 basis-24 wrap-break-word text-sm">{{ asset.name }}</span>
                </template>
                <div class="flex flex-wrap items-center gap-3">
                    <ResourcePickerButton
                        ref="picker"
                        :brand-id="brandId"
                        :kind="kind"
                        :selected-ids="asset ? [asset.id] : []"
                        @select="emit('select', $event)"
                        >{{ asset ? 'Cambiar' : 'Elegir de Recursos'
                        }}<span class="sr-only">: {{ label }}</span></ResourcePickerButton
                    >
                    <button
                        v-if="asset && !required"
                        type="button"
                        class="text-xs font-medium text-danger underline"
                        @click="clear"
                        >Quitar<span class="sr-only">: {{ label }}</span></button
                    >
                </div>
            </div>
        </FormField>
    </div>
</template>
