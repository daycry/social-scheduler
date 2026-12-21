<script setup>
import { computed, ref } from 'vue';
import MediaLibraryPicker from '@/Components/Composer/MediaLibraryPicker.vue';
import FormField from '@/Components/FormField.vue';

/** Celda de una fila que se corrige a mano. Si rellena una imagen, el archivo también se elige de Recursos. */
const value = defineModel({ type: String, required: true });
const props = defineProps({
    label: { type: String, required: true },
    context: { type: String, required: true }, // «fila 3»: distingue el control de los de las demás filas
    image: Boolean,
    brandId: { type: String, required: true },
    images: { type: Object, default: () => ({}) }, // nombres de los archivos elegidos, por UUID
    error: { type: String, default: '' },
});
const emit = defineEmits(['picked']);
const picking = ref(false);
const opener = ref(null);
const shown = computed({
    get: () => props.images[value.value] ?? value.value,
    set: (text) => (value.value = text),
});

const choose = (asset) => {
    picking.value = false;
    emit('picked', asset);
    value.value = asset.id;
};
</script>

<template>
    <div class="min-w-0">
        <FormField :error="error" error-class="mt-1" v-slot="{ control }">
            <label :for="control.id" class="block text-sm font-medium text-foreground"
                >{{ label }}<span class="sr-only">, {{ context }}</span></label
            >
            <div class="mt-1 flex flex-wrap gap-2">
                <input
                    v-if="image"
                    v-bind="control"
                    v-model="shown"
                    type="text"
                    maxlength="255"
                    class="field min-w-0 flex-1 basis-40"
                    placeholder="Nombre del archivo en Recursos"
                />
                <textarea
                    v-else
                    v-bind="control"
                    v-model="value"
                    :rows="value.includes('\n') || value.length > 80 ? 3 : 1"
                    maxlength="10000"
                    class="field min-w-0 flex-1"
                />
                <button
                    v-if="image"
                    ref="opener"
                    type="button"
                    class="btn-secondary"
                    :aria-label="`Elegir imagen para «${label}», ${context}`"
                    @click="picking = true"
                    >Elegir imagen</button
                >
            </div>
        </FormField>
        <MediaLibraryPicker
            v-if="picking"
            :brand-id="brandId"
            scope="studio"
            kind="image"
            :return-focus-to="opener"
            empty-message="Esta carpeta no contiene imágenes."
            @close="picking = false"
            @select="choose"
        />
    </div>
</template>
