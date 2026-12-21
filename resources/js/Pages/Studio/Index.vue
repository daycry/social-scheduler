<script setup>
import Pagination from '@/Components/Pagination.vue';
import { createZonedDateFormatter } from '@/lib/format';
import { useStudioCreation } from '@/Composables/useStudioCreation';
import { studioIndexProps } from './index-props';
import { computed, nextTick, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Icon from '@/Components/Icon.vue';
import EmptyState from '@/Components/EmptyState.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import DesignGrid from '@/Components/Studio/DesignGrid.vue';
import StudioDialog from '@/Components/Studio/StudioDialog.vue';
import FormatPresetSelect from '@/Components/Studio/FormatPresetSelect.vue';
import StudioFontsDialog from '@/Components/Studio/StudioFontsDialog.vue';
import StudioDatasetsDialog from '@/Components/Studio/StudioDatasetsDialog.vue';
import { blankDocument } from '@/Studio/document';
import { studioRequest } from '@/Studio/api';
import presets from '@/Studio/format-presets.json';

import { useConfirm } from '@/Composables/useConfirm';

const ask = useConfirm();

const props = defineProps(studioIndexProps);
const error = ref('');
const busy = ref(false);
const query = ref(props.filters?.query ?? '');
const selectedFolder = ref(props.filters?.folder_id ?? '');
const {
    createOpen, createError, openDesignError, createdDesign, creationNotice, createName, width, height,
    createNameInput, openCreatedButton, openCreatedBannerButton, create, visitCreatedDesign, startAnotherDesign,
} = useStudioCreation({
    getBrandId: () => props.brand?.id,
    router, busy, error,
    async save({ brandId, name, width: documentWidth, height: documentHeight }) {
        const { design, message } = await studioRequest('POST', route('studio.designs.store', brandId), {
            name,
            document: blankDocument(documentWidth, documentHeight),
            folder_id: selectedFolder.value || null,
            is_template: false,
        });
        return { href: route('studio.designs.edit', design.id, false), message };
    },
});
const newFolder = ref('');
const folderOpen = ref(false);
const foldersOpen = ref(false);
const renaming = ref(null);
const renameName = ref('');
const fontsOpen = ref(false);
const datasetsOpen = ref(false);
const designGrid = ref(null);
const pageError = computed(() => {
    if (folderOpen.value || foldersOpen.value || designGrid.value?.dialogOpen) return '';
    return error.value || (createOpen.value ? '' : openDesignError.value);
});
const rows = computed(() => props.designs?.designs ?? []);
const archived = computed(() => !!props.filters?.archived);
watch([folderOpen, foldersOpen], (open, previous) => {
    if (open.some((visible, index) => visible && !previous[index])) error.value = '';
});
/** Lo que explica una lista vacía son los filtros aplicados, no lo que se está escribiendo. */
const empty = computed(() => {
    if (props.filters?.query) return { title: 'No hay diseños con esa búsqueda', description: 'Prueba con otro nombre o carpeta.' };
    if (archived.value) return { title: 'La papelera está vacía', description: 'Aquí verás los diseños que muevas a la papelera.' };
    if (props.filters?.folder_id) return { title: 'Esta carpeta está vacía', description: 'Mueve un diseño a la carpeta o crea uno nuevo en ella.', create: 'Crear diseño aquí' };
    return { title: 'Aquí empieza tu próxima idea', description: 'Crea un diseño o elige una plantilla para empezar.', create: 'Crear mi primer diseño' };
});
const pagination = computed(() => ({
    total: props.designs.total,
    cursor: props.filters?.cursor,
    limit: props.filters?.limit,
    has_more: props.designs.has_more,
    next_cursor: props.designs.next_cursor,
}));
const listingParams = computed(() => ({
    brand_id: props.brand?.id,
    query: props.filters?.query || undefined,
    folder_id: props.filters?.folder_id || undefined,
    archived: archived.value ? 1 : undefined,
}));

const filter = (patch = {}) => router.get(route('studio.index'), {
    brand_id: props.brand?.id, query: query.value || undefined, folder_id: selectedFolder.value || undefined,
    archived: archived.value ? 1 : undefined, limit: props.filters?.limit, ...patch,
}, { preserveScroll: true, preserveState: true });

const createFolder = async () => {
    if (!newFolder.value.trim() || busy.value) return;
    busy.value = true; error.value = '';
    try {
        await studioRequest('POST', route('studio.folders.store', props.brand.id), { name: newFolder.value.trim() });
        folderOpen.value = false; newFolder.value = ''; router.reload({ only: ['folders'] });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const focusFolder = (id, selector) => nextTick(() => document.querySelector(`[data-testid="folder-${id}"] ${selector}`)?.focus());
const startRename = folder => { renaming.value = folder.id; renameName.value = folder.name; error.value = ''; focusFolder(folder.id, '[data-testid="folder-rename-input"]'); };
const cancelRename = folder => { renaming.value = null; focusFolder(folder.id, '[data-testid="folder-rename"]'); };
const renameFolder = async folder => {
    if (!renameName.value.trim() || busy.value) return;
    busy.value = true; error.value = '';
    try {
        await studioRequest('PATCH', route('studio.folders.update', folder.id), { name: renameName.value.trim() });
        renaming.value = null; router.reload({ only: ['folders'], onSuccess: () => focusFolder(folder.id, '[data-testid="folder-rename"]') });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const askDelete = async folder => {
    if (busy.value) return;
    const count = folder.designs_count;
    const where = count === 1 ? 'Su diseño se conserva y pasa a «Sin carpeta».' : `Sus ${count} diseños se conservan y pasan a «Sin carpeta».`;
    if (!(await ask({
        title: 'Borrar carpeta',
        message: `¿Borrar la carpeta «${folder.name}»?${count ? ` ${where}` : ''}`,
        confirmLabel: 'Borrar carpeta',
    })) || busy.value) return;

    const id = folder.id;
    busy.value = true; error.value = '';
    try {
        await studioRequest('DELETE', route('studio.folders.destroy', id));
        if (String(selectedFolder.value) === String(id)) { selectedFolder.value = ''; filter({ folder_id: undefined }); } else router.reload({ only: ['folders', 'designs'] });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const sharedDate = createZonedDateFormatter({ day: 'numeric', month: 'short' });
</script>

<template>
    <Head title="Estudio creativo" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-foreground-strong">Estudio creativo</h1>
                <div v-if="brand" class="flex flex-wrap gap-2">
                    <Link :href="route('studio.templates.index', { brand_id: brand.id })" class="btn-secondary gap-2">
                        <Icon name="bookmark" class="h-5 w-5" />Empezar con una plantilla
                    </Link>
                    <PrimaryButton type="button" class="gap-2" :disabled="busy" @click="createOpen = true">
                        <Icon name="plus" class="h-5 w-5" />{{ createdDesign ? 'Ver diseño creado' : 'Nuevo diseño' }}
                    </PrimaryButton>
                </div>
                <Link v-else :href="route('brands.create')" class="btn-primary">Crear una marca</Link>
            </div>
        </template>
        <div class="grid min-w-0 grid-cols-1 gap-8">
            <FlashBanner :info="!createOpen ? creationNotice : ''" :error="pageError">
                <template #info>
                    <button
                        ref="openCreatedBannerButton"
                        type="button"
                        class="btn-secondary aria-disabled:opacity-60"
                        :aria-disabled="busy"
                        @click="visitCreatedDesign"
                        >Abrir diseño</button
                    >
                    <button
                        type="button"
                        class="btn-secondary aria-disabled:opacity-60"
                        :aria-disabled="busy"
                        @click="startAnotherDesign"
                        >Crear otro diseño</button
                    >
                </template>
            </FlashBanner>
            <section
                v-if="shared.length"
                class="space-y-3"
                aria-labelledby="studio-shared-title"
                data-testid="studio-shared"
            >
                <h2 id="studio-shared-title" class="text-xl font-semibold tracking-tight">Compartidos conmigo</h2>
                <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <li v-for="item in shared" :key="item.id">
                        <Link
                            :href="route('studio.designs.edit', item.id)"
                            class="block rounded-2xl border border-border bg-surface p-4 hover:border-accent-border focus-visible:outline focus-visible:outline-2 focus-visible:outline-focus"
                        >
                            <span class="block truncate text-sm font-semibold">{{ item.name }}</span>
                            <span class="mt-1 block text-xs text-foreground-muted"
                                >De {{ item.owner_name }} · {{ item.role_label }}</span
                            >
                            <span class="mt-1 block text-[11px] text-foreground-subtle"
                                >{{ item.page_count }} {{ item.page_count === 1 ? 'página' : 'páginas' }} ·
                                {{ sharedDate(item.updated_at, item.timezone) }}</span
                            >
                        </Link>
                    </li>
                </ul>
            </section>
            <template v-if="brand">
                <section class="space-y-4" aria-label="Formatos de diseño">
                    <div class="flex flex-wrap items-center justify-between gap-3"
                        ><h2 class="text-lg font-semibold tracking-tight">¿Qué vas a crear?</h2
                        ><div class="flex flex-wrap gap-4"
                            ><button
                                type="button"
                                class="text-sm font-medium text-accent-strong"
                                @click="datasetsOpen = true"
                                >Tablas de datos</button
                            ><button
                                type="button"
                                class="text-sm font-medium text-accent-strong"
                                @click="fontsOpen = true"
                                >Tipografías de marca</button
                            ><Link
                                :href="route('studio.bulk.index', brand.id)"
                                class="text-sm font-medium text-accent-strong"
                                >Lotes</Link
                            ><Link
                                :href="route('brands.show', { brand: brand.id, tab: 'identity' })"
                                class="inline-flex items-center gap-1 text-sm font-medium text-accent-strong"
                                >Identidad de marca<Icon name="chevronRight" class="h-4 w-4" /></Link></div
                    ></div>
                    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
                        <button
                            v-for="preset in presets"
                            :key="preset.key"
                            type="button"
                            class="group flex items-center gap-3 rounded-2xl border border-border bg-surface p-4 text-left transition hover:-translate-y-0.5 hover:border-accent-border hover:shadow-sm"
                            :disabled="busy || !!createdDesign"
                            @click="width = preset.w; height = preset.h; createOpen = true"
                        >
                            <span
                                class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-canvas group-hover:bg-accent-soft"
                                ><span
                                    class="block max-h-8 max-w-8 rounded border-2 border-accent-fill bg-accent-marker"
                                    :style="{ width: preset.w >= preset.h ? '28px' : `${28 * preset.w / preset.h}px`, height: preset.h >= preset.w ? '28px' : `${28 * preset.h / preset.w}px` }"
                            /></span>
                            <span
                                ><span class="block text-xs font-semibold leading-snug">{{ preset.label }}</span
                                ><span class="mt-1 block text-[10px] text-foreground-subtle"
                                    >{{ preset.w }} × {{ preset.h }}</span
                                ></span
                            >
                        </button>
                    </div>
                </section>

                <section class="space-y-5" aria-labelledby="studio-designs-title">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-5">
                            <h2
                                id="studio-designs-title"
                                class="text-xl font-semibold tracking-tight"
                                >{{ archived ? 'Papelera' : 'Mis diseños' }}</h2
                            >
                        </div>
                        <form class="flex w-full max-w-sm items-center gap-2" role="search" @submit.prevent="filter()"
                            ><label class="sr-only" for="studio-search">Buscar diseños</label
                            ><input
                                id="studio-search"
                                v-model="query"
                                class="field min-w-0"
                                type="search"
                                placeholder="Buscar en esta marca…"
                            /><button type="submit" class="btn-secondary px-3">Buscar</button></form
                        >
                    </div>
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <div role="group" aria-label="Mostrar" class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="chip"
                                :aria-pressed="!archived"
                                @click="filter({ archived: undefined })"
                                >Todos</button
                            >
                            <button type="button" class="chip" :aria-pressed="archived" @click="filter({ archived: 1 })"
                                >Papelera de diseños</button
                            >
                        </div>
                        <label class="sr-only" for="studio-folder-filter">Carpeta</label
                        ><select
                            id="studio-folder-filter"
                            v-model="selectedFolder"
                            class="rounded-full border-border py-2 pl-3 pr-8 text-xs"
                            @change="filter()"
                            ><option value="">Todas las carpetas</option
                            ><option
                                v-for="folder in folders"
                                :key="folder.id"
                                :value="folder.id"
                                >{{ folder.name }}</option
                            ></select
                        >
                        <button
                            type="button"
                            class="ml-auto inline-flex items-center gap-1 rounded-full px-3 py-2 text-foreground-muted hover:bg-surface-hover"
                            data-testid="folders-manage"
                            @click="foldersOpen = true"
                            ><Icon name="folder" class="h-4 w-4" />Gestionar carpetas</button
                        >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-full px-3 py-2 text-foreground-muted hover:bg-surface-hover"
                            @click="folderOpen = true"
                            ><Icon name="folder" class="h-4 w-4" />Nueva carpeta</button
                        >
                    </div>
                    <DesignGrid
                        v-if="rows.length"
                        ref="designGrid"
                        v-model:error="error"
                        v-model:busy="busy"
                        :designs="rows"
                        :folders="folders"
                        :timezone="brand.timezone"
                        :archived="archived"
                    />
                    <EmptyState v-else :title="empty.title" :description="empty.description">
                        <template #icon>
                            <Icon :name="archived ? 'trash' : 'palette'" class="h-8 w-8" />
                        </template>
                        <template v-if="empty.create" #default>
                            <PrimaryButton
                                type="button"
                                :disabled="busy || !!createdDesign"
                                @click="createOpen = true"
                                >{{ empty.create }}</PrimaryButton
                            >
                        </template>
                    </EmptyState>
                    <Pagination
                        :page="pagination"
                        route-name="studio.index"
                        :params="listingParams"
                        label="Paginación de diseños"
                    />
                </section>
            </template>
        </div>

        <StudioDialog v-model="createOpen" :title="createdDesign ? 'Diseño creado' : 'Nuevo diseño'">
            <form class="space-y-5" @submit.prevent="create()"
                ><fieldset v-if="!createdDesign" class="min-w-0 space-y-5">
                    <div
                        ><label class="mb-1 block text-sm font-medium" for="studio-create-name">Nombre</label
                        ><input
                            id="studio-create-name"
                            ref="createNameInput"
                            v-model="createName"
                            class="field"
                            maxlength="255"
                            autofocus
                            required /></div
                    ><FormatPresetSelect v-model:width="width" v-model:height="height" class="text-sm font-medium" />
                    <div class="grid grid-cols-2 gap-4"
                        ><label class="space-y-1 text-sm font-medium"
                            >Ancho<input
                                v-model.number="width"
                                type="number"
                                min="40"
                                max="8000"
                                class="field"
                                required /></label
                        ><label class="space-y-1 text-sm font-medium"
                            >Alto<input
                                v-model.number="height"
                                type="number"
                                min="40"
                                max="8000"
                                class="field"
                                required /></label></div
                    ><p class="text-xs text-foreground-subtle"
                        >Dimensiones en píxeles. Podrás adaptarlas desde el editor.</p
                    >
                </fieldset>
                <FlashBanner :info="createOpen ? creationNotice : ''" :error="createError || openDesignError">
                    <template #info>
                        <button
                            ref="openCreatedButton"
                            type="button"
                            class="btn-secondary aria-disabled:opacity-60"
                            :aria-disabled="busy"
                            @click="visitCreatedDesign"
                            >Abrir diseño</button
                        >
                        <button
                            type="button"
                            class="btn-secondary aria-disabled:opacity-60"
                            :aria-disabled="busy"
                            @click="startAnotherDesign"
                            >Crear otro diseño</button
                        >
                    </template> </FlashBanner
                ><div v-if="!createdDesign" class="flex justify-end gap-2"
                    ><button type="button" class="btn-secondary" @click="createOpen = false">Cancelar</button
                    ><button
                        type="submit"
                        class="btn-primary"
                        :disabled="busy"
                        >{{ busy ? 'Creando…' : 'Crear diseño' }}</button
                    ></div
                ></form
            >
        </StudioDialog>
        <StudioDialog v-model="folderOpen" title="Nueva carpeta"
            ><form class="space-y-4" @submit.prevent="createFolder"
                ><label class="block text-sm font-medium"
                    >Nombre de la carpeta<input
                        v-model="newFolder"
                        class="field mt-1"
                        maxlength="255"
                        required
                        autofocus /></label
                ><FlashBanner :error="error" /><button type="submit" class="btn-primary" :disabled="busy"
                    >Crear carpeta</button
                ></form
            ></StudioDialog
        >
        <StudioDialog v-model="foldersOpen" title="Carpetas">
            <p v-if="!folders?.length" class="text-sm text-foreground-muted">Todavía no hay carpetas en esta marca.</p>
            <ul v-else class="space-y-2">
                <li
                    v-for="folder in folders"
                    :key="folder.id"
                    class="rounded-xl border border-border p-3"
                    :data-testid="`folder-${folder.id}`"
                >
                    <form
                        v-if="renaming === folder.id"
                        class="flex flex-wrap items-end gap-2"
                        @submit.prevent="renameFolder(folder)"
                    >
                        <label class="min-w-0 flex-1 text-sm font-medium"
                            >Nuevo nombre<input
                                v-model="renameName"
                                class="field mt-1"
                                maxlength="255"
                                required
                                data-testid="folder-rename-input"
                                @keydown.esc.prevent.stop="cancelRename(folder)"
                        /></label>
                        <button type="submit" class="btn-primary px-3" :disabled="busy" data-testid="folder-rename-save"
                            >Guardar</button
                        >
                        <button type="button" class="btn-secondary px-3" @click="cancelRename(folder)">Cancelar</button>
                    </form>
                    <div v-else class="flex flex-wrap items-center gap-2">
                        <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ folder.name }}</span>
                        <span class="text-xs text-foreground-subtle"
                            >{{ folder.designs_count }} {{ folder.designs_count === 1 ? 'diseño' : 'diseños' }}</span
                        >
                        <button
                            type="button"
                            class="btn-secondary px-3 py-1 text-xs"
                            :aria-label="`Renombrar la carpeta ${folder.name}`"
                            data-testid="folder-rename"
                            @click="startRename(folder)"
                            >Renombrar</button
                        >
                        <button
                            type="button"
                            class="btn-danger-outline px-3 py-1 text-xs"
                            :aria-label="`Borrar la carpeta ${folder.name}`"
                            data-testid="folder-delete"
                            @click="askDelete(folder)"
                            >Borrar</button
                        >
                    </div>
                </li>
            </ul>
            <FlashBanner :error="error" />
        </StudioDialog>
        <StudioFontsDialog v-if="brand" v-model="fontsOpen" :brand-id="brand.id" />
        <StudioDatasetsDialog v-if="brand" v-model="datasetsOpen" :brand-id="brand.id" :brand-name="brand.name" />
    </AuthenticatedLayout>
</template>
