<script setup>
import DialogShell from '@/Components/DialogShell.vue';
import { inject } from 'vue';
import { confirmKey } from '@/Composables/useConfirm';

const state = inject(confirmKey);
if (!state) throw new Error('Falta el diálogo de confirmación de la aplicación.');
const { pending } = state;
</script>

<template>
    <DialogShell
        v-if="pending"
        :key="pending.id"
        open
        role="alertdialog"
        :title="pending.title"
        size="sm"
        aria-describedby="confirm-message"
        data-testid="confirm-dialog"
        @close="pending.cancel"
    >
        <p id="confirm-message" class="wrap-break-word text-sm text-foreground-secondary">{{ pending.message }}</p>
        <div class="mt-4 flex flex-wrap justify-end gap-2">
            <button
                data-dialog-initial-focus
                type="button"
                class="btn-secondary"
                @click="pending.cancel"
                >{{ pending.cancelLabel }}</button
            >
            <button type="button" class="btn-danger" @click="pending.accept">{{ pending.confirmLabel }}</button>
        </div>
    </DialogShell>
</template>
