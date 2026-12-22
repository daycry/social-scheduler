<script setup>
import DialogShell from '@/Components/DialogShell.vue';
import { serverFailure } from '@/Composables/serverErrors';

const close = () => { serverFailure.value = null; };
const reload = () => window.location.reload();
</script>

<template>
    <DialogShell
        v-if="serverFailure"
        open
        role="alertdialog"
        :title="serverFailure.title"
        size="sm"
        aria-describedby="server-failure-message"
        data-testid="server-failure"
        @close="close"
    >
        <p id="server-failure-message" class="text-sm text-foreground-secondary">{{ serverFailure.message }}</p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button v-if="serverFailure.reload" type="button" class="btn-primary" @click="reload"
                >Recargar la página</button
            >
            <button data-dialog-initial-focus type="button" class="btn-secondary" @click="close">Cerrar</button>
        </div>
    </DialogShell>
</template>
