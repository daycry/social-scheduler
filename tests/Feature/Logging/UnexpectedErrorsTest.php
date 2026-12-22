<?php

use App\Connectors\ConnectorRegistry;
use App\Connectors\Network;
use App\Enums\PostStatus;
use App\Jobs\CollectAccountSnapshot;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Support\Logging\RedactSecrets;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\NullHandler;
use Tests\Support\FakeInsights;
use Tests\Support\FakePublisher;

// BE-05: un error inesperado deja su mensaje y su traza en el registro, sin credenciales.

function loggedText(Closure $write): string
{
    $path = storage_path('framework/testing/redaction-'.getmypid().'.log');
    File::ensureDirectoryExists(dirname($path));
    File::delete($path);
    config(['logging.channels.single.path' => $path, 'logging.default' => 'stack', 'logging.channels.stack.channels' => ['single']]);
    Log::forgetChannel('single');
    Log::forgetChannel('stack');
    try {
        $write();

        return File::get($path);
    } finally {
        Log::forgetChannel('single');
        Log::forgetChannel('stack');
        File::delete($path);
    }
}

test('report() guarda mensaje y traza pero oculta las credenciales', function (string $message, int $start, int $length) {
    $secret = substr($message, $start, $length); // como dato propio saldria en los argumentos de la traza del test
    $log = loggedText(fn () => report(new RuntimeException('Fallo inesperado: '.$message, previous: new RuntimeException($message))));

    expect($log)->toContain('Fallo inesperado')->toContain('UnexpectedErrorsTest.php')->toContain('[oculto]')->not->toContain($secret);
})->with([
    'URL de Meta' => ['cURL error 28 for https://graph.facebook.com/v23.0/me?fields=id&access_token=SECRETO123&limit=1', 77, 10],
    'URL de Telegram' => ['cURL error 28 for https://api.telegram.org/bot12345:AA-secreto_9/sendMessage', 52, 12],
    'JSON' => ['{"refresh_token":"SECRETO123","expires_in":3600}', 18, 10],
    'SQL' => ['update `social_accounts` set `access_token` = eyJpdiI6IkFCQ0RFRkdISUpLTE1OT1A9PSJ9 where `id` = 3', 46, 8],
    'cabecera' => ['Authorization: Bearer abc.DEF-123456', 22, 14],
    'código OAuth' => ['https://app.test/connect/meta/callback?code=SECRETO123&state=x', 44, 10],
]);

test('el contexto del registro también se limpia y el resto del texto se conserva', function () {
    $log = loggedText(fn () => Log::warning('algo.fallo', ['account_id' => 7, 'code' => 190, 'access_token' => 'SECRETO123']));

    expect($log)->toContain('algo.fallo')->toContain('"account_id":7')->toContain('"code":190')->not->toContain('SECRETO123');
});

test('todos los canales que escriben pasan por el filtro', function () {
    $open = collect(config('logging.channels'))
        ->reject(fn (array $c, string $name) => in_array($name, ['stack', 'emergency'], true) || ($c['handler'] ?? null) === NullHandler::class)
        ->reject(fn (array $c) => in_array(RedactSecrets::class, $c['tap'] ?? [], true));

    expect($open->keys()->all())->toBe([]);
});

test('publicar o leer métricas con un error inesperado lo registra con report()', function () {
    Exceptions::fake();
    $post = Post::factory()->create(['scheduled_at' => now()->subMinute(), 'status' => PostStatus::Scheduled]);
    $account = SocialAccount::factory()->create(['user_id' => $post->user_id, 'brand_id' => $post->brand_id, 'network' => Network::Instagram]);
    $target = PostTarget::factory()->create(['post_id' => $post->id, 'user_id' => $post->user_id, 'social_account_id' => $account->id]);
    $publisher = new FakePublisher;
    $publisher->script = [new RuntimeException('al publicar')];
    $insights = new FakeInsights;
    $insights->errors = [new RuntimeException('al leer métricas')];
    $this->app->instance(ConnectorRegistry::class, (new ConnectorRegistry)->registerPublisher(Network::Instagram, $publisher)->registerInsights(Network::Instagram, $insights));

    app()->call([new PublishPostTarget($target->id), 'handle']);
    app()->call([new CollectAccountSnapshot($account->id, now()->subDay()->format('Y-m-d')), 'handle']);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'al publicar');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'al leer métricas');
});
