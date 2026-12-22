<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import Dropdown from '@/Components/Dropdown.vue';
import Icon from '@/Components/Icon.vue';

const props = defineProps({
    design: { type: Object, required: true },
    date: { type: String, required: true },
    archived: Boolean,
    busy: Boolean,
});
const emit = defineEmits(['use', 'duplicate', 'approval', 'move', 'release', 'archive', 'restore', 'remove']);

const editHref = computed(() => route('studio.designs.edit', props.design.id));
const aspectRatio = computed(() => `${props.design.width ?? 1080} / ${props.design.height ?? 1080}`);
/** Una plantilla se usa al pulsarla; un diseño se edita. */
const opener = computed(() => {
    const { name } = props.design;
    if (props.archived) return { is: 'div' };
    return props.design.is_template
        ? { is: 'button', type: 'button', disabled: props.busy, 'aria-label': `Usar plantilla ${name}`, onClick: () => emit('use') }
        : { is: Link, href: editHref.value, 'aria-label': `Editar ${name}` };
});
</script>

<template>
    <article class="group min-w-0">
        <component
            v-bind="opener"
            :is="opener.is"
            class="flex aspect-4/3 w-full items-center justify-center rounded-2xl border p-6 transition"
            :class="archived ? 'border-dashed border-control-border bg-surface-hover' : 'border-border bg-surface group-hover:border-accent-border group-hover:shadow-xs'"
        >
            <Icon v-if="archived" name="trash" class="h-8 w-8 text-foreground-subtle" />
            <img
                v-else-if="design.thumbnail_url"
                :src="design.thumbnail_url"
                alt=""
                loading="lazy"
                class="max-h-full max-w-full rounded-sm border border-border object-contain"
                :style="{ aspectRatio }"
                data-testid="design-thumbnail"
            />
            <span
                v-else
                class="flex h-full max-w-full items-center justify-center rounded-sm border border-border bg-canvas px-5 text-center text-xs font-medium leading-relaxed text-foreground-subtle"
                :style="{ aspectRatio }"
                data-testid="design-thumbnail-pending"
            >
                <span
                    >{{ design.name
                    }}<span class="mt-2 block text-[10px] font-normal"
                        >{{ design.width }} × {{ design.height }} · {{ design.page_count }}
                        {{ design.page_count === 1 ? 'página' : 'páginas' }}</span
                    ></span
                >
            </span>
        </component>
        <div class="mt-3 flex items-start gap-2">
            <div class="min-w-0 flex-1">
                <h3 class="truncate text-sm font-semibold">{{ design.name }}</h3>
                <p class="mt-1 text-xs text-foreground-subtle"
                    >{{ date }}<span v-if="design.is_template"> · Plantilla</span></p
                >
            </div>
            <Dropdown align="right" width="48">
                <template #trigger="{ open }">
                    <button
                        type="button"
                        class="flex size-11 items-center justify-center rounded-lg hover:bg-surface-hover sm:size-8"
                        :aria-label="`Opciones de ${design.name}`"
                        :aria-expanded="open"
                    >
                        <Icon name="more" class="h-5 w-5 stroke-3" />
                    </button>
                </template>
                <template #content>
                    <template v-if="archived">
                        <button type="button" class="dropdown-item" :disabled="busy" @click="$emit('restore')"
                            >Restaurar</button
                        >
                        <button
                            type="button"
                            class="dropdown-item text-danger"
                            :disabled="busy"
                            @click="$emit('remove')"
                            >Eliminar para siempre</button
                        >
                    </template>
                    <template v-else>
                        <Link v-if="design.is_template" :href="editHref" class="dropdown-item">Editar plantilla</Link>
                        <button type="button" class="dropdown-item" :disabled="busy" @click="$emit('duplicate')">{{
                            design.is_template ? 'Duplicar plantilla' : 'Duplicar diseño'
                        }}</button>
                        <Link :href="route('studio.bulk.create', design.id)" class="dropdown-item">Crear en lote</Link>
                        <button type="button" class="dropdown-item" :disabled="busy" @click="$emit('approval')"
                            >Solicitar aprobación</button
                        >
                        <button
                            type="button"
                            class="dropdown-item"
                            :disabled="busy"
                            data-testid="design-move"
                            @click="$emit('move')"
                            >Mover a carpeta</button
                        >
                        <button
                            v-if="design.is_template"
                            type="button"
                            class="dropdown-item"
                            :disabled="busy"
                            @click="$emit('release')"
                            >Dejar de ser plantilla</button
                        >
                        <button type="button" class="dropdown-item" :disabled="busy" @click="$emit('archive')"
                            >Mover a papelera</button
                        >
                    </template>
                </template>
            </Dropdown>
        </div>
        <button
            v-if="design.is_template && !archived"
            type="button"
            class="btn-secondary mt-3 w-full justify-center"
            :disabled="busy"
            @click="$emit('use')"
            >Usar plantilla</button
        >
    </article>
</template>
