<script setup>
import FormField from '@/Components/FormField.vue';
import DangerButton from '@/Components/DangerButton.vue';
import InputLabel from '@/Components/InputLabel.vue';
import BaseDialog from '@/Components/BaseDialog.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { useClipboard } from '@/Composables/useClipboard';
import { computed, nextTick, ref } from 'vue';

const props = defineProps({
    // Estado, sin secretos: { enabled, pending, setupLocked, recoveryRemaining }.
    twoFactor: { type: Object, required: true },
    // Solo mientras la activación está a medias (lo sirve el perfil desde el usuario): { secret, qrSvg }.
    setup: { type: Object, default: null },
    // Solo en la respuesta que genera los códigos: lista de 8 códigos en claro.
    recoveryCodes: { type: Array, default: null },
});

const enableForm = useForm({});
const confirmForm = useForm({ code: '' });
const regenerateForm = useForm({});
const cancelForm = useForm({});
const disableForm = useForm({ password: '', code: '', recovery_code: '' });

const confirmInput = ref(null);
const disablePasswordInput = ref(null);
const disableCodeInput = ref(null);
const disableRecoveryInput = ref(null);
const confirmingDisable = ref(false);
const disableWithRecovery = ref(false);
const { copied, failed: copyFailed, copy } = useClipboard();

const qrSrc = computed(() => (props.setup?.qrSvg ? 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(props.setup.qrSvg) : null));

const enable = () => {
    enableForm.post(route('two-factor.enable'), {
        preserveScroll: true,
        onSuccess: () => nextTick(() => confirmInput.value?.focus()),
    });
};

const confirm = () => {
    confirmForm.post(route('two-factor.confirm'), {
        preserveScroll: true,
        onSuccess: () => confirmForm.reset(),
        onError: () => {
            confirmForm.reset();
            nextTick(() => confirmInput.value?.focus());
        },
    });
};

const cancelSetup = () => {
    cancelForm.delete(route('two-factor.cancel'), { preserveScroll: true });
};

const regenerate = () => {
    regenerateForm.post(route('two-factor.recovery-codes'), { preserveScroll: true });
};

const openDisable = () => {
    confirmingDisable.value = true;
    nextTick(() => disablePasswordInput.value?.focus());
};

const closeDisable = () => {
    confirmingDisable.value = false;
    disableWithRecovery.value = false;
    disableForm.clearErrors();
    disableForm.reset();
};

const toggleDisableMode = () => {
    disableWithRecovery.value = !disableWithRecovery.value;
    disableForm.reset('code', 'recovery_code');
    disableForm.clearErrors('code', 'recovery_code');
    nextTick(() => (disableWithRecovery.value ? disableRecoveryInput : disableCodeInput).value?.focus());
};

const disable = () => {
    disableForm
        .transform((data) => (disableWithRecovery.value ? { password: data.password, recovery_code: data.recovery_code } : { password: data.password, code: data.code }))
        .delete(route('two-factor.disable'), {
            preserveScroll: true,
            onSuccess: () => closeDisable(),
            onError: () => {
                disableForm.reset('password', 'code', 'recovery_code');
                nextTick(() => disablePasswordInput.value?.focus());
            },
        });
};

const downloadCodes = () => {
    const blob = new Blob([props.recoveryCodes.join('\n') + '\n'], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'codigos-de-recuperacion.txt';
    a.click();
    // Revocar en el mismo tick puede abortar la descarga en algunos navegadores.
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-foreground-strong">Doble factor de autenticación</h2>

            <p class="mt-1 text-sm text-foreground-muted">
                Añade un segundo paso al entrar: además de la contraseña, un código temporal de una app como Google
                Authenticator, Authy o 1Password.
            </p>
        </header>

        <!-- Códigos de recuperación recién generados: solo se muestran esta vez. -->
        <div
            v-if="recoveryCodes"
            class="mt-6 rounded-lg border border-warning-panel-border bg-warning-soft p-4"
            role="region"
            aria-labelledby="recovery-title"
        >
            <h3 id="recovery-title" class="text-sm font-semibold text-warning-ink"
                >Guarda tus códigos de recuperación</h3
            >
            <p class="mt-1 text-sm text-warning-ink">
                Cada código sirve una sola vez si pierdes el móvil. No volverán a mostrarse: guárdalos ahora en un lugar
                seguro.
            </p>

            <ul
                class="mt-3 grid grid-cols-1 gap-2 font-mono text-sm text-foreground-strong sm:grid-cols-2"
                aria-label="Códigos de recuperación"
            >
                <li
                    v-for="code in recoveryCodes"
                    :key="code"
                    class="break-all rounded bg-surface px-3 py-1.5"
                    >{{ code }}</li
                >
            </ul>

            <div class="mt-4 flex flex-wrap gap-3">
                <SecondaryButton @click="copy(recoveryCodes.join('\n'), 'codes')">Copiar códigos</SecondaryButton>
                <SecondaryButton @click="downloadCodes">Descargar .txt</SecondaryButton>
            </div>
            <p class="mt-2 text-sm text-warning-ink" role="status" aria-live="polite">
                <template v-if="copied === 'codes'">Códigos copiados al portapapeles.</template>
            </p>
            <p v-if="copyFailed === 'codes'" class="mt-2 text-sm text-danger" role="alert"
                >No se ha podido copiar: los códigos no están en el portapapeles. Descárgalos o anótalos antes de
                salir.</p
            >
        </div>

        <!-- Estado: desactivado -->
        <div v-if="!twoFactor.enabled && !twoFactor.pending" class="mt-6">
            <p class="text-sm text-foreground-secondary">El doble factor está <strong>desactivado</strong>.</p>
            <PrimaryButton class="mt-4" :disabled="enableForm.processing" @click="enable"
                >Activar doble factor</PrimaryButton
            >
        </div>

        <!-- Estado: pendiente de confirmar -->
        <div v-else-if="!twoFactor.enabled" class="mt-6 space-y-4">
            <template v-if="setup">
                <ol class="list-decimal space-y-1 ps-5 text-sm text-foreground-secondary">
                    <li>Escanea el código QR con tu app de autenticación, o escribe la clave a mano.</li>
                    <li>Escribe el código de 6 dígitos que te muestre para terminar de activarlo.</li>
                </ol>

                <img
                    v-if="qrSrc"
                    :src="qrSrc"
                    alt="Código QR para configurar la app de autenticación. Si no puedes escanearlo, usa la clave de configuración que aparece debajo."
                    width="192"
                    height="192"
                    class="totp-qr h-48 w-48 rounded border border-border p-1"
                />

                <div>
                    <p class="text-sm text-foreground-muted">Clave de configuración</p>
                    <div class="mt-1 flex flex-wrap items-center gap-3">
                        <code
                            class="break-all rounded bg-surface-hover px-2 py-1 font-mono text-sm text-foreground-strong"
                            >{{ setup.secret }}</code
                        >
                        <SecondaryButton @click="copy(setup.secret, 'secret')">Copiar clave</SecondaryButton>
                    </div>
                    <p class="mt-1 text-sm text-success-ink" role="status" aria-live="polite">
                        <template v-if="copied === 'secret'">Clave copiada al portapapeles.</template>
                    </p>
                    <p v-if="copyFailed === 'secret'" class="mt-1 text-sm text-danger" role="alert"
                        >No se ha podido copiar. Selecciona la clave y cópiala a mano.</p
                    >
                </div>
            </template>
            <p v-else-if="twoFactor.setupLocked" class="text-sm text-foreground-secondary" role="status">
                Tienes una activación a medias. Por seguridad, la clave solo se muestra tras confirmar tu contraseña: si
                ya la añadiste a tu app, escribe el código; si no, pulsa «Generar otro QR».
            </p>

            <form class="space-y-3" @submit.prevent="confirm" novalidate>
                <div>
                    <FormField id="tf_code" :error="confirmForm.errors.code" error-class="mt-2" v-slot="{ control }">
                        <InputLabel for="tf_code" value="Código de verificación" />
                        <TextInput
                            v-bind="control"
                            ref="confirmInput"
                            v-model="confirmForm.code"
                            type="text"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            maxlength="8"
                            autocomplete="one-time-code"
                            class="mt-1 block w-full max-w-xs tracking-widest"
                            required
                        />
                    </FormField>
                </div>

                <div class="flex flex-wrap gap-3">
                    <PrimaryButton :disabled="confirmForm.processing">Confirmar y activar</PrimaryButton>
                    <SecondaryButton :disabled="enableForm.processing" @click="enable">Generar otro QR</SecondaryButton>
                    <SecondaryButton :disabled="cancelForm.processing" @click="cancelSetup"
                        >Cancelar activación</SecondaryButton
                    >
                </div>
            </form>
        </div>

        <!-- Estado: activo -->
        <div v-else class="mt-6">
            <p class="text-sm text-foreground-secondary">
                El doble factor está <strong class="text-success-ink">activado</strong>. Te quedan
                <strong>{{ twoFactor.recoveryRemaining }}</strong>
                {{ twoFactor.recoveryRemaining === 1 ? 'código de recuperación' : 'códigos de recuperación' }}.
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <SecondaryButton :disabled="regenerateForm.processing" @click="regenerate"
                    >Generar códigos nuevos</SecondaryButton
                >
                <DangerButton @click="openDisable">Desactivar doble factor</DangerButton>
            </div>
        </div>

        <BaseDialog
            v-if="confirmingDisable"
            open
            role="alertdialog"
            aria-describedby="disable-two-factor-description"
            :closeable="!disableForm.processing"
            close-on-backdrop
            class="dialog-panel max-w-2xl"
            aria-label="Desactivar el doble factor"
            @close="closeDisable"
        >
            <form class="p-6" @submit.prevent="disable" novalidate>
                <h2 class="text-lg font-medium text-foreground-strong">Desactivar el doble factor</h2>
                <p id="disable-two-factor-description" class="mt-1 text-sm text-foreground-muted"
                    >Para confirmarlo, escribe tu contraseña y un código de tu app (o uno de recuperación).</p
                >

                <div class="mt-6">
                    <FormField
                        id="tf_disable_password"
                        :error="disableForm.errors.password"
                        error-class="mt-2"
                        v-slot="{ control }"
                    >
                        <InputLabel for="tf_disable_password" value="Contraseña" />
                        <TextInput
                            v-bind="control"
                            ref="disablePasswordInput"
                            data-dialog-initial-focus
                            v-model="disableForm.password"
                            type="password"
                            autocomplete="current-password"
                            class="mt-1 block w-full"
                            required
                        />
                    </FormField>
                </div>

                <div v-if="!disableWithRecovery" class="mt-4">
                    <FormField
                        id="tf_disable_code"
                        :error="disableForm.errors.code"
                        error-class="mt-2"
                        v-slot="{ control }"
                    >
                        <InputLabel for="tf_disable_code" value="Código de verificación" />
                        <TextInput
                            v-bind="control"
                            ref="disableCodeInput"
                            v-model="disableForm.code"
                            type="text"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            maxlength="8"
                            autocomplete="one-time-code"
                            class="mt-1 block w-full tracking-widest"
                            required
                        />
                    </FormField>
                </div>
                <div v-else class="mt-4">
                    <FormField
                        id="tf_disable_recovery"
                        :error="disableForm.errors.recovery_code"
                        error-class="mt-2"
                        v-slot="{ control }"
                    >
                        <InputLabel for="tf_disable_recovery" value="Código de recuperación" />
                        <TextInput
                            v-bind="control"
                            ref="disableRecoveryInput"
                            v-model="disableForm.recovery_code"
                            type="text"
                            maxlength="32"
                            autocomplete="off"
                            autocapitalize="none"
                            spellcheck="false"
                            class="mt-1 block w-full"
                            required
                        />
                    </FormField>
                </div>

                <button type="button" class="link mt-3 text-sm" @click="toggleDisableMode">
                    {{ disableWithRecovery ? 'Usar el código de mi app' : 'Usar un código de recuperación' }}
                </button>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton :disabled="disableForm.processing" @click="closeDisable">Cancelar</SecondaryButton>
                    <DangerButton
                        type="submit"
                        :class="{ 'opacity-25': disableForm.processing }"
                        :disabled="disableForm.processing"
                        >Desactivar</DangerButton
                    >
                </div>
            </form>
        </BaseDialog>
    </section>
</template>
