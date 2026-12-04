<?php

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;

test('registered route parameters are constrained and public UUID bindings use the Laravel pattern', function () {
    $uuidPattern = (new LaravelRoute('GET', '{id}', fn () => null))->whereUuid('id')->wheres['id'];
    $unconstrained = [
        // Canva assigns its own opaque identifiers to designs and templates.
        'brands/{brand}/canva/designs/{design}' => ['design'],
        'brands/{brand}/canva/templates/{template}/dataset' => ['template'],
        'api/v1/brands/{brand}/canva/templates/{template}/dataset' => ['template'],
        // The password broker validates reset tokens and the verification handler checks the email hash.
        'reset-password/{token}' => ['token'],
        'verify-email/{id}/{hash}' => ['hash'],
    ];
    $violations = [];

    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();
        $parameters = $route->parameterNames();
        $uuidParameters = $route->getName() === 'notifications.read' ? ['id'] : [];

        foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $parameter) {
            $model = Reflector::getParameterClassName($parameter);
            if (in_array(HasPublicUuid::class, class_uses_recursive($model), true)) {
                $name = $parameter->getName();
                $uuidParameters[] = in_array($name, $parameters, true) ? $name : Str::snake($name);
            }
        }

        foreach ($parameters as $parameter) {
            $pattern = $route->wheres[$parameter] ?? null;
            $label = implode('|', $route->methods())." {$uri} {{$parameter}}";

            if (in_array($parameter, $uuidParameters, true) && $pattern !== $uuidPattern) {
                $violations[] = $label.' must use whereUuid';
            } elseif ($pattern === null && ! in_array($parameter, $unconstrained[$uri] ?? [], true)) {
                $violations[] = $label.' has no constraint';
            }
        }
    }

    expect($violations)->toBe([], implode("\n", $violations));
});

test('guest web requests reject malformed public identifiers before authentication', function (string $method, string $path) {
    $this->call($method, sprintf($path, '1'))->assertNotFound();
    $this->call($method, sprintf($path, Str::uuid7()))->assertRedirect(route('login'));
})->with([
    'post edit' => ['GET', '/posts/%s/edit'],
    'webhook update' => ['PUT', '/webhooks/%s'],
    'webhook delete' => ['DELETE', '/webhooks/%s'],
    'brand connections' => ['GET', '/brands/%s/connections'],
    'notification read' => ['POST', '/notifications/%s/read'],
]);

test('guest GET requests for an individual webhook respect the route methods and UUID constraint', function () {
    $this->get('/webhooks/1')->assertNotFound();
    $this->get('/webhooks/'.Str::uuid7())->assertStatus(405);
});

test('guest API requests reject malformed public identifiers before authentication', function () {
    $this->getJson('/api/v1/designs/1')->assertNotFound();
    $this->getJson('/api/v1/designs/'.Str::uuid7())->assertUnauthorized();
});
