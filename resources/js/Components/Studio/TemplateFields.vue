<script setup>
import { computed } from 'vue';

const props = defineProps({ names: { type: Array, required: true }, title: { type: String, required: true } });
const values = defineModel({ type: Object, required: true });

const empty = computed(() => props.names.filter((name) => !values.value[name]));
</script>

<template>
    <div v-if="names.length" class="space-y-4 rounded-xl border border-accent-marker bg-accent-soft/60 p-4">
        <div>
            <h3 class="text-sm font-semibold text-accent-strong">{{ title }}</h3>
            <p class="mt-1 text-xs leading-relaxed text-accent-strong" role="status">{{
                empty.length === 0
                    ? 'Todos los campos tienen contenido.'
                    : empty.length === 1
                      ? 'Queda 1 campo sin rellenar. Su texto quedará en blanco en el diseño.'
                      : `Quedan ${empty.length} campos sin rellenar. Su texto quedará en blanco en el diseño.`
            }}</p>
        </div>
        <label v-for="name in names" :key="name" class="block wrap-break-word text-sm font-medium">
            <span class="flex flex-wrap items-baseline justify-between gap-2"
                ><span>Campo {{ name }}</span
                ><span v-if="empty.includes(name)" class="text-xs font-normal text-warning-ink"
                    >Sin rellenar</span
                ></span
            >
            <textarea
                v-model="values[name]"
                :aria-label="`Campo ${name}`"
                class="field mt-1 min-w-0 font-normal"
                rows="2"
                maxlength="10000"
            />
        </label>
    </div>
</template>
