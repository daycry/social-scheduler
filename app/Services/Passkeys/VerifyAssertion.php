<?php

namespace App\Services\Passkeys;

use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Como la del paquete, pero sin cambiar la causa del rechazo por un mensaje genérico: la auditoría distingue contador, dominio y firma. */
class VerifyAssertion extends VerifyPasskey
{
    protected function validate(AuthenticatorAssertionResponse $response, Passkey $passkey, PublicKeyCredentialRequestOptions $options): CredentialRecord
    {
        $source = WebAuthn::fromJson(json_encode($passkey->credential, JSON_THROW_ON_ERROR), CredentialRecord::class);

        return WebAuthn::assertionValidator()->check($source, $response, $options, Passkeys::relyingPartyId(), $source->userHandle);
    }
}
