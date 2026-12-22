<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import FormField from '@/Components/FormField.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SocialProviderIcon from '@/Components/SocialProviderIcon.vue';
import TextInput from '@/Components/TextInput.vue';
import { passkeyErrorMessage, useSecureContext } from '@/Composables/useSecureContext';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { computed, ref } from 'vue';

const props = defineProps({
    // Solo lo que la cuenta ya tiene: proveedores vinculados (y activos en la instalación) y si hay alguna passkey.
    socialProviders: { type: Array, default: () => [] },
    hasPasskeys: { type: Boolean, default: false },
});

const socialNames = { google: 'Google', facebook: 'Facebook' };

const form = useForm({
    password: '',
});

const submit = () => {
    form.post(route('password.confirm'), {
        onFinish: () => form.reset(),
    });
};

const { canUsePasskeys } = useSecureContext();
const offersPasskey = computed(() => props.hasPasskeys && canUsePasskeys.value);
const {
    verify: verifyPasskey,
    isLoading: passkeyBusy,
    errorInstance: passkeyError,
} = usePasskeyVerify({
    routes: { options: route('password.confirm.passkey.options'), submit: route('password.confirm.passkey') },
    onSuccess: (response) => router.visit(response?.redirect ?? route('dashboard')),
});

// El servidor responde con una navegación completa al proveedor (X-Inertia-Location) y, al volver, sigue la acción pedida.
const socialBusy = ref(false);
const confirmWith = (provider) =>
    router.post(route('password.confirm.social', provider), {}, {
        onStart: () => (socialBusy.value = true),
        onFinish: () => (socialBusy.value = false),
    });

const page = usePage();
const alternativeError = computed(() => passkeyErrorMessage(passkeyError.value) ?? page.props.errors?.social ?? '');
</script>

<template>
    <GuestLayout>
        <Head title="Confirmar identidad" />

        <h1 class="text-2xl font-bold tracking-tight text-foreground-strong">Confirma que eres tú</h1>
        <p class="mb-6 mt-1 text-sm text-foreground-muted">
            Vas a cambiar algo que da acceso a tu cuenta. Confírmalo y seguirás donde estabas; no volveremos a
            preguntártelo en unas horas.
        </p>

        <form @submit.prevent="submit">
            <div>
                <FormField id="password" :error="form.errors.password" error-class="mt-2" v-slot="{ control }">
                    <InputLabel for="password" value="Contraseña" />
                    <TextInput
                        v-bind="control"
                        type="password"
                        class="mt-1 block w-full"
                        v-model="form.password"
                        required
                        autocomplete="current-password"
                        autofocus
                    />
                </FormField>
            </div>

            <div class="mt-4 flex justify-end">
                <PrimaryButton class="ms-4" :class="{ 'opacity-25': form.processing }" :disabled="form.processing">
                    Confirmar
                </PrimaryButton>
            </div>
        </form>

        <section
            v-if="offersPasskey || socialProviders.length"
            class="mt-6 border-t border-border pt-6"
            aria-labelledby="other-ways-title"
        >
            <h2 id="other-ways-title" class="text-sm font-medium text-foreground-strong">Otras formas de confirmar</h2>
            <div class="mt-3 space-y-3">
                <SecondaryButton v-if="offersPasskey" class="w-full" :disabled="passkeyBusy" @click="verifyPasskey">
                    {{ passkeyBusy ? 'Esperando a tu dispositivo…' : 'Usar una passkey' }}
                </SecondaryButton>
                <SecondaryButton
                    v-for="provider in socialProviders"
                    :key="provider"
                    class="w-full gap-3"
                    :disabled="socialBusy"
                    :data-testid="`confirm-${provider}`"
                    @click="confirmWith(provider)"
                >
                    <SocialProviderIcon :provider="provider" />
                    <span>Continuar con {{ socialNames[provider] ?? provider }}</span>
                </SecondaryButton>
            </div>
        </section>
        <p class="mt-3 text-sm text-danger" role="alert" aria-live="polite">{{ alternativeError }}</p>

        <p class="mt-6 border-t border-border pt-4 text-sm text-foreground-muted">
            ¿No recuerdas tu contraseña?
            <Link :href="route('logout')" method="post" as="button" class="link">Cierra la sesión</Link>
            y usa «¿Has olvidado tu contraseña?» en la pantalla de acceso. Al restablecerla se cierran todas tus
            sesiones, las claves de API y los asistentes conectados.
        </p>
    </GuestLayout>
</template>
