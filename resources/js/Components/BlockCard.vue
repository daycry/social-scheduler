<script setup>
import FormField from '@/Components/FormField.vue';

/**
 * Marco de un bloque en los editores de Sitios y de SmartLinks: tipo, subir, bajar y quitar, con el error del bloque debajo.
 * `header` añade controles a la cabecera y el contenido por defecto son los campos del bloque. `focusEditedBlock` localiza el
 * bloque y sus flechas por `data-block-index` y `data-block-shift`.
 */
defineProps({
    index: { type: Number, required: true },
    total: { type: Number, required: true },
    type: { type: String, required: true },
    error: { type: String, default: '' },
});
defineEmits(['move', 'remove']);
</script>

<template>
    <FormField :error="error" v-slot="{ group }">
        <div
            v-bind="group"
            :data-block-index="index"
            role="group"
            :aria-label="`Bloque ${index + 1}`"
            class="rounded-sm border border-border p-3"
            data-testid="block"
        >
            <div class="flex flex-wrap items-center gap-2">
                <span class="rounded-sm bg-surface-hover px-2 py-0.5 text-xs" data-testid="block-type">{{ type }}</span>
                <slot name="header"><span class="flex-1"></span></slot>
                <button
                    type="button"
                    class="btn btn-secondary"
                    data-block-shift="-1"
                    :disabled="index === 0"
                    :aria-label="`Subir bloque ${index + 1}`"
                    @click="$emit('move', -1)"
                    >↑</button
                >
                <button
                    type="button"
                    class="btn btn-secondary"
                    data-block-shift="1"
                    :disabled="index === total - 1"
                    :aria-label="`Bajar bloque ${index + 1}`"
                    @click="$emit('move', 1)"
                    >↓</button
                >
                <button
                    type="button"
                    class="text-xs font-medium text-danger underline"
                    :aria-label="`Quitar bloque ${index + 1}`"
                    @click="$emit('remove')"
                    >Quitar</button
                >
            </div>
            <slot />
        </div>
    </FormField>
</template>
