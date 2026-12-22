<script setup>
import NetworkIcon from '@/Components/NetworkIcon.vue';
import ContentTypeSelect from '@/Components/Composer/ContentTypeSelect.vue';
import { Link } from '@inertiajs/vue3';
import { useComposerContext } from '@/Composables/useComposer';

const { brand, accounts, editable, targetFor, typesOf, typeLabel, typeInfo, toggleAccount } = useComposerContext();

const noticesFor = (account) => {
    const target = targetFor(account.id);
    if (!target) return [];

    const limitations = typeInfo(target, account.network)?.limitations ?? [];
    return account.publishing_notice && !target.manual
        ? [...limitations, `${account.name} · ${account.publishing_notice}`]
        : limitations;
};
</script>

<template>
    <section class="card p-4" aria-labelledby="picker-title">
        <h2 id="picker-title" tabindex="-1" class="mb-3 font-medium text-foreground-strong">Dónde publicar</h2>
        <p v-if="accounts.length === 0" class="text-sm text-foreground-muted">
            Esta marca no tiene cuentas conectadas.
            <Link :href="route('brands.connections.index', brand.id)" class="link">Conectar redes</Link>
        </p>

        <!-- Una pastilla por cuenta (botón de alternancia con aria-pressed) y, junto a cada cuenta activa, su tipo de publicación -->
        <ul class="flex flex-wrap gap-2" aria-label="Cuentas de la marca">
            <li
                v-for="account in accounts"
                :key="account.id"
                class="relative flex max-w-full flex-wrap items-center gap-1.5"
            >
                <button
                    :id="`account-pill-${account.id}`"
                    type="button"
                    :aria-pressed="!!targetFor(account.id)"
                    :aria-label="`${account.network_label}: ${account.name}${account.status !== 'activa' ? '. Requiere reconexión' : ''}`"
                    :disabled="!editable || account.available === false"
                    class="inline-flex max-w-full items-center gap-2 rounded-full border px-3 py-1.5 text-sm font-medium transition focus:outline-hidden focus-visible:ring-2 focus-visible:ring-focus disabled:opacity-60"
                    :class="targetFor(account.id) ? 'border-accent-fill bg-accent-soft text-accent-strong' : 'border-control-border bg-surface text-foreground-secondary hover:bg-canvas'"
                    @click="toggleAccount(account, !targetFor(account.id))"
                >
                    <NetworkIcon :network="account.network" size="sm" />
                    <span class="truncate">{{ account.name }}</span>
                    <span v-if="targetFor(account.id)" aria-hidden="true">✓</span>
                    <span
                        v-if="account.available === false"
                        class="rounded-sm bg-surface-hover px-1.5 text-xs text-foreground-muted"
                        >No disponible</span
                    >
                    <span
                        v-else-if="account.status !== 'activa'"
                        class="rounded-sm bg-warning-soft px-1.5 text-xs text-warning-ink"
                        >Requiere reconexión</span
                    >
                </button>
                <ContentTypeSelect
                    v-if="targetFor(account.id)"
                    v-model="targetFor(account.id).content_type"
                    :button-id="`type-${account.id}`"
                    :types="typesOf(account.network)"
                    :saved-label="typeLabel(targetFor(account.id).content_type)"
                    :label="`Tipo de contenido en ${account.network_label} (${account.name})`"
                    :disabled="!editable"
                />
            </li>
        </ul>

        <!-- Avisos del tipo y el modo de publicación de cada destino -->
        <ul class="mt-3 space-y-1">
            <template v-for="account in accounts" :key="`lim-${account.id}`">
                <li v-if="noticesFor(account).length" class="flex items-start gap-2 text-xs text-warning-ink">
                    <NetworkIcon :network="account.network" size="sm" />
                    <ul class="list-disc space-y-0.5 pl-4">
                        <li v-for="notice in noticesFor(account)" :key="notice">{{ notice }}</li>
                    </ul>
                </li>
            </template>
        </ul>
    </section>
</template>
