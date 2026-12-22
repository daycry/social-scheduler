<script setup>
import FlashBanner from '@/Components/FlashBanner.vue';
import { actionError } from '@/Composables/serverErrors';
import BrandLogo from '@/Components/BrandLogo.vue';
import GlobalActions from '@/Components/GlobalActions.vue';
import { usePage } from '@inertiajs/vue3';

const page = usePage();

/**
 * Layout mínimo del compositor a pantalla completa: sin navegación de la aplicación, pero con la paleta de búsqueda (Ctrl+K). Sus
 * navegaciones pasan por el router, así que la protección de cambios sin guardar (`UnsavedGuard`) las intercepta como cualquier otra.
 * La cabecera (marca, Cerrar y acciones) llega por el slot `header`; el contenido, por el slot por defecto.
 */
</script>

<template>
    <div class="min-h-screen bg-canvas">
        <a
            href="#contenido"
            class="sr-only z-100 rounded-sm bg-surface px-3 py-2 text-sm font-medium text-accent-strong focus:not-sr-only focus:fixed focus:left-2 focus:top-2"
            >Saltar al contenido</a
        >

        <header class="sticky top-0 z-40 border-b border-border bg-surface shadow-xs">
            <div class="mx-auto flex min-h-14 max-w-7xl items-center gap-3 px-3 py-2 sm:px-6">
                <BrandLogo compact class="shrink-0" />
                <GlobalActions light />
                <slot name="header" />
            </div>
        </header>

        <main id="contenido" class="mx-auto max-w-7xl px-3 py-6 sm:px-6">
            <!-- Fijo al desplazarse: la acción rechazada puede estar muy abajo en la página. -->
            <FlashBanner
                :error="actionError"
                dismissible-error
                class="sticky top-16 z-30 mb-4"
                data-testid="action-error"
                @dismiss="actionError = ''"
            />
            <FlashBanner
                :success="page.flash?.success ?? page.props.flash?.success"
                :error="page.flash?.error ?? page.props.flash?.error"
                class="mb-4"
                data-testid="flash"
            />
            <slot />
        </main>
    </div>
</template>
