<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { defineAsyncComponent } from 'vue';

const BrandIdentityPanel = defineAsyncComponent(() => import('./BrandIdentityPanel.vue'));

defineProps({ brand: Object, activeTab: String, identity: Object });
</script>

<template>
    <Head :title="brand.name" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-foreground-strong">{{ brand.name }}</h1>
        </template>

        <nav aria-label="Ficha de la marca" class="mb-4 flex flex-wrap gap-2">
            <Link
                :href="route('brands.show', brand.id)"
                class="btn-secondary"
                :aria-current="activeTab === 'overview' ? 'page' : undefined"
                >Resumen</Link
            >
            <Link
                :href="route('brands.show', { brand: brand.id, tab: 'identity' })"
                class="btn-secondary"
                :aria-current="activeTab === 'identity' ? 'page' : undefined"
                >Identidad</Link
            >
            <Link :href="route('brands.resources.index', brand.id)" class="btn-secondary">Recursos</Link>
        </nav>

        <BrandIdentityPanel
            v-if="identity"
            :key="brand.id"
            :brand="brand"
            :kit="identity.kit"
            :watermark-limits="identity.watermarkLimits"
            :max-logos="identity.maxLogos"
            :image-upload-mimes="identity.imageUploadMimes"
            :assets="identity.assets"
            :fonts="identity.fonts"
        />
        <div v-else>
            <div class="max-w-3xl space-y-3 card p-6">
                <p class="text-foreground-secondary">{{ brand.description }}</p>
                <p class="text-sm text-foreground-subtle">Zona horaria: {{ brand.timezone }}</p>
                <div class="space-x-4">
                    <Link :href="route('brands.posts.create', brand.id)" class="link">Nueva publicación</Link>
                    <Link :href="route('brands.connections.index', brand.id)" class="link">Conexiones</Link>
                    <Link :href="route('canva.index', brand.id)" class="link">Canva</Link>
                    <Link :href="route('brands.edit', brand.id)" class="link">Editar</Link>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
