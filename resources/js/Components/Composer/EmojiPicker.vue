<script setup>
import { computed, ref, watch } from 'vue';
import PopoverPanel from '@/Components/PopoverPanel.vue';
import { EMOJI_CATEGORIES, searchEmojis } from '@/Components/Composer/emojiData';

/**
 * Selector de emoji propio: lista curada por categorías con buscador. Se abre desde un botón de la barra del editor
 * (`open` + `@close`), al que vuelve el foco al cerrarse (`trigger`).
 * Los emojis son texto plano (se insertan con `@pick`); nada se pinta como HTML.
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    trigger: { type: Object, default: null },
});
const emit = defineEmits(['pick', 'close']);

const query = ref('');
const category = ref(EMOJI_CATEGORIES[0].id);

const results = computed(() => (query.value.trim() ? searchEmojis(query.value) : null));
const current = computed(() => EMOJI_CATEGORIES.find((c) => c.id === category.value) ?? EMOJI_CATEGORIES[0]);
const visible = computed(() => results.value ?? current.value.items.map(([char, name]) => ({ char, name })));

watch(() => props.open, (isOpen) => {
    if (isOpen) query.value = '';
});

const pick = (char) => {
    emit('pick', char);
    emit('close');
};
</script>

<template>
    <PopoverPanel
        :open="open"
        :trigger="trigger"
        label="Selector de emoji"
        class="inset-x-0 top-full sm:inset-x-auto sm:left-0 sm:w-88 sm:max-w-[calc(100vw-1.5rem)]"
        data-testid="emoji-picker"
        @close="emit('close')"
    >
        <label class="block text-xs font-medium text-foreground-muted" for="emoji-search">Buscar emoji</label>
        <input
            id="emoji-search"
            v-model="query"
            type="search"
            autocomplete="off"
            @keydown.enter.prevent
            class="field mt-1"
            placeholder="Por ejemplo: fuego, tarta, gracias"
        />

        <div v-if="!results" class="mt-2 flex flex-wrap gap-1" role="group" aria-label="Categorías de emoji">
            <button
                v-for="c in EMOJI_CATEGORIES"
                :key="c.id"
                type="button"
                :aria-pressed="category === c.id"
                :aria-label="c.label"
                :title="c.label"
                class="rounded-sm px-2 py-1 text-lg leading-none focus:outline-hidden focus-visible:ring-2 focus-visible:ring-focus"
                :class="category === c.id ? 'bg-accent-marker' : 'hover:bg-surface-hover'"
                @click="category = c.id"
                ><span aria-hidden="true">{{ c.icon }}</span></button
            >
        </div>
        <p v-if="!results" class="mt-2 text-xs font-medium text-foreground-muted">{{ current.label }}</p>

        <ul class="mt-1 grid max-h-48 grid-cols-7 gap-0.5 overflow-y-auto" aria-label="Emojis">
            <li v-for="e in visible" :key="e.char + e.name">
                <button
                    type="button"
                    :aria-label="e.name"
                    :title="e.name"
                    class="flex h-9 w-9 items-center justify-center rounded-sm text-xl leading-none hover:bg-surface-hover focus:outline-hidden focus-visible:ring-2 focus-visible:ring-focus"
                    @click="pick(e.char)"
                    ><span aria-hidden="true">{{ e.char }}</span></button
                >
            </li>
        </ul>
        <p v-if="results && !results.length" class="mt-2 text-sm text-foreground-muted" role="status"
            >No hay emojis con ese nombre.</p
        >

        <p class="mt-2 border-t border-border-subtle pt-2 text-xs text-foreground-muted">
            Para ver todos los emojis, en Windows pulsa
            <kbd class="rounded-sm border border-control-border px-1">Win</kbd> +
            <kbd class="rounded-sm border border-control-border px-1">.</kbd>
        </p>
    </PopoverPanel>
</template>
