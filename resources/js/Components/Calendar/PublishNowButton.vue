<script setup>
/** Publicar ahora desde el calendario, o el aviso de que ya se está enviando. */
defineProps({
    name: { type: String, required: true },
    sending: Boolean,
    // Texto pequeño y en su propia línea, para las tarjetas.
    small: Boolean,
});
defineEmits(['publish']);
</script>

<template>
    <span
        v-if="sending"
        role="status"
        class="font-medium text-accent-strong"
        :class="small ? 'block text-[11px]' : 'text-xs'"
        >Enviando…</span
    >
    <button
        v-else
        type="button"
        class="link"
        :class="{ 'text-[11px]': small }"
        :aria-label="`Publicar ahora ${name}`"
        @click="$emit('publish', $event)"
        >Publicar ahora</button
    >
</template>
