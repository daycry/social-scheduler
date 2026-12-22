<script setup>
import { computed, onScopeDispose, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import EmptyState from '@/Components/EmptyState.vue';
import FlashBanner from '@/Components/FlashBanner.vue';
import Icon from '@/Components/Icon.vue';
import Pagination from '@/Components/Pagination.vue';
import DesignGrid from '@/Components/Studio/DesignGrid.vue';
import TemplateCard from '@/Components/Studio/TemplateCard.vue';
import { useStudioCreation } from '@/Composables/useStudioCreation';
import { requestJson } from '@/lib/http';
import { TEMPLATE_CATEGORIES, findTemplateDesigns } from '@/Studio/template-gallery';
import { createFromTemplate } from '@/Studio/templates';
import { studioTemplatesProps } from './index-props';

const props = defineProps(studioTemplatesProps);

const error = ref('');
const busy = ref(false);
const search = ref(props.filters.query ?? '');
const category = ref('');
const ownGrid = ref(null);
const catalog = computed(() => findTemplateDesigns({ term: search.value, category: category.value }));
const ownRows = computed(() => props.designs.designs);
const appliedQuery = computed(() => props.filters.query ?? '');
const pagination = computed(() => ({ ...props.designs, cursor: props.filters.cursor, limit: props.filters.limit }));

const { openDesignError, openCreatedBannerButton, createdDesign, creationNotice, create, visitCreatedDesign, clearCreatedDesign } = useStudioCreation({
    getBrandId: () => props.brand?.id,
    router,
    busy,
    error,
    async save({ brandId, template, name }) {
        const { design, message } = await requestJson('POST', route('studio.designs.store', brandId), { json: {
            name,
            document: createFromTemplate(template.key, props.templateKit, props.fonts),
        } });
        return { href: route('studio.designs.edit', design.id, false), message };
    },
});
const pageError = computed(() => (ownGrid.value?.dialogOpen ? '' : error.value || openDesignError.value));

// El catálogo se filtra al escribir; las plantillas propias están paginadas y las busca el servidor.
let searchTimer;
let leaving = false; // buscar ahora cancelaría la visita que abre el diseño recién creado
const searchOwn = () => {
    clearTimeout(searchTimer);
    if (leaving) return;
    const query = search.value.trim();
    if (query === appliedQuery.value) return;
    router.get(
        route('studio.templates.index'),
        { brand_id: props.brand.id, query: query || undefined, limit: props.filters.limit },
        { only: ['designs', 'filters'], preserveState: true, preserveScroll: true, replace: true },
    );
};
watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(searchOwn, 350);
});
const stopWatching = [
    router.on('start', ({ detail: { visit } }) => {
        if (!visit.async) leaving = visit.url.pathname !== window.location.pathname;
    }),
    router.on('finish', ({ detail: { visit } }) => {
        if (!visit.async) leaving = false;
    }),
];
onScopeDispose(() => {
    stopWatching.forEach((stop) => stop());
    clearTimeout(searchTimer);
});
</script>

<template>
    <Head title="Plantillas de diseño" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="text-xl font-bold text-foreground-strong">Plantillas de diseño</h1>
                <Link v-if="!brand" :href="route('brands.create')" class="btn-primary">Crear una marca</Link>
            </div>
        </template>
        <EmptyState
            v-if="!brand"
            title="Crea una marca para usar las plantillas"
            description="Las plantillas toman los colores y las tipografías de tu marca."
        >
            <template #icon><Icon name="bookmark" class="h-8 w-8" /></template>
        </EmptyState>
        <div v-else class="grid min-w-0 grid-cols-1 gap-8">
            <FlashBanner :info="creationNotice" :error="pageError">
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
                        @click="busy || clearCreatedDesign()"
                        >Elegir otra plantilla</button
                    >
                </template>
            </FlashBanner>

            <section class="space-y-5" aria-labelledby="studio-catalog-title">
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h2 id="studio-catalog-title" class="text-lg font-semibold tracking-tight">Elige un diseño</h2>
                        <p class="mt-1 text-sm text-foreground-muted"
                            >Se abre una copia editable con la
                            <Link
                                :href="route('brands.show', { brand: brand.id, tab: 'identity' })"
                                class="font-medium text-accent-strong underline"
                                >identidad de {{ brand.name }}</Link
                            >.</p
                        >
                    </div>
                    <a href="#studio-own-templates" class="btn-secondary gap-1.5"
                        >Tus plantillas<Icon name="chevronDown" class="h-4 w-4"
                    /></a>
                </div>
                <form role="search" class="space-y-4" @submit.prevent="searchOwn">
                    <label class="block max-w-xl text-sm font-medium" for="studio-template-search"
                        >Buscar plantillas
                        <input
                            id="studio-template-search"
                            v-model="search"
                            type="search"
                            maxlength="120"
                            class="field mt-1"
                            placeholder="Oferta, testimonio, carrusel…"
                        />
                    </label>
                    <div role="group" aria-label="Categoría" class="flex flex-wrap gap-2">
                        <button type="button" class="chip" :aria-pressed="category === ''" @click="category = ''"
                            >Todas</button
                        >
                        <button
                            v-for="name in TEMPLATE_CATEGORIES"
                            :key="name"
                            type="button"
                            class="chip"
                            :aria-pressed="category === name"
                            @click="category = name"
                            >{{ name }}</button
                        >
                    </div>
                </form>
                <p role="status" class="text-sm text-foreground-muted">{{
                    catalog.length === 0
                        ? 'Ningún diseño coincide con la búsqueda.'
                        : catalog.length === 1
                          ? '1 diseño'
                          : `${catalog.length} diseños`
                }}</p>
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                    <TemplateCard
                        v-for="design in catalog"
                        :key="design.name"
                        :design="design"
                        :kit="templateKit"
                        :fonts="fonts"
                        :disabled="busy || !!createdDesign"
                        @create="create"
                    />
                </div>
            </section>

            <section
                id="studio-own-templates"
                class="scroll-mt-20 space-y-5"
                aria-labelledby="studio-own-templates-title"
            >
                <h2 id="studio-own-templates-title" class="text-lg font-semibold tracking-tight">Tus plantillas</h2>
                <DesignGrid
                    v-if="ownRows.length"
                    ref="ownGrid"
                    v-model:error="error"
                    v-model:busy="busy"
                    :designs="ownRows"
                    :folders="folders"
                    :timezone="brand.timezone"
                />
                <EmptyState
                    v-else-if="pagination.total > 0"
                    title="No quedan plantillas en esta página"
                    description="Vuelve a la primera página para ver las demás."
                >
                    <template #icon><Icon name="bookmark" class="h-8 w-8" /></template>
                </EmptyState>
                <EmptyState
                    v-else-if="appliedQuery"
                    title="Ninguna plantilla tuya coincide con la búsqueda"
                    description="Prueba con otro nombre."
                >
                    <template #icon><Icon name="search" class="h-8 w-8" /></template>
                </EmptyState>
                <EmptyState
                    v-else
                    title="Aún no tienes plantillas propias"
                    description="Abre un diseño en el editor y pulsa «Guardar como plantilla». Escribe {{título}} o {{precio}} en un texto y el Estudio te pedirá ese dato cada vez que la uses."
                >
                    <template #icon><Icon name="bookmark" class="h-8 w-8" /></template>
                    <Link :href="route('studio.index', { brand_id: brand.id })" class="btn-primary"
                        >Ir a mis diseños</Link
                    >
                </EmptyState>
                <Pagination
                    v-if="pagination.total > 0"
                    :page="pagination"
                    route-name="studio.templates.index"
                    :params="{ brand_id: brand.id, query: appliedQuery || undefined }"
                    label="Paginación de tus plantillas"
                />
            </section>
        </div>
    </AuthenticatedLayout>
</template>
