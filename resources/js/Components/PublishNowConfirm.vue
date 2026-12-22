<script setup>
import DialogShell from '@/Components/DialogShell.vue';

defineProps({
    text: { type: /** @type {import('vue').PropType<string | null>} */ (String), default: '' },
    networks: { type: /** @type {import('vue').PropType<string[]>} */ (Array), required: true },
    opener: { type: /** @type {import('vue').PropType<HTMLElement | SVGElement | null>} */ (Object), default: null },
});
const emit = defineEmits(['confirm', 'cancel']);
</script>

<template>
    <DialogShell
        open
        :return-focus-to="opener"
        role="alertdialog"
        title="¿Publicar ahora?"
        size="sm"
        aria-describedby="publish-now-desc"
        data-testid="publish-now-confirm"
        @close="emit('cancel')"
    >
        <p id="publish-now-desc" class="wrap-break-word text-sm text-foreground-secondary">
            «{{ text || 'Sin texto' }}» se enviará en unos segundos a {{ [...new Set(networks)].join(', ') }}, sin
            esperar a ninguna hora programada. No se puede deshacer.
        </p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button data-dialog-initial-focus type="button" class="btn btn-secondary" @click="emit('cancel')"
                >Cancelar</button
            >
            <button type="button" class="btn btn-primary" @click="emit('confirm')">Publicar ahora</button>
        </div>
    </DialogShell>
</template>
