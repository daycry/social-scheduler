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
        ->assertSeeText('los objetivos de toda la marca')
        ->assertSeeText('brand-wide goals')
        ->assertSeeText('no las sumamos con las de otras redes ni con las de otro canal')
        ->assertSeeText('we do not add them to those of other networks or of another channel')
        ->assertSeeText('No los enviamos a proveedores de inteligencia artificial ni los ofrecemos a través de nuestra API, del servidor MCP o de los webhooks.')
        ->assertSeeText('We do not send it to artificial intelligence providers or make it available through our API, MCP server or webhooks.')
        // Dónde aparecen los datos de YouTube: la web y lo que la persona configura para enviar o publicar.
        ->assertSeeText('Fuera de ella solo aparecen donde tú lo configuras: los informes programados y el resumen semanal por correo, los avisos que actives y los SmartLinks y sitios que publiques')
        ->assertSeeText('Elsewhere it only appears where you set it up: scheduled reports and the weekly digest by email, the notifications you turn on, and the SmartLinks and sites you publish')
        ->assertSeeText('recibe la programación que has creado, también la destinada a YouTube, pero ningún dato que devuelva YouTube')
        ->assertSeeText('receives the schedule you created, including posts for YouTube, but no data returned by YouTube')
        ->assertDontSeeText('is only available and managed on')
        ->assertDontSeeText('solo se consultan y gestionan')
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

test('la política dice que el párrafo de IA del resumen semanal se calcula sin YouTube', function () {
    config(['social.ai.enabled' => true]);

    $this->get('/privacy')->assertOk()
        ->assertSeeText('las cifras agregadas de la semana anterior, calculadas sin YouTube')
        ->assertSeeText('Una marca que solo tiene YouTube no se envía')
        ->assertDontSeeText('el nombre de cada marca');
});
