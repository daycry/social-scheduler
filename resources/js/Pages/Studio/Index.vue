<script setup>
import Pagination from '@/Components/Pagination.vue';
import { createDateFormatter, createZonedDateFormatter } from '@/lib/format';
import { useStudioCreation } from '@/Composables/useStudioCreation';
import { studioIndexProps } from './index-props';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Icon from '@/Components/Icon.vue';
import EmptyState from '@/Components/EmptyState.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import TemplatePreview from '@/Components/Studio/TemplatePreview.vue';
import StudioDialog from '@/Components/Studio/StudioDialog.vue';
import FormatPresetSelect from '@/Components/Studio/FormatPresetSelect.vue';
import TemplateInstanceDialog from '@/Components/Studio/TemplateInstanceDialog.vue';
import StudioFontsDialog from '@/Components/Studio/StudioFontsDialog.vue';
import StudioDatasetsDialog from '@/Components/Studio/StudioDatasetsDialog.vue';
import { blankDocument } from '@/Studio/document';
import { STUDIO_TEMPLATES, createFromTemplate } from '@/Studio/templates';
import { studioRequest } from '@/Studio/api';
import { workflowError, workflowRequest } from '@/Composables/useWorkflow';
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
    async save({ brandId, template, name, width: documentWidth, height: documentHeight }) {
        const { design, message } = await studioRequest('POST', route('studio.designs.store', brandId), {
            name,
            document: template ? createFromTemplate(template.key, props.kit) : blankDocument(documentWidth, documentHeight),
            folder_id: selectedFolder.value ? Number(selectedFolder.value) : null,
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
const moving = ref(null);
const moveOpen = ref(false);
const moveTarget = ref('');
const instanceOpen = ref(false);
const instanceTemplate = ref(null);
const fontsOpen = ref(false);
const datasetsOpen = ref(false);
const pageError = computed(() => {
    if (folderOpen.value || foldersOpen.value || moveOpen.value) return '';
    return error.value || (createOpen.value ? '' : openDesignError.value);
});
const rows = computed(() => props.designs?.designs ?? []);
const archived = computed(() => !!props.filters?.archived);
// Miniaturas (T-35): se generan en segundo plano por la cola; mientras falten, se recarga el listado unas pocas veces (la caducada se regenera sola).
const missingThumbnails = computed(() => rows.value.some(design => design.thumbnail_status === 'pending'));
let thumbnailTimer = null, thumbnailTries = 0;
const pollThumbnails = () => {
    thumbnailTimer = setTimeout(() => {
        if (thumbnailTries++ >= 3 || !missingThumbnails.value) return;
        router.reload({ only: ['designs'], onFinish: pollThumbnails });
    }, 8000);
};
watch([folderOpen, foldersOpen, moveOpen], (open, previous) => {
    if (open.some((visible, index) => visible && !previous[index])) error.value = '';
});
watch(missingThumbnails, missing => { clearTimeout(thumbnailTimer); thumbnailTries = 0; if (missing) pollThumbnails(); }, { immediate: true });
onBeforeUnmount(() => clearTimeout(thumbnailTimer));
const templatesOnly = computed(() => !!props.filters?.templates);
const catalogFormat = ref('');
const catalogSearch = ref('');
const catalogFormats = presets.filter(({ w, h }, index) =>
    presets.findIndex(preset => preset.w === w && preset.h === h) === index
    && STUDIO_TEMPLATES.some(template => template.width === w && template.height === h),
);
const searchText = value => value.trim().normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
const catalogResults = computed(() => {
    const format = catalogFormats.find(preset => preset.key === catalogFormat.value);
    const term = searchText(catalogSearch.value);
    return STUDIO_TEMPLATES.filter(template =>
        (!format || (template.width === format.w && template.height === format.h))
        && searchText(`${template.name} ${template.category}`).includes(term),
    );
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
    templates: templatesOnly.value ? 1 : undefined,
    archived: archived.value ? 1 : undefined,
}));

const filter = (patch = {}) => router.get(route('studio.index'), {
    brand_id: props.brand?.id, query: query.value || undefined, folder_id: selectedFolder.value || undefined,
    templates: templatesOnly.value ? 1 : undefined, archived: archived.value ? 1 : undefined, limit: props.filters?.limit, ...patch,
}, { preserveScroll: true, preserveState: true });

const mutate = async (design, action) => {
    if (busy.value) return;
    if (action === 'archive' && !(await ask({
        title: 'Mover a papelera',
        message: `¿Mover el diseño «${design.name}» a la papelera? Podrás restaurarlo después.`,
        confirmLabel: 'Mover a papelera',
    }))) return;
    if (busy.value) return;
    busy.value = true; error.value = '';
    try {
        const result = await studioRequest(action === 'archive' ? 'DELETE' : 'POST', route(`studio.designs.${action === 'archive' ? 'destroy' : action}`, design.id), action === 'duplicate' ? { name: `${design.name} — copia` } : undefined);
        if (action === 'duplicate') router.visit(route('studio.designs.edit', result.design.id));
        else router.reload({ only: ['designs'] });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const requestApproval = async design => {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const result = await workflowRequest('POST', route('workflow.design-approval.request', design.id));
        if (result.ok) router.visit(route('approvals.index'));
        else error.value = workflowError(result);
    } finally {
        busy.value = false;
    }
};
const useTemplate = async design => {
    if (busy.value) return;
    busy.value = true; error.value = '';
    try {
        const result = await studioRequest('GET', route('studio.designs.show', design.id));
        instanceTemplate.value = result.design; instanceOpen.value = true;
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const instantiateTemplate = async payload => {
    if (busy.value || !instanceTemplate.value) return;
    busy.value = true; error.value = '';
    try {
        const result = await studioRequest('POST', route('studio.designs.instantiate', instanceTemplate.value.id), payload);
        instanceOpen.value = false; router.visit(route('studio.designs.edit', result.design.id));
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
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
const askMove = design => { moving.value = design; moveTarget.value = design.folder_id ?? ''; error.value = ''; moveOpen.value = true; };
const moveDesign = async () => {
    if (!moving.value || busy.value) return;
    busy.value = true; error.value = '';
    try {
        await studioRequest('PATCH', route('studio.designs.move', moving.value.id), { folder_id: moveTarget.value ? Number(moveTarget.value) : null });
        moveOpen.value = false; moving.value = null; router.reload({ only: ['designs', 'folders'] });
    } catch (e) { error.value = e.message; } finally { busy.value = false; }
};
const designDateOptions = { day: 'numeric', month: 'short' };
const date = computed(() => createDateFormatter(props.brand?.timezone, designDateOptions));
const sharedDate = createZonedDateFormatter(designDateOptions);
</script>

<template>
    <Head title="Estudio creativo" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-foreground-strong">Estudio creativo</h1>
                <PrimaryButton v-if="brand" type="button" class="gap-2" :disabled="busy" @click="createOpen = true">
                    <Icon name="plus" class="h-5 w-5" />{{ createdDesign ? 'Ver diseño creado' : 'Nuevo diseño' }}
                </PrimaryButton>
                <Link v-else :href="route('brands.create')" class="btn-primary">Crear una marca</Link>
            </div>
        </template>
        <div class="min-w-0 space-y-8">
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
                                :href="route('brands.show', { brand: brand.id, tab: 'identity' })"
                                class="text-sm font-medium text-accent-strong"
                                >Identidad de marca <span aria-hidden="true">↗</span></Link
                            ></div
                        ></div
                    >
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
                                >{{ archived ? 'Papelera' : templatesOnly ? 'Tus plantillas' : 'Mis diseños' }}</h2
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
                        <button
                            type="button"
                            class="rounded-full border px-3 py-2"
                            :class="!templatesOnly && !archived ? 'border-accent-border bg-accent-soft text-accent-strong' : 'border-border bg-surface'"
                            @click="filter({ templates: undefined, archived: undefined })"
                            >Todos</button
                        >
                        <button
                            type="button"
                            class="rounded-full border px-3 py-2"
                            :class="templatesOnly ? 'border-accent-border bg-accent-soft text-accent-strong' : 'border-border bg-surface'"
                            @click="filter({ templates: 1, archived: undefined })"
                            >Plantillas de diseño</button
                        >
                        <button
                            type="button"
                            class="rounded-full border px-3 py-2"
                            :class="archived ? 'border-accent-border bg-accent-soft text-accent-strong' : 'border-border bg-surface'"
                            @click="filter({ archived: 1, templates: undefined })"
                            >Papelera de diseños</button
                        >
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
                    <div
                        v-if="rows.length"
                        class="grid grid-cols-1 gap-5 min-[440px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
                    >
                        <article v-for="design in rows" :key="design.id" class="group min-w-0">
                            <Link
                                v-if="!archived"
                                :href="route('studio.designs.edit', design.id)"
                                class="flex aspect-[4/3] items-center justify-center rounded-2xl border border-border bg-surface p-6 transition group-hover:border-accent-border group-hover:shadow-sm"
                                :aria-label="`Editar ${design.name}`"
                            >
                                <img
                                    v-if="design.thumbnail_url"
                                    :src="design.thumbnail_url"
                                    alt=""
                                    loading="lazy"
                                    class="max-h-full max-w-full rounded border border-border object-contain"
                                    :style="{ aspectRatio: `${design.width ?? 1080} / ${design.height ?? 1080}` }"
                                    data-testid="design-thumbnail"
                                />
                                <div
                                    v-else
                                    class="flex h-full max-w-full items-center justify-center rounded border border-border bg-canvas px-5 text-center"
                                    :style="{ aspectRatio: `${design.width ?? 1080} / ${design.height ?? 1080}` }"
                                    data-testid="design-thumbnail-pending"
                                    ><span class="text-xs font-medium leading-relaxed text-foreground-subtle"
                                        >{{ design.name
                                        }}<span class="mt-2 block text-[10px] font-normal"
                                            >{{ design.width }} × {{ design.height }} · {{ design.page_count }}
                                            {{ design.page_count === 1 ? 'página' : 'páginas' }}</span
                                        ></span
                                    ></div
                                >
                            </Link>
                            <div
                                v-else
                                class="flex aspect-[4/3] items-center justify-center rounded-2xl border border-dashed border-control-border bg-surface-hover"
                                ><Icon name="trash" class="h-8 w-8 text-foreground-subtle"
                            /></div>
                            <div class="mt-3 flex items-start gap-2"
                                ><div class="min-w-0 flex-1"
                                    ><h3 class="truncate text-sm font-semibold">{{ design.name }}</h3
                                    ><p class="mt-1 text-xs text-foreground-subtle"
                                        >{{ date(design.updated_at)
                                        }}<span v-if="design.is_template"> · Plantilla</span></p
                                    ></div
                                ><details class="relative"
                                    ><summary
                                        class="flex h-8 w-8 cursor-pointer list-none items-center justify-center rounded-lg hover:bg-surface-hover"
                                        :aria-label="`Opciones de ${design.name}`"
                                        >•••</summary
                                    ><div
                                        class="absolute right-0 z-20 mt-1 min-w-40 rounded-xl border border-border bg-surface p-1 shadow-lg"
                                        ><button
                                            v-if="!archived"
                                            type="button"
                                            class="block w-full rounded-lg px-3 py-2 text-left text-xs hover:bg-canvas"
                                            :disabled="busy"
                                            @click="mutate(design, 'duplicate')"
                                            >Duplicar diseño</button
                                        ><button
                                            v-if="!archived"
                                            type="button"
                                            class="block w-full rounded-lg px-3 py-2 text-left text-xs hover:bg-canvas"
                                            :disabled="busy"
                                            @click="requestApproval(design)"
                                            >Solicitar aprobación</button
                                        ><button
                                            v-if="!archived"
                                            type="button"
                                            class="block w-full rounded-lg px-3 py-2 text-left text-xs hover:bg-canvas"
                                            :disabled="busy"
                                            data-testid="design-move"
                                            @click="askMove(design)"
                                            >Mover a carpeta</button
                                        ><button
                                            type="button"
                                            class="block w-full rounded-lg px-3 py-2 text-left text-xs hover:bg-canvas"
                                            :disabled="busy"
                                            @click="mutate(design, archived ? 'restore' : 'archive')"
                                            >{{ archived ? 'Restaurar' : 'Mover a papelera' }}</button
                                        ></div
                                    ></details
                                ></div
                            >
                            <button
                                v-if="design.is_template && !archived"
                                type="button"
                                class="mt-3 w-full rounded-xl border border-accent-border bg-accent-soft px-4 py-2.5 text-sm font-semibold text-accent-strong hover:border-accent-border hover:bg-accent-marker disabled:opacity-50"
                                :disabled="busy"
                                @click="useTemplate(design)"
                                >Usar plantilla</button
                            >
                        </article>
                    </div>
                    <EmptyState
                        v-else
                        :title="query ? 'No hay diseños con esa búsqueda' : archived ? 'La papelera está vacía' : 'Aquí empieza tu próxima idea'"
                        :description="query ? 'Prueba con otro nombre o carpeta.' : 'Crea un diseño o elige una plantilla para empezar.'"
                    >
                        <template #icon>
                            <Icon :name="archived ? 'trash' : 'palette'" class="h-8 w-8" />
                        </template>
                        <template v-if="!archived" #default>
                            <PrimaryButton type="button" :disabled="busy || !!createdDesign" @click="createOpen = true"
                                >Crear mi primer diseño</PrimaryButton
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

                <section v-if="!archived" class="space-y-4" aria-labelledby="studio-templates-title"
                    ><div
                        ><h2 id="studio-templates-title" class="text-xl font-semibold tracking-tight"
                            >Una idea para empezar</h2
                        ><p class="mt-1 text-sm text-foreground-subtle"
                            >Plantillas editables que puedes adaptar a tu marca.</p
                        ></div
                    ><div class="grid gap-3 sm:grid-cols-2"
                        ><label class="min-w-0 text-sm font-medium"
                            >Buscar plantillas
                            <input
                                v-model="catalogSearch"
                                type="search"
                                class="mt-1 block w-full rounded-xl border-control-border text-sm"
                            />
                        </label>
                        <label class="min-w-0 text-sm font-medium"
                            >Formato de plantilla
                            <select
                                v-model="catalogFormat"
                                class="mt-1 block w-full rounded-xl border-control-border text-sm"
                            >
                                <option value="">Todos los formatos</option>
                                <option
                                    v-for="format in catalogFormats"
                                    :key="format.key"
                                    :value="format.key"
                                    >{{ format.label }}</option
                                >
                            </select>
                        </label></div
                    ><p
                        role="status"
                        class="text-sm text-foreground-muted"
                        >{{ catalogResults.length === 0 ? 'No se encontraron plantillas.' : catalogResults.length === 1 ? '1 plantilla' : `${catalogResults.length} plantillas` }}</p
                    ><div class="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-5"
                        ><button
                            v-for="template in catalogResults"
                            :key="template.key"
                            type="button"
                            class="min-w-0 break-words rounded-xl text-left transition hover:-translate-y-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus"
                            :disabled="busy || !!createdDesign"
                            @click="create(template)"
                            ><TemplatePreview :template="template" :kit="kit" :fonts="fonts" /><span
                                class="mt-2 block text-sm font-semibold"
                                >{{ template.name }}</span
                            ><span class="mt-1 block text-xs text-foreground-subtle"
                                >{{ template.category }} · {{ template.width }} ×
                                {{ template.height
                                }}<span v-if="template.motion"> · Animada</span></span
                            ></button
                        ></div
                    ></section
                >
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
        <StudioDialog v-model="moveOpen" title="Mover a carpeta">
            <form class="space-y-4" @submit.prevent="moveDesign">
                <label class="block text-sm font-medium" for="studio-move-target"
                    >Carpeta de «{{ moving?.name }}»</label
                >
                <select id="studio-move-target" v-model="moveTarget" class="field" data-testid="move-target"
                    ><option value="">Sin carpeta</option
                    ><option
                        v-for="folder in folders"
                        :key="folder.id"
                        :value="folder.id"
                        >{{ folder.name }}</option
                    ></select
                >
                <FlashBanner :error="error" />
                <button type="submit" class="btn-primary" :disabled="busy" data-testid="move-confirm">Mover</button>
            </form>
        </StudioDialog>
        <TemplateInstanceDialog
            v-model="instanceOpen"
            :template="instanceTemplate"
            :busy="busy"
            :error="error"
            @create="instantiateTemplate"
        />
        <StudioFontsDialog v-if="brand" v-model="fontsOpen" :brand-id="brand.id" />
        <StudioDatasetsDialog v-if="brand" v-model="datasetsOpen" :brand-id="brand.id" :brand-name="brand.name" />
    </AuthenticatedLayout>
</template>
