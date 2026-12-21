<script setup>
import BaseDialog from '@/Components/BaseDialog.vue';
import { serverFailure } from '@/Composables/serverErrors';

const close = () => { serverFailure.value = null; };
const reload = () => window.location.reload();
</script>

<template>
    <BaseDialog
        v-if="serverFailure"
        open
        role="alertdialog"
        aria-labelledby="server-failure-title"
        aria-describedby="server-failure-message"
        class="dialog-panel m-auto max-w-md p-5 backdrop:bg-overlay-strong/50"
        data-testid="server-failure"
        @close="close"
    >
        <h2
            id="server-failure-title"
            class="text-lg font-semibold text-foreground-strong"
            >{{ serverFailure.title }}</h2
        >
        <p id="server-failure-message" class="mt-2 text-sm text-foreground-secondary">{{ serverFailure.message }}</p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button v-if="serverFailure.reload" type="button" class="btn-primary" @click="reload"
                >Recargar la página</button
            >
            <button data-dialog-initial-focus type="button" class="btn-secondary" @click="close">Cerrar</button>
        </div>
    </BaseDialog>
</template>
