<?php

use App\Connectors\Google\GoogleConnector;
use App\Connectors\LinkedIn\LinkedInConnector;
use App\Connectors\Pinterest\PinterestConnector;
use App\Connectors\Support\OAuth2Tokens;
use App\Connectors\Threads\ThreadsConnector;
use App\Connectors\TikTok\TikTokConnector;
use App\Models\SocialAccount;
use Illuminate\Support\Facades\Http;

// BE-11: las cinco redes con OAuth 2.0 calculan igual la caducidad. Antes, un `expires_in` 0 significaba «caduca ya» en Google y TikTok,
// y uno ausente borraba la fecha guardada: sin fecha, la renovación programada no vuelve a mirar la cuenta.

beforeEach(function () {
    Http::preventStrayRequests();
    $this->freezeSecond();
});

dataset('redes con OAuth 2.0', [
    'google' => [GoogleConnector::class], 'tiktok' => [TikTokConnector::class], 'linkedin' => [LinkedInConnector::class],
    'pinterest' => [PinterestConnector::class], 'threads' => [ThreadsConnector::class],
]);

test('al renovar, una caducidad nula o ausente conserva la que ya tenía la cuenta', function (string $connector, array $given) {
    Http::fake(['*' => Http::response(['access_token' => 'NUEVO'] + $given)]);
    $account = new SocialAccount(['access_token' => 'A', 'refresh_token' => 'R', 'token_expires_at' => now()->addHours(3)]);

    $renewed = (new $connector)->refresh($account);

    expect($renewed->accessToken)->toBe('NUEVO')
        ->and($renewed->tokenExpiresAt?->timestamp)->toBe(now()->addHours(3)->timestamp);
})->with('redes con OAuth 2.0')->with(['ausente' => [[]], 'cero' => [['expires_in' => 0]], 'nula' => [['expires_in' => null]]]);

test('al renovar, la caducidad de la red sustituye a la guardada', function (string $connector) {
    Http::fake(['*' => Http::response(['access_token' => 'NUEVO', 'expires_in' => 3600])]);

    $renewed = (new $connector)->refresh(new SocialAccount(['access_token' => 'A', 'refresh_token' => 'R', 'token_expires_at' => now()]));

    expect($renewed->tokenExpiresAt?->timestamp)->toBe(now()->addHour()->timestamp);
})->with('redes con OAuth 2.0');

test('una caducidad que no es un número positivo se desconoce', function (mixed $seconds, ?int $expected) {
    expect(OAuth2Tokens::expiresAt($seconds)?->timestamp)->toBe($expected === null ? null : now()->addSeconds($expected)->timestamp);
})->with([[3600, 3600], ['3600', 3600], [0, null], [-5, null], [null, null], ['pronto', null], [[], null]]);
