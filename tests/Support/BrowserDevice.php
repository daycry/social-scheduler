<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;

/**
 * Un navegador con sus propias cookies y su propia sesión en base de datos: permite probar qué le pasa a un dispositivo cuando
 * se actúa desde otro. Los ayudantes de Laravel (`actingAs`) comparten una sola sesión en memoria y no lo distinguen.
 */
class BrowserDevice
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly TestCase $test)
    {
        config(['session.driver' => 'database']);
    }

    /** @param array<string, mixed> $data */
    public function send(string $method, string $uri, array $data = []): TestResponse
    {
        app('auth')->forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        $response = $this->test->call($method, $uri, $data, $this->cookies, [], ['HTTP_ACCEPT' => 'text/html']);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    /** Cierra el navegador: solo sobreviven las cookies persistentes («Recordarme»). */
    public function dropSession(): void
    {
        unset($this->cookies[config('session.cookie')]);
    }

    public function hasCookie(string $name): bool
    {
        return isset($this->cookies[$name]);
    }
}
