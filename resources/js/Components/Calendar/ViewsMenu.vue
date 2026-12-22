<script setup>
/** @import { CalendarFilters, CalendarViewMode, SavedCalendarView } from '@/types/calendar' */
import FormField from '@/Components/FormField.vue';
import PopoverPanel from '@/Components/PopoverPanel.vue';
import { nextTick, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { useNetworks } from '@/Composables/useNetworks';
import { postStatusLabel } from '@/lib/postStatus';
import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();
const networks = useNetworks();

/**
 * Vistas guardadas del calendario (C-03a): elegir aplica marca, red, estado y vista; «Guardar vista» guarda los filtros actuales con
 * un nombre; cada vista se puede renombrar, fijar como predeterminada y eliminar. El panel es `PopoverPanel`.
 */
const props = defineProps({
    views: { type: /** @type {import('vue').PropType<SavedCalendarView[]>} */ (Array), default: () => [] },
    activeView: { type: /** @type {import('vue').PropType<string | null>} */ (String), default: null },
    filters: { type: /** @type {import('vue').PropType<CalendarFilters>} */ (Object), required: true },
    view: { type: /** @type {import('vue').PropType<CalendarViewMode>} */ (String), required: true },
    date: { type: String, required: true },
});

const open = ref(false);
/** @type {import('vue').Ref<HTMLButtonElement | null>} */
const button = ref(null);
/** @type {import('vue').Ref<string | null>} */
const editing = ref(null);
/** @type {import('vue').Ref<HTMLInputElement[]>} El campo de la vista que se está renombrando (dentro de un `v-for`). */
const renameField = ref([]);
/** @param {SavedCalendarView} v */
const renameButtonId = (v) => `view-rename-${v.id}`;
const form = useForm(/** @type {{ name: string; filters?: SavedCalendarView['filters'] }} */ ({ name: '' }));
const rename = useForm({ name: '' });

const close = () => {
    open.value = false;
    editing.value = null;
};

const current = () => ({
    brand_id: props.filters.brand_id ? props.filters.brand_id : null,
    network: props.filters.network || null,
    status: props.filters.status || null,
    view: props.view,
});
/** @param {SavedCalendarView} v */
const apply = (v) => {
    router.get(route('calendar.index'), { saved_view: v.id, date: props.date }, { preserveScroll: true, replace: true });
    close();
};
const save = () =>
    form.transform((d) => ({ ...d, filters: current() })).post(route('calendar-views.store'), {
        preserveScroll: true,
        onSuccess: () => { form.reset(); },
    });
/** @param {SavedCalendarView} v */
const startRename = async (v) => {
    editing.value = v.id;
    rename.name = v.name;
    rename.clearErrors();
    await nextTick();
    renameField.value[0]?.focus();
};
/** @param {SavedCalendarView} v */
const stopRename = async (v) => {
    editing.value = null;
    await nextTick();
    document.getElementById(renameButtonId(v))?.focus();
};
/** @param {SavedCalendarView} v */
const doRename = (v) =>
    rename.put(route('calendar-views.update', v.id), { preserveScroll: true, onSuccess: () => stopRename(v) });
/** @param {SavedCalendarView} v */
const toggleDefault = (v) => router.put(route('calendar-views.update', v.id), { is_default: !v.is_default }, { preserveScroll: true });
/** @param {SavedCalendarView} v */
const remove = async (v) => {
    if (await ask({ message: `¿Eliminar la vista «${v.name}»?`, confirmLabel: 'Eliminar vista' })) {
        router.delete(route('calendar-views.destroy', v.id), { preserveScroll: true, onSuccess: () => button.value?.focus() });
    }
};
/** @param {SavedCalendarView} v */
const summary = (v) =>
    [v.filters.network && networks.label(v.filters.network), v.filters.status && postStatusLabel(v.filters.status), v.filters.view && { week: 'semana', month: 'mes', list: 'lista' }[v.filters.view]].filter(Boolean).join(' · ') || 'Sin filtros';
</script>

<template>
    <div class="sm:relative">
        <button
            ref="button"
            type="button"
            class="btn btn-secondary py-1.5 text-sm"
            aria-haspopup="dialog"
            :aria-expanded="open"
            data-testid="views-open"
            @click="open ? close() : (open = true)"
        >
            Vistas<span v-if="activeView" class="sr-only"> (hay una vista aplicada)</span
            ><span v-if="activeView" aria-hidden="true"> ●</span>
        </button>

        <PopoverPanel
            :open="open"
            :trigger="button"
            label="Vistas guardadas"
            class="inset-x-3 text-sm sm:inset-x-auto sm:right-0 sm:top-full sm:w-96"
            data-testid="views-menu"
            @close="close"
        >
            <p v-if="views.length === 0" class="text-foreground-muted" data-testid="views-empty"
                >Aún no tienes vistas guardadas. Filtra el calendario y pulsa «Guardar vista».</p
            >
            <ul v-else class="max-h-64 divide-y divide-border-subtle overflow-y-auto" aria-label="Vistas">
                <li v-for="v in views" :key="v.id" class="py-2" data-testid="view-row">
                    <form v-if="editing === v.id" class="space-y-1" @submit.prevent="doRename(v)">
                        <FormField :error="rename.errors.name" v-slot="{ control }">
                            <label class="block">
                                <span class="sr-only">Nuevo nombre de la vista {{ v.name }}</span>
                                <input
                                    v-bind="control"
                                    ref="renameField"
                                    v-model="rename.name"
                                    type="text"
                                    maxlength="120"
                                    required
                                    class="field py-1"
                                    data-testid="view-rename-input"
                                />
                            </label>
                        </FormField>
                        <span class="flex gap-2">
                            <button
                                type="submit"
                                class="btn btn-primary px-3 py-1 text-xs"
                                :disabled="rename.processing"
                                data-testid="view-rename-save"
                                >Guardar nombre</button
                            >
                            <button type="button" class="btn btn-secondary px-3 py-1 text-xs" @click="stopRename(v)"
                                >Cancelar</button
                            >
                        </span>
                    </form>
                    <template v-else>
                        <button
                            type="button"
                            class="block w-full rounded-sm px-2 py-1 text-start hover:bg-surface-hover focus:outline-hidden focus-visible:ring-2 focus-visible:ring-focus"
                            :aria-current="activeView === v.id ? 'true' : undefined"
                            data-testid="view-apply"
                            @click="apply(v)"
                        >
                            <span class="block font-medium text-foreground-strong"
                                >{{ v.name
                                }}<span
                                    v-if="v.is_default"
                                    class="ms-1 rounded-full bg-accent-marker px-1.5 py-0.5 text-[10px] font-semibold text-accent-strong"
                                    >por defecto</span
                                ></span
                            >
                            <span class="block truncate text-xs text-foreground-muted">{{ summary(v) }}</span>
                        </button>
                        <span class="mt-1 flex flex-wrap gap-3 px-2 text-xs">
                            <button
                                :id="renameButtonId(v)"
                                type="button"
                                class="underline"
                                data-testid="view-rename"
                                @click="startRename(v)"
                                >Renombrar<span class="sr-only"> {{ v.name }}</span></button
                            >
                            <button
                                type="button"
                                class="underline"
                                :aria-pressed="v.is_default"
                                data-testid="view-default"
                                @click="toggleDefault(v)"
                                >{{ v.is_default ? 'Quitar por defecto' : 'Poner por defecto'
                                }}<span class="sr-only"> {{ v.name }}</span></button
                            >
                            <button
                                type="button"
                                class="text-danger underline"
                                data-testid="view-delete"
                                @click="remove(v)"
                                >Eliminar<span class="sr-only"> {{ v.name }}</span></button
                            >
                        </span>
                    </template>
                </li>
            </ul>

            <form class="mt-2 space-y-1 border-t border-border-subtle pt-2" @submit.prevent="save">
                <div data-testid="view-save-error" class="flex flex-col gap-1">
                    <FormField :error="form.errors.name" v-slot="{ control }">
                        <label class="block">
                            <span class="text-xs font-medium text-foreground-secondary"
                                >Guardar los filtros actuales como vista</span
                            >
                            <input
                                v-bind="control"
                                v-model="form.name"
                                type="text"
                                maxlength="120"
                                required
                                class="field mt-1 py-1"
                                placeholder="Nombre, p. ej. Pendientes IG"
                                data-testid="view-name"
                            />
                        </label>
                    </FormField>
                    <FormField
                        :error="form.errors['filters.brand_id'] || form.errors['filters.network'] || form.errors['filters.status'] || form.errors['filters.view'] || form.errors.filters"
                    />
                </div>
                <button
                    type="submit"
                    class="btn btn-primary px-3 py-1 text-xs"
                    :disabled="form.processing || !form.name.trim()"
                    data-testid="view-save"
                    >Guardar vista</button
                >
            </form>
        </PopoverPanel>
    </div>
</template>
