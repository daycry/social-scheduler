<script setup>
import { computed, ref } from 'vue';
import presets from '@/Studio/format-presets.json';

const width = defineModel('width', { required: true });
const height = defineModel('height', { required: true });
const preferredKey = ref('');

const selectedKey = computed(() => {
    const matches = presets.filter(preset => preset.w === width.value && preset.h === height.value);
    return matches.find(preset => preset.key === preferredKey.value)?.key ?? matches[0]?.key ?? '';
});

function selectPreset(key) {
    const preset = presets.find(preset => preset.key === key);
    if (!preset) return;
    preferredKey.value = preset.key;
    width.value = preset.w;
    height.value = preset.h;
}
</script>

<template>
    <label class="block space-y-1">
        <span class="block">Formato</span>
        <select :value="selectedKey" class="field" @change="selectPreset($event.target.value)">
            <option value="" disabled>Personalizado</option>
            <option v-for="preset in presets" :key="preset.key" :value="preset.key">
                {{ preset.label }} · {{ preset.w }} × {{ preset.h }} px
            </option>
        </select>
    </label>
</template>
