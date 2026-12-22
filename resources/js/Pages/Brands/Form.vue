<script setup>
import FormField from '@/Components/FormField.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import ResourceField from '@/Components/ResourceField.vue';
import UnsavedGuard from '@/Components/UnsavedGuard.vue';
import { useChosenAssets } from '@/Composables/useChosenAssets';
import { providePickerUploads } from '@/Composables/useResourceUploads';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps({ brand: Object, avatar: { type: Object, default: null } });

const form = useForm({
    name: props.brand?.name ?? '',
    description: props.brand?.description ?? '',
    timezone: props.brand?.timezone ?? 'Europe/Madrid',
    avatar_media_id: props.avatar?.id ?? null,
});

const { assetOf, choose } = useChosenAssets(() => (props.avatar ? [props.avatar] : []));
const { uploading } = providePickerUploads();

const submit = () => {
    if (props.brand) {
        form.put(route('brands.update', props.brand.id));
    } else {
        form.post(route('brands.store'));
    }
};
</script>

<template>
    <Head :title="brand ? 'Editar marca' : 'Nueva marca'" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-bold text-foreground-strong">
                {{ brand ? 'Editar marca' : 'Nueva marca' }}
            </h1>
        </template>

        <div>
            <div class="max-w-xl card p-6">
                <form class="space-y-6" @submit.prevent="submit">
                    <div>
                        <FormField id="name" :error="form.errors.name" error-class="mt-2" v-slot="{ control }">
                            <InputLabel for="name" value="Nombre" />
                            <TextInput v-bind="control" v-model="form.name" class="mt-1 block w-full" required />
                        </FormField>
                    </div>
                    <div>
                        <FormField
                            id="description"
                            :error="form.errors.description"
                            error-class="mt-2"
                            v-slot="{ control }"
                        >
                            <InputLabel for="description" value="Descripción" />
                            <TextInput v-bind="control" v-model="form.description" class="mt-1 block w-full" />
                        </FormField>
                    </div>
                    <div>
                        <FormField id="timezone" :error="form.errors.timezone" error-class="mt-2" v-slot="{ control }">
                            <InputLabel for="timezone" value="Zona horaria" />
                            <TextInput v-bind="control" v-model="form.timezone" class="mt-1 block w-full" required />
                        </FormField>
                    </div>
                    <div>
                        <h2 class="text-sm font-medium text-foreground-secondary">Imagen de la marca</h2>
                        <ResourceField
                            v-if="brand"
                            class="mt-1"
                            label="Imagen de la marca"
                            kind="image"
                            :brand-id="brand.id"
                            :asset="assetOf(form.avatar_media_id)"
                            :error="form.errors.avatar_media_id"
                            @select="form.avatar_media_id = choose($event)"
                        />
                        <p v-if="!form.avatar_media_id" class="mt-1 text-xs text-foreground-muted">{{
                            brand
                                ? 'Sin imagen, se muestra la inicial del nombre.'
                                : 'Podrás elegir su imagen al editarla: cada marca tiene sus propios Recursos.'
                        }}</p>
                    </div>
                    <PrimaryButton :disabled="form.processing || uploading">Guardar</PrimaryButton>
                </form>
            </div>
        </div>
        <UnsavedGuard
            :transferring="uploading"
            transfer-warning="Hay archivos subiendo a Recursos. Si sales ahora, se cancelarán."
        />
    </AuthenticatedLayout>
</template>
