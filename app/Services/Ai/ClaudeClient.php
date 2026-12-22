<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use stdClass;

final class ClaudeClient
{
    public const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public const INVALID = 'La respuesta del asistente llegó incompleta o no es válida. Inténtalo de nuevo.';

    public function request(AiTask $task, string $system, string|array $content, int $visibleTokens, ?string $truncated = null): array
    {
        $model = (string) config('social.ai.model');
        $format = ['format' => ['type' => 'json_schema', 'schema' => $task->schema()]];
        $effort = trim((string) config('social.ai.effort', 'low'));
        if ($effort !== '') {
            $format['effort'] = $effort;
        }
        $start = hrtime(true);
        try {
            $response = Http::timeout((int) config('social.ai.timeout', 50))->acceptJson()->withoutRedirecting()
                ->withHeaders(['x-api-key' => (string) config('social.ai.api_key'), 'anthropic-version' => '2023-06-01'])
                ->post(self::ENDPOINT, [
                    'model' => $model,
                    'max_tokens' => $visibleTokens + max(0, (int) config('social.ai.thinking_tokens', 2000)),
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $content]],
                    'output_config' => $format,
                ]);
        } catch (ConnectionException) {
            throw new ClaudeException('El asistente no responde ahora mismo. Inténtalo de nuevo en unos minutos.');
        }
        $duration = (int) round((hrtime(true) - $start) / 1e6);

        if (! $response->ok()) {
            $type = $response->json('error.type');
            Log::channel('ai')->warning('ai.request_failed', [
                'function' => $task->value,
                'status' => $response->status(),
                'error_type' => self::identifier($type),
            ]);

            throw new ClaudeException(in_array($response->status(), [429, 529], true)
                ? 'El asistente está saturado. Inténtalo de nuevo en unos minutos.'
                : 'El asistente no pudo generar el texto. Inténtalo de nuevo.', httpRejected: $response->failed() || $response->redirect());
        }

        $body = $response->json();
        $stop = self::identifier($body['stop_reason'] ?? null);
        Log::channel('ai')->info('ai.usage', [
            'function' => $task->value,
            'model' => $model,
            'input_tokens' => is_int($body['usage']['input_tokens'] ?? null) ? $body['usage']['input_tokens'] : null,
            'output_tokens' => is_int($body['usage']['output_tokens'] ?? null) ? $body['usage']['output_tokens'] : null,
            'stop_reason' => $stop,
            'duration_ms' => $duration,
        ]);

        $message = match ($stop) {
            'max_tokens' => $truncated ?? 'La respuesta del asistente se cortó por ser demasiado larga. Inténtalo de nuevo.',
            'refusal' => 'El asistente no puede escribir sobre ese tema. Prueba a plantearlo de otra forma.',
            'schema_enforcement_failed' => self::INVALID,
            default => null,
        };
        if ($message !== null) {
            throw new ClaudeException($message);
        }

        $text = null;
        foreach ((array) ($body['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'text') {
                $text = $block['text'] ?? null;
            }
        }

        $data = is_string($text) ? self::toArray(json_decode($text)) : null;
        if (! is_array($data) || array_is_list($data)) {
            throw new ClaudeException(self::INVALID);
        }

        return $data;
    }

    private static function identifier(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-z_]{1,60}\z/', $value) === 1 ? $value : null;
    }

    /** Conserva la distinción entre listas y objetos con claves que PHP convertiría en índices de lista. */
    private static function toArray(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);

            return array_is_list($properties) ? $value : array_map(self::toArray(...), $properties);
        }

        return is_array($value) ? array_map(self::toArray(...), $value) : $value;
    }
}
