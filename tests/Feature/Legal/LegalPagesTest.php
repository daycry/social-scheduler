<?php

test('privacy and terms pages are public', function (string $path, string $heading) {
    config(['legal.contact_email' => 'contacto@example.com']);

    $this->get($path)->assertOk()->assertSee($heading)->assertSee('contacto@example.com');
})->with([
    'privacy' => ['/privacy', 'Política de privacidad'],
    'terms' => ['/terms', 'Condiciones del servicio'],
]);

test('Google and YouTube disclosures are public in both languages', function (string $path) {
    $page = $this->get($path)->assertOk()
        ->assertSee('href="#youtube-en"', false)
        ->assertSee('id="youtube-en"', false)
        ->assertSee('lang="en"', false)
        ->assertSeeText('solicitamos inmediatamente a Google')
        ->assertSeeText('we immediately ask Google')
        ->assertSeeText('cada vídeo al menos cada 30 días')
        ->assertSeeText('each video at least every 30 days')
        ->assertSeeText('Si no podemos confirmar tu autorización')
        ->assertSeeText('If we cannot confirm your authorization')
        ->assertSeeText('invalid_grant')
        ->assertSeeText('las copias de seguridad cifradas se eliminan en un máximo de 14 días')
        ->assertSeeText('encrypted backups are deleted within 14 days')
        ->assertSeeText('objetivos agregados')
        ->assertSeeText('aggregate goals')
        ->assertSeeText('desde que el canal se vinculó a la marca')
        ->assertSeeText('since the channel was first linked to the brand')
        ->assertSeeText('The use of information received from Google APIs will adhere to the Google API Services User Data Policy, including the Limited Use requirements');

    foreach ([
        'https://developers.google.com/terms/api-services-user-data-policy',
        'https://www.youtube.com/t/terms',
        'https://policies.google.com/privacy',
        'https://myaccount.google.com/permissions',
    ] as $url) {
        $page->assertSee('href="'.$url.'"', false);
    }
})->with(['/privacy', '/terms']);
