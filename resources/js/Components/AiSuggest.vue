<script setup>
import { countChars } from '@/Composables/textLength';
import { useAiStatus } from '@/Composables/useAiStatus';
import { HttpError } from '@/lib/http';
import { ref } from 'vue';

const props = defineProps({
    brandId: { type: String, default: null },
    network: { type: String, default: null },
    text: { type: String, default: '' },
});
const emit = defineEmits(['use']);

const goals = [
    { value: 'hook', label: 'Mejor comienzo' },
    { value: 'shorter', label: 'Más corto' },
    { value: 'clearer', label: 'Más claro' },
    { value: 'warmer', label: 'Más cercano' },
];

const trigger = ref(null);
const { enabled, remaining, call } = useAiStatus();
const open = ref(false);
const brief = ref('');
const pending = ref('');
const error = ref('');
const suggestions = ref([]);

const request = async (goal = null) => {
    error.value = '';
    suggestions.value = [];
    pending.value = goal ? 'Retocando…' : 'Generando…';
    const input = goal ? { text: props.text, goal } : { brief: brief.value };
    try {
        const data = await call(
            goal ? 'ai.refine' : 'ai.suggest',
            { ...input, brand_id: props.brandId, network: props.network },
            { errorMessage: (data) => data?.message ?? 'No se pudo generar el texto.' },
        );
        suggestions.value = data.suggestions;
    } catch (failure) {
        error.value = failure instanceof HttpError ? failure.message : 'No se pudo contactar con el asistente.';
    } finally {
        pending.value = '';
    }
};

const closePanel = () => {
    open.value = false;
    trigger.value?.focus();
};

const use = (suggestion) => {
    emit('use', suggestion);
    brief.value = '';
    suggestions.value = [];
    closePanel();
};
</script>

<template>
    <div v-if="enabled" class="space-y-2" data-testid="ai-suggest">
        <button ref="trigger" type="button" class="btn btn-secondary" :aria-expanded="open" @click="open = !open"
            >Sugerir texto</button
        >
        <div v-if="open" class="card flex flex-col gap-3 p-3 text-sm" @keydown.esc.stop="closePanel">
            <label class="block">
                <span class="block text-xs font-medium text-foreground-subtle"
                    >¿De qué trata la publicación? (no incluyas datos personales)</span
                >
                <textarea v-model="brief" rows="2" maxlength="500" class="field"></textarea>
            </label>
            <p v-if="brandId" class="text-xs text-foreground-subtle">
                La IA usa la voz y la guía de estilo guardadas en la ficha de esta marca.
            </p>
            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    class="btn btn-primary"
                    :disabled="!!pending || !brief.trim()"
                    @click="request()"
                    >{{ pending === 'Generando…' ? pending : 'Generar' }}</button
                >
                <span class="text-xs text-foreground-subtle">Te quedan {{ remaining }} hoy</span>
            </div>
            <fieldset v-if="text.trim()" class="space-y-2" :disabled="!!pending">
                <legend class="text-sm font-medium text-foreground">Retocar el texto actual</legend>
                <p class="text-xs text-foreground-subtle">
                    Se envían a Anthropic el texto sin correos, teléfonos ni enlaces, el nombre de la marca y la red.
                    También se envían la voz y la guía de estilo de la marca cuando existen.
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="goal in goals"
                        :key="goal.value"
                        type="button"
                        class="btn btn-secondary"
                        @click="request(goal.value)"
                        >{{ goal.label }}</button
                    >
                </div>
            </fieldset>
            <p v-if="error" class="text-sm text-danger" role="alert">{{ error }}</p>
            <p class="sr-only" aria-live="polite">
                {{ pending || (suggestions.length === 1 ? 'Una propuesta disponible.' : suggestions.length > 1 ? 'Hay ' + suggestions.length + ' propuestas disponibles.' : '') }}
            </p>
            <ul v-if="suggestions.length" role="list" class="space-y-2">
                <li v-for="(suggestion, index) in suggestions" :key="index" class="space-y-2 rounded-lg bg-canvas p-3">
                    <p
                        class="whitespace-pre-line wrap-break-word text-foreground"
                        data-testid="ai-proposal-text"
                        >{{ suggestion }}</p
                    >
                    <p class="text-xs text-foreground-subtle">{{ countChars(suggestion) }} caracteres</p>
                    <button
                        type="button"
                        class="btn btn-secondary"
                        :aria-label="'Usar este texto, propuesta ' + (index + 1)"
                        @click="use(suggestion)"
                        >Usar este texto</button
                    >
                </li>
            </ul>
        </div>
    </div>
</template>
