<script setup>
defineProps({ rows: Array, folderName: Function, queue: Object });
</script>
<template>
    <ul v-if="rows.length" aria-label="Subidas" class="card divide-y divide-control-border p-3">
        <li v-for="(row, i) in rows" :key="i" class="flex flex-wrap items-center gap-2 py-2 text-sm"
            ><span class="min-w-0 flex-1 break-all">{{ row.file.name }} · {{ folderName(row.destination) }}</span
            ><span>{{ row.state }}</span>
            <progress
                v-if="row.state === 'subiendo'"
                :aria-label="'Progreso de ' + row.file.name"
                :value="row.progress"
                max="100"
                class="max-w-20"
            />
            <button
                v-if="['pendiente', 'subiendo'].includes(row.state) || row.resume"
                class="link"
                @click="queue.cancel(row)"
                >Cancelar</button
            >
            <button v-if="['error', 'cancelado'].includes(row.state)" class="link" @click="queue.retry(row)"
                >Reintentar</button
            >
            <span v-if="row.error" class="w-full break-words text-danger">{{ row.error }}</span>
        </li>
    </ul>
</template>
