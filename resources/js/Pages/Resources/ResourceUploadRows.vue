<script setup>
import { computed, ref } from 'vue';
import { count } from '@/lib/media';

const props = defineProps({ rows: Array, folderName: Function, queue: Object });
const labels = {
    pendiente: 'En espera', subiendo: 'Subiendo', vinculando: 'Añadiendo a la carpeta', listo: 'Listo', error: 'Error', cancelado: 'Cancelado',
};
const folded = ref(false);
const total = (state) => props.rows.filter((row) => row.state === state).length;
const done = computed(() => total('listo'));
const failed = computed(() => total('error'));
const finished = computed(() => done.value + total('cancelado'));
const running = computed(() => props.rows.length - finished.value - failed.value);
</script>
<template>
    <section v-if="rows.length" class="card p-3 text-sm" aria-label="Estado de las subidas">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <p role="status" class="min-w-0 flex-1 font-medium"
                >{{ done }} de
                {{ count(rows.length, 'archivo subido', 'archivos subidos')
                }}<span v-if="failed" class="text-danger"> · {{ failed }} con error</span></p
            >
            <button type="button" class="link" :aria-expanded="!folded" @click="folded = !folded">{{
                folded ? 'Ver lista' : 'Ocultar lista'
            }}</button>
            <button v-if="failed > 1" type="button" class="link" @click="queue.retryFailed()"
                >Reintentar fallidos</button
            >
            <button v-if="finished" type="button" class="link" @click="queue.clearFinished()">{{
                running || failed ? 'Limpiar terminados' : 'Cerrar'
            }}</button>
        </div>
        <ul v-if="!folded" aria-label="Subidas" class="mt-2 max-h-60 divide-y divide-control-border overflow-y-auto">
            <li v-for="(row, i) in rows" :key="i" class="flex flex-wrap items-center gap-2 py-2">
                <span class="min-w-0 flex-1 wrap-break-word"
                    >{{ row.file.name }} · {{ folderName(row.destination) }}</span
                >
                <span>{{ labels[row.state] }}</span>
                <progress
                    v-if="row.state === 'subiendo'"
                    :aria-label="'Progreso de ' + row.file.name"
                    :value="row.progress"
                    max="100"
                    class="max-w-20"
                />
                <button
                    v-if="['pendiente', 'subiendo'].includes(row.state) || row.resume"
                    type="button"
                    class="link"
                    @click="queue.cancel(row)"
                    >Cancelar</button
                >
                <button
                    v-if="['error', 'cancelado'].includes(row.state)"
                    type="button"
                    class="link"
                    @click="queue.retry(row)"
                    >Reintentar</button
                >
                <span v-if="row.error" class="w-full wrap-break-word text-danger">{{ row.error }}</span>
            </li>
        </ul>
    </section>
</template>
