<script setup>
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import PopoverPanel from '@/Components/PopoverPanel.vue';
import { useComposerContext } from '@/Composables/useComposer';

/**
 * Menú «Textos guardados» (C-01a) de la barra del editor: los de la marca más los de «Todas las marcas». Al elegir uno se inserta en
 * el cursor del campo activo (`insertIntoActive`); si ningún campo ha tenido el foco aún, cae al editor visible (`@insert`).
 */
const emit = defineEmits(['insert']);
const { savedTexts, insertIntoActive } = useComposerContext();

const open = ref(false);
const button = ref(null);

const KIND_LABEL = { fragmento: 'Fragmento', hashtags: 'Hashtags' };

const close = () => {
    open.value = false;
};
const pick = (t) => {
    if (!insertIntoActive(t.body)) emit('insert', t.body);
    close();
};
</script>

<template>
    <div class="sm:relative">
        <button
            ref="button"
            type="button"
            class="btn btn-secondary"
            aria-haspopup="dialog"
            :aria-expanded="open"
            data-testid="saved-texts-open"
            @click="open = !open"
            ><span aria-hidden="true">📝 </span>Textos guardados</button
        >

        <PopoverPanel
            :open="open"
            :trigger="button"
            label="Textos guardados"
            class="inset-x-0 top-full sm:inset-x-auto sm:left-0 sm:w-88 sm:max-w-[calc(100vw-1.5rem)]"
            data-testid="saved-texts-menu"
            @close="close"
        >
            <p v-if="savedTexts.length === 0" class="text-sm text-foreground-muted"
                >Aún no tienes textos guardados para esta marca.</p
            >
            <ul v-else class="max-h-60 divide-y divide-border-subtle overflow-y-auto" aria-label="Textos">
                <li v-for="t in savedTexts" :key="t.id">
                    <button
                        type="button"
                        class="block w-full rounded-sm px-2 py-2 text-start hover:bg-surface-hover focus:outline-hidden focus-visible:ring-2 focus-visible:ring-focus"
                        data-testid="saved-text-option"
                        @click="pick(t)"
                    >
                        <span class="block text-sm font-medium text-foreground-strong">{{ t.title }}</span>
                        <span class="block truncate text-xs text-foreground-muted"
                            >{{ KIND_LABEL[t.kind] ?? t.kind }} · {{ t.brand ?? 'Todas las marcas' }}</span
                        >
                    </button>
                </li>
            </ul>
            <p class="mt-2 border-t border-border-subtle pt-2 text-xs text-foreground-muted">
                <Link :href="route('saved-texts.index')" class="font-medium text-accent-strong underline"
                    >Gestionar textos guardados</Link
                >
            </p>
        </PopoverPanel>
    </div>
</template>
