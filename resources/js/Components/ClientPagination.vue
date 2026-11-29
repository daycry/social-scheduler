<script setup>
const props = defineProps({
    page: { type: Number, required: true },
    lastPage: { type: Number, required: true },
    label: { type: String, required: true },
    busy: Boolean,
});

const emit = defineEmits(['change']);

/** @param {number} page */
function turn(page) {
    if (!props.busy && page >= 1 && page <= props.lastPage) emit('change', page);
}
</script>

<template>
    <nav :aria-label="label" class="flex flex-wrap items-center justify-between gap-2 text-xs">
        <button
            type="button"
            class="btn-secondary text-xs aria-disabled:cursor-default aria-disabled:opacity-50"
            :aria-disabled="busy || page <= 1"
            @click="turn(page - 1)"
        >
            Anterior
        </button>
        <span role="status">Página {{ page }} de {{ lastPage }}<slot /></span>
        <button
            type="button"
            class="btn-secondary text-xs aria-disabled:cursor-default aria-disabled:opacity-50"
            :aria-disabled="busy || page >= lastPage"
            @click="turn(page + 1)"
        >
            Siguiente
        </button>
    </nav>
</template>
