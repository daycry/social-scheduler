<script setup>
import { useComposerContext } from '@/Composables/useComposer';
import { computed, nextTick, ref, useId, watch } from 'vue';

const props = defineProps({ asset: { type: Object, default: null }, manage: { type: Boolean, default: true } });
const { brand, post, editable, resourceLinks } = useComposerContext();
const link = computed(() => props.asset && resourceLinks.linkFor(brand.value.id, props.asset.id));
const draft = computed(() => !post.value || post.value.status === 'borrador');
const label = ref(null);
const dismissButton = ref(null);
const linkButton = ref(null);
const warningId = useId();
const available = computed(() => props.asset?.in_resources || link.value?.state === 'linked');
const retrying = computed(() => link.value?.state === 'linking');

async function restoreFocus(button) {
    await nextTick();
    if (!button.isConnected && document.activeElement === document.body) (dismissButton.value ?? label.value)?.focus();
}
watch(() => link.value?.state, () => {
    if (linkButton.value && document.activeElement === linkButton.value) void restoreFocus(linkButton.value);
});
function dismiss(event) {
    resourceLinks.dismiss(link.value.key);
    void restoreFocus(event.currentTarget);
}
</script>

<template>
    <div v-if="asset" class="min-w-0 basis-full text-sm text-foreground-secondary">
        <p ref="label" tabindex="-1">
            {{ draft ? 'Adjunto al borrador' : 'Adjunto a la publicación' }} ·
            {{ available ? 'Disponible en Recursos de la marca' : retrying ? 'Añadiendo a Recursos…' : 'Aún no está en Recursos' }}
        </p>
        <p v-if="manage && !available && link?.state === 'failed'" :id="warningId" class="wrap-break-word text-danger">
            No se pudo añadir a Recursos. {{ link.error }}
        </p>
        <button
            v-if="editable && manage && asset.linkable !== false && !available && (!link || link.retry)"
            ref="linkButton"
            type="button"
            class="btn-secondary mt-1 text-xs"
            :aria-disabled="retrying"
            :aria-describedby="link?.state === 'failed' ? warningId : undefined"
            :aria-label="(link?.retry ? 'Reintentar añadir a Recursos ' : 'Añadir a Recursos ') + asset.name"
            @click="resourceLinks.linkAsset(brand.id, asset)"
            >{{ link?.retry ? 'Reintentar' : 'Añadir a Recursos' }}</button
        >
        <button
            v-if="manage && !available && link?.state === 'failed'"
            ref="dismissButton"
            type="button"
            class="btn-secondary mt-1 text-xs"
            :aria-label="'Descartar aviso de ' + asset.name"
            @click="dismiss"
            >Descartar aviso</button
        >
    </div>
</template>
