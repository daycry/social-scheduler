<script setup>
import { createDateFormatter } from '@/lib/format';

/** Descarga de una exportación: el enlace y hasta cuándo se ofrece, o el motivo por el que ya no está. El texto del enlace va en el contenido. */
defineProps({ job: { type: Object, required: true }, compact: Boolean });
const day = createDateFormatter(null, { dateStyle: 'medium' });
</script>

<template>
    <div v-if="job.download_url" class="flex flex-wrap items-center gap-2">
        <a :href="job.download_url" class="btn-secondary" :class="{ 'text-xs': compact }" download
            ><slot>Descargar</slot></a
        >
        <span v-if="job.download_expires_at" class="text-xs text-foreground-secondary"
            >Disponible hasta el {{ day(job.download_expires_at) }}</span
        >
    </div>
    <p v-else-if="job.download_notice" class="w-full text-xs leading-relaxed text-foreground-secondary">{{
        job.download_notice
    }}</p>
</template>
