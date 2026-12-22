<script setup>
import { ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import EmptyState from '@/Components/EmptyState.vue';
import { useConfirm } from '@/Composables/useConfirm';

/**
 * Selector de marca de una pantalla de la cuenta con lista propia por marca: abre la misma ruta con la marca elegida y, si hay
 * cambios sin guardar (`dirty`), pide confirmación antes. Sin marcas, invita a crear la primera.
 */
const props = defineProps({
    id: { type: String, required: true },
    brands: { type: /** @type {import('vue').PropType<import('@/types/shell').BrandRef[]>} */ (Array), required: true },
    current: { type: /** @type {import('vue').PropType<string | null>} */ (String), default: null },
    routeName: { type: /** @type {import('vue').PropType<'goals.index' | 'webhooks.index'>} */ (String), required: true },
    emptyDescription: { type: String, required: true },
    dirty: Boolean,
    disabled: Boolean,
});
/** Avisa de que se está cargando la otra marca, para que la pantalla bloquee sus acciones. */
const navigating = defineModel('navigating', { type: Boolean, default: false });
const ask = useConfirm();
const selected = ref(props.current);
watch(() => props.current, (id) => { selected.value = id; });

async function change() {
    if (props.disabled || selected.value === props.current) return;
    if (props.dirty && !(await ask('¿Descartar los cambios pendientes y cambiar de marca?'))) {
        selected.value = props.current;
        return;
    }
    router.get(
        route(props.routeName),
        { brand_id: selected.value },
        {
            preserveState: false,
            onStart: () => { navigating.value = true; },
            onFinish: () => { navigating.value = false; },
        },
    );
}
</script>

<template>
    <EmptyState v-if="!brands.length" title="Aún no tienes marcas" :description="emptyDescription">
        <Link :href="route('brands.create')" class="btn-primary">Crear marca</Link>
    </EmptyState>
    <div v-else class="max-w-md space-y-1">
        <label :for="id" class="block text-sm font-medium text-foreground">Marca</label>
        <select :id="id" v-model="selected" class="field w-full" :disabled="disabled" @change="change">
            <option v-for="option in brands" :key="option.id" :value="option.id">{{ option.name }}</option>
        </select>
    </div>
</template>
