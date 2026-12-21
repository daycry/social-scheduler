<script setup>
import { STUDIO_RESIZE_MODES } from '@/Studio/resize-modes';

const mode = defineModel({ type: String, required: true });
</script>

<template>
    <div>
        <label class="block text-sm font-medium"
            >Adaptación del contenido<select v-model="mode" aria-label="Adaptación del contenido" class="field mt-1">
                <option v-for="option in STUDIO_RESIZE_MODES" :key="option.value" :value="option.value">{{
                    option.label
                }}</option>
            </select></label
        >
        <p class="mt-2 text-xs leading-relaxed text-foreground-subtle">{{
            STUDIO_RESIZE_MODES.find(({ value }) => value === mode).help
        }}</p>
    </div>
</template>
