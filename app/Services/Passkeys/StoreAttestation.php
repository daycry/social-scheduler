<?php

namespace App\Services\Passkeys;

use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;

/** Como la del paquete, pero sin cambiar la causa del rechazo por un mensaje genérico: ver `VerifyAssertion`. */
class StoreAttestation extends StorePasskey
{
    protected function validate(AuthenticatorAttestationResponse $response, PublicKeyCredentialCreationOptions $options): CredentialRecord
    {
        return WebAuthn::attestationValidator()->check($response, $options, Passkeys::relyingPartyId());
    }
}
