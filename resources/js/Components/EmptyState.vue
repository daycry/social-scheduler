<script setup>
defineProps({
    title: { type: String, required: true },
    description: { type: String, default: null },
    compact: Boolean,
});
</script>

<template>
    <div class="card flex flex-col items-center text-center" :class="compact ? 'px-3 py-5' : 'px-6 py-12'">
        <div v-if="$slots.icon" class="mb-4 text-accent"><slot name="icon" /></div>
        <h2 class="text-lg font-semibold text-foreground-strong">{{ title }}</h2>
        <p v-if="description" class="mt-1 max-w-md text-sm text-foreground-muted">{{ description }}</p>
        <div v-if="$slots.default" class="mt-5 flex flex-wrap justify-center gap-3"><slot /></div>
    </div>
</template>
