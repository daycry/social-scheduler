<script setup>
import { computed } from 'vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import { createDateFormatter } from '@/lib/format';
import { useDesignActions } from '@/Studio/composables/useDesignActions';
import { useDesignThumbnails } from '@/Studio/composables/useDesignThumbnails';
import DesignCard from './DesignCard.vue';
import DialogShell from '@/Components/DialogShell.vue';
import TemplateInstanceDialog from './TemplateInstanceDialog.vue';

const props = defineProps({
    designs: { type: Array, required: true },
    folders: { type: Array, required: true },
    timezone: { type: String, default: undefined },
    archived: Boolean,
});
/** La página muestra el error junto a sus propios avisos; con un diálogo abierto se ve dentro de él. */
const error = defineModel('error', { type: String, required: true });
const busy = defineModel('busy', { type: Boolean, required: true });

const {
    instanceOpen, instanceTemplate, moving, moveOpen, moveTarget,
    archive, releaseTemplate, restore, removeForever, duplicate, requestApproval, useTemplate, instantiateTemplate, askMove, moveDesign,
} = useDesignActions({ error, busy });
useDesignThumbnails(() => props.designs);

const date = computed(() => createDateFormatter(props.timezone, { day: 'numeric', month: 'short' }));
defineExpose({ dialogOpen: computed(() => moveOpen.value || instanceOpen.value) });
</script>

<template>
    <div class="grid grid-cols-1 gap-5 min-[440px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        <DesignCard
            v-for="design in designs"
            :key="design.id"
            :design="design"
            :date="date(design.updated_at)"
            :archived="archived"
            :busy="busy"
            @use="useTemplate(design)"
            @duplicate="duplicate(design)"
            @approval="requestApproval(design)"
            @move="askMove(design)"
            @release="releaseTemplate(design)"
            @archive="archive(design)"
            @restore="restore(design)"
            @remove="removeForever(design)"
        />
        <DialogShell :open="moveOpen" title="Mover a carpeta" @close="moveOpen = false">
            <form class="space-y-4" @submit.prevent="moveDesign">
                <label class="block text-sm font-medium" for="studio-move-target"
                    >Carpeta de «{{ moving?.name }}»</label
                >
                <select id="studio-move-target" v-model="moveTarget" class="field" data-testid="move-target">
                    <option value="">Sin carpeta</option>
                    <option v-for="folder in folders" :key="folder.id" :value="folder.id">{{ folder.name }}</option>
                </select>
                <FlashBanner :error="error" />
                <button type="submit" class="btn-primary" :disabled="busy" data-testid="move-confirm">Mover</button>
            </form>
        </DialogShell>
        <TemplateInstanceDialog
            v-model="instanceOpen"
            :template="instanceTemplate"
            :busy="busy"
            :error="error"
            @create="instantiateTemplate"
        />
    </div>
</template>
