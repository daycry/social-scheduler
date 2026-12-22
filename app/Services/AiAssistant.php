<?php

namespace App\Services;

use App\Connectors\Network;
use App\Enums\ContentType;
use App\Exceptions\PostValidationException;
use App\Models\Brand;
use App\Models\SocialAccount;
use App\Models\Studio\BrandKit;
use App\Models\User;
use App\Services\Ai\AiTask;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\ClaudeException;
use App\Services\Ai\GeneratedMarkers;
use App\Services\Ai\Prompts;
use App\Support\DailyQuota;
use App\Support\PrivateText;
use App\Support\TextLength;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El asistente propone contenido. La aplicación valida cada respuesta y el usuario decide qué aplicar.
 *
 * Política de cuota: la reserva cubre el uso del usuario y el global. Toda respuesta 200 consume ambos,
 * incluida una respuesta vacía, rechazada o cortada. Solo un rechazo HTTP devuelve la reserva.
 * Una desconexión o un timeout pueden haberse cobrado y mantienen el consumo.
 */
class AiAssistant
{
    private const NO_TEXT_SPACE = 'Los enlaces, correos o teléfonos ya ocupan todo el límite de texto. Quita alguno para dejar espacio.';

    public const MAX_BRIEF = 500;

    /** Longitud maxima del briefing del plan de contenido (T-93, caracteres). */
    public const MAX_BRIEFING = 1000;

    /** Tope de caracteres por texto de un plan (T-93): acota los tokens de salida del lote entero. */
    private const PLAN_TEXT_CAP = 1200;

    /** Tokens de margen por elemento de un plan (claves JSON, fecha y cuentas). */
    private const PLAN_ITEM_OVERHEAD = 80;

    /** Longitud maxima de la frase de «Escribe cuando» (caracteres). */
    public const MAX_PHRASE = 200;

    /** Longitud maxima del texto comun que se adapta (caracteres). */
    public const MAX_ADAPT = 5000;

    public function __construct(private readonly MediaValidator $validator, private readonly AiDailyQuota $quota, private readonly ClaudeClient $claude) {}

    public function enabled(): bool
    {
        return (bool) config('social.ai.enabled') && trim((string) config('social.ai.api_key')) !== '';
    }

    public function remaining(User $user): int
    {
        return $this->quota->textRemaining($this->quota->snapshot($user));
    }

    /** @param ?array{text: int, remaining: int} $snapshot */
    public function status(User $user, ?array $snapshot = null): array
    {
        $enabled = $this->enabled();

        return [
            'enabled' => $enabled,
            'remaining' => $enabled ? $this->quota->textRemaining($snapshot ?? $this->quota->snapshot($user)) : 0,
            'vision' => $enabled && (bool) config('social.ai.vision', true),
        ];
    }

    /**
     * Solo los campos del kit autorizados y redactados. El orden de redactar y
     * recortar evita que un correo o enlace partido pierda su coincidencia.
     *
     * @return array{identidad_marca?: array<string, string>}
     */
    public function brandContext(User $user, ?Brand $brand): array
    {
        if ($brand === null || (int) $brand->user_id !== (int) $user->id) {
            return [];
        }
        $kit = BrandKit::ownedBy($user)->where('brand_id', $brand->id)->first(['guidelines', 'voice']);
        $identity = [];
        foreach (['guidelines' => 2000, 'voice' => 1000] as $field => $maxLength) {
            $value = trim($this->redact((string) ($kit?->{$field} ?? '')));
            if ($value !== '') {
                $identity[$field] = mb_substr($value, 0, $maxLength);
            }
        }

        return $identity === [] ? [] : ['identidad_marca' => $identity];
    }

    /** @return list<string> */
    public function suggest(User $user, string $brief, ?Brand $brand = null, ?Network $network = null): array
    {
        $brief = trim($brief);
        if ($brief === '' || mb_strlen($brief) > self::MAX_BRIEF) {
            throw new PostValidationException(['brief' => ['Describe la idea en '.self::MAX_BRIEF.' caracteres como máximo.']]);
        }

        return $this->proposeText($user, AiTask::Suggest, 'brief', $brand, $network, ['idea' => $this->redact($brief)]);
    }

    /** @return list<string> */
    public function refine(User $user, string $text, string $goal, ?Brand $brand, ?Network $network): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_ADAPT) {
            throw new PostValidationException(['text' => ['Escribe hasta '.self::MAX_ADAPT.' caracteres antes de retocar el texto.']]);
        }

        $delimiters = $this->markerDelimiters($text);
        $restore = [];
        $safe = $this->scrub($text, $restore, $delimiters);

        return $this->proposeText($user, AiTask::Refine, 'text', $brand, $network, [
            'texto' => $safe, 'objetivo' => Prompts::GOALS[$goal],
        ], $delimiters, $restore, GeneratedMarkers::in($text));
    }

    /** @return list<string> */
    private function proposeText(User $user, AiTask $task, string $field, ?Brand $brand, ?Network $network, array $input, array $delimiters = [], array $restore = [], array $literal = []): array
    {
        $type = null;
        if ($network !== null) {
            foreach (ContentType::forNetwork($network) as $candidate) {
                if ($candidate->isOffered()) {
                    $type = $candidate;
                    break;
                }
            }
        }
        $rule = $type === null ? ['max' => 2200] : $this->validator->spec($type)['text'];
        $limit = $this->promptLimit($rule, $restore);
        if ($limit === null) {
            throw new PostValidationException([$field => [self::NO_TEXT_SPACE]]);
        }
        $data = $this->complete($user, $task, $field, Prompts::writing($task, $network !== null ? [$network->value] : [], $delimiters), [
            'marca' => mb_substr($this->redact($brand?->name ?? ''), 0, 120),
            'red' => $network?->value,
            'limite' => $limit,
        ] + $input + $this->brandContext($user, $brand), (int) config('social.ai.max_tokens', 1500));

        $max = $task === AiTask::Refine ? 1 : 3;
        $options = $data['options'] ?? null;
        if (array_keys($data) !== ['options'] || ! is_array($options) || ! array_is_list($options)) {
            throw new PostValidationException([$field => [ClaudeClient::INVALID]]);
        }

        $valid = [];
        $error = ClaudeClient::INVALID;
        foreach ($options as $option) {
            if (! is_array($option) || count($option) !== 2 || ! is_int($option['orden'] ?? null)
                || ! is_string($option['text'] ?? null) || trim($option['text']) === '') {
                continue;
            }
            $raw = $option['text'];
            if (($problem = $this->markerProblem($raw, array_keys($restore), $literal)) !== null) {
                $error = $problem;

                continue;
            }
            $text = trim(strtr($raw, $restore));
            $errors = $type !== null ? $this->validator->textErrors($type, $text) : (mb_strlen($text) > $rule['max'] ? ['El texto supera los 2200 caracteres.'] : []);
            if ($errors !== []) {
                $error = 'Ninguna propuesta cabe en el límite de texto. '.implode(' ', $errors);

                continue;
            }
            $valid[$text] = $text;
            if (count($valid) === $max) {
                break;
            }
        }
        if ($valid === []) {
            throw new PostValidationException([$field => [$error]]);
        }

        return array_values($valid);
    }

    /**
     * Propuesta de fecha y redes a partir de una frase en lenguaje natural (C-04c, D6). Devuelve UNA fecha en la zona horaria de la marca
     * y las redes mencionadas que la marca tiene conectadas; el usuario la confirma, esto nunca programa nada.
     *
     * Defensa frente a la inyeccion de prompt: la frase (redactada de emails, telefonos y enlaces) viaja como VALOR de un JSON dentro del
     * mensaje de usuario, el sistema la declara dato y la respuesta se valida con un esquema estricto (solo `datetime` y `networks`, formato
     * exacto, redes ofrecidas, fecha futura dentro de un rango): cualquier otra cosa se rechaza.
     *
     * @return array{scheduled_at: string, timezone: string, utc: string, label: string, networks: list<string>, ignored_networks: list<string>}
     *
     * @throws PostValidationException frase vacia/larga, IA desactivada, limite diario, fallo del servicio o respuesta no valida
     */
    public function proposeSchedule(User $user, Brand $brand, string $phrase): array
    {
        if (! $this->enabled()) {
            throw new PostValidationException(['phrase' => ['El asistente IA no está activado.']]);
        }

        $phrase = trim($phrase);
        if ($phrase === '' || mb_strlen($phrase) > self::MAX_PHRASE) {
            throw new PostValidationException(['phrase' => ['Escribe cuándo quieres publicar en '.self::MAX_PHRASE.' caracteres como máximo.']]);
        }

        $zone = $brand->timezone ?: 'UTC';
        $now = CarbonImmutable::now($zone);
        $offered = array_map(fn (Network $n) => $n->value, Network::offered());

        $data = $this->complete($user, AiTask::Schedule, 'phrase', Prompts::for(AiTask::Schedule), [
            'ahora' => $now->format('Y-m-d\TH:i'),
            'dia_semana' => $now->locale('es')->dayName,
            'zona_horaria' => $zone,
            'redes' => $offered,
            'frase' => $this->redact($phrase),
        ], 200);

        return $this->validatedProposal($data, $brand, $zone, $now, $offered);
    }

    /**
     * Respuesta estructurada del modelo a un briefing («3 publicaciones sobre X la semana que viene en Bluesky y LinkedIn») para el plan de contenido
     * (T-93): una sola llamada y una unidad de cuota (politica unica de la clase). Solo propone: `ContentPlanService` trata la respuesta como
     * dato no confiable (esquema estricto, fechas futuras, solo las cuentas ofrecidas, tope de elementos) y nada se crea sin confirmar.
     * Defensa frente a la inyeccion de prompt: el briefing (sin emails, telefonos ni enlaces; una fecha como «15-12-2026» se conserva) viaja
     * como VALOR de un JSON y el sistema lo declara dato. Al modelo solo le llegan el nombre de la marca, la zona horaria, el tope y, por
     * cuenta, su id y su red con el maximo de texto; nunca nombres de cuenta, publicaciones ni media.
     *
     * @param  list<array{account_id: int, content_type: ContentType, account: SocialAccount}>  $targets  cuentas ofrecidas (solo texto)
     *
     * @throws PostValidationException briefing vacio/largo, IA desactivada, limite diario o fallo del servicio
     */
    public function planContent(User $user, Brand $brand, string $briefing, array $targets, int $maxItems): array
    {
        if (! $this->enabled()) {
            throw new PostValidationException(['briefing' => ['El asistente IA no está activado.']]);
        }

        $briefing = trim($briefing);
        if ($briefing === '' || mb_strlen($briefing) > self::MAX_BRIEFING) {
            throw new PostValidationException(['briefing' => ['Describe el plan en '.self::MAX_BRIEFING.' caracteres como máximo.']]);
        }

        $zone = $brand->timezone ?: 'UTC';
        $now = CarbonImmutable::now($zone);
        $textMax = $this->planTextMax($targets, $maxItems);
        $tokens = min((int) config('social.ai.adapt_max_tokens', 8000), 300 + $maxItems * ($textMax + self::PLAN_ITEM_OVERHEAD));

        $networks = array_map(fn (array $t) => $t['content_type']->network()->value, $targets);

        return $this->complete($user, AiTask::Plan, 'briefing', Prompts::writing(AiTask::Plan, $networks), [
            'ahora' => $now->format('Y-m-d\TH:i'),
            'dia_semana' => $now->locale('es')->dayName,
            'zona_horaria' => $zone,
            'marca' => mb_substr($this->redact($brand->name), 0, 120),
            'max_elementos' => $maxItems,
            'maximo_texto' => $textMax,
            'cuentas' => array_map(fn (array $t) => [
                'id' => (string) $t['account_id'],
                'red' => $t['content_type']->network()->value,
                'maximo_caracteres' => $this->validator->spec($t['content_type'], null, $t['account'])['text']['max'],
            ], $targets),
            'briefing' => $this->redact($briefing),
        ] + $this->brandContext($user, $brand), $tokens, truncated: 'La respuesta del asistente se cortó por ser demasiado larga. Pide menos publicaciones o más breves.');
    }

    /**
     * Longitud maxima que se pide para cada texto de un plan: la mayor de las cuentas ofrecidas, con tope. Estimacion conservadora de la salida
     * (~1 token por caracter, por el CJK y los emojis, mas un margen por elemento): si `$maxItems` textos no caben en el tope de tokens se
     * acorta el texto pedido (minimo 40) en lugar de pedir algo que el proveedor cortaria.
     *
     * @param  list<array{account_id: int, content_type: ContentType, account: SocialAccount}>  $targets
     */
    public function planTextMax(array $targets, int $maxItems): int
    {
        $max = min(self::PLAN_TEXT_CAP, max(array_map(fn (array $t) => (int) $this->validator->spec($t['content_type'], null, $t['account'])['text']['max'], $targets)));

        return max(40, min($max, intdiv(max(0, (int) config('social.ai.adapt_max_tokens', 8000) - 300), $maxItems) - self::PLAN_ITEM_OVERHEAD));
    }

    /**
     * Version del texto para cada destino, en UNA llamada (una unidad de cuota). Cada version se valida contra la regla de texto de su
     * tipo de contenido: la que no cabe (longitud segun su modo de conteo, bytes o hashtags) se devuelve con su motivo y sin texto.
     * Defensa frente a la inyeccion de prompt: el texto (sin emails, telefonos ni enlaces, que se restauran al volver) viaja como VALOR de
     * un JSON, el sistema lo declara dato y la respuesta debe ser un objeto con exactamente las cuentas pedidas. Una version que pierde
     * (o inventa) un marcador de esos datos se rechaza: no se pierde un dato en silencio.
     *
     * Cuota: la politica unica de la clase (una respuesta inservible o rechazada version a version gasta el uso: la llamada ya se pago).
     *
     * @param  list<array{account_id: int, content_type: ContentType, account?: SocialAccount}>  $targets  `account`: sus limites propios (Mastodon) mandan sobre los del tipo.
     * @return list<array{account_id: int, text: ?string, error: ?string}>
     *
     * @throws PostValidationException texto vacio/largo, IA desactivada, limite diario, fallo del servicio o respuesta no valida
     */
    public function adapt(User $user, Brand $brand, string $text, array $targets): array
    {
        if (! $this->enabled()) {
            throw new PostValidationException(['text' => ['El asistente IA no está activado.']]);
        }

        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_ADAPT) {
            throw new PostValidationException(['text' => ['Escribe el texto común (hasta '.self::MAX_ADAPT.' caracteres) antes de adaptarlo.']]);
        }

        $delimiters = $this->markerDelimiters($text);
        $restore = [];
        $safe = $this->scrub($text, $restore, $delimiters);
        $literal = GeneratedMarkers::in($text);
        $results = [];
        $eligible = [];
        $destinations = [];
        foreach ($targets as $target) {
            $id = $target['account_id'];
            $type = $target['content_type'];
            $rule = $this->validator->spec($type, null, $target['account'] ?? null)['text'];
            $limit = $this->promptLimit($rule, $restore);
            $results[$id] = ['account_id' => $id, 'text' => null, 'error' => $limit === null ? self::NO_TEXT_SPACE : null];
            if ($limit !== null) {
                $eligible[$id] = $target;
                $destinations[] = ['id' => (string) $id, 'red' => $type->network()->value, 'tipo' => $type->label()] + $limit;
            }
        }
        if ($eligible === []) {
            return array_values($results);
        }

        $reply = $this->complete($user, AiTask::Adapt, 'text', Prompts::writing(AiTask::Adapt, array_column($destinations, 'red'), $delimiters), [
            'marca' => mb_substr($this->redact($brand->name), 0, 120),
            'texto' => $safe,
            'destinos' => $destinations,
        ] + $this->brandContext($user, $brand), $this->adaptTokens($text, $eligible));

        $versions = $this->parseVersions($reply, array_column($destinations, 'id'));
        if ($versions === null) {
            throw new PostValidationException(['text' => [ClaudeClient::INVALID]]);
        }

        foreach ($eligible as $id => $target) {
            $raw = $versions[$id];
            $version = trim(strtr($raw, $restore));
            $errors = ($problem = $this->markerProblem($raw, array_keys($restore), $literal)) !== null ? [$problem]
                : ($version === '' ? ['El asistente no devolvió texto para esta red.'] : $this->validator->textErrors($target['content_type'], $version, $target['account'] ?? null));
            $results[$id]['text'] = $errors === [] ? $version : null;
            $results[$id]['error'] = $errors === [] ? null : implode(' ', $errors);
        }

        return array_values($results);
    }

    /** Ajusta el límite al tamaño de los marcadores y detecta si los datos originales ya lo ocupan. */
    private function promptLimit(array $rule, array $restore): ?array
    {
        $count = $rule['count'] ?? 'chars';
        $chars = $bytes = $markerChars = $markerBytes = 0;
        foreach ($restore as $marker => $original) {
            $chars += TextLength::count($original, $count, $rule['url_length'] ?? null);
            $bytes += strlen($original);
            $markerChars += TextLength::count($marker, $count);
            $markerBytes += strlen($marker);
        }
        if ($chars >= $rule['max'] || (isset($rule['max_bytes']) && $bytes >= $rule['max_bytes'])) {
            return null;
        }

        return array_filter([
            'maximo' => ($rule['max'] - $chars + $markerChars).' '.match ($count) {
                'graphemes' => 'grafemas',
                'threads' => 'caracteres (cada emoji cuenta sus bytes)',
                'mastodon' => 'caracteres (cada enlace cuenta '.($rule['url_length'] ?? TextLength::MASTODON_URL_LENGTH).')',
                default => 'caracteres',
            },
            'maximo_bytes' => isset($rule['max_bytes']) ? $rule['max_bytes'] - $bytes + $markerBytes : null,
            'maximo_hashtags' => $rule['max_hashtags'] ?? null,
        ], fn ($value) => $value !== null);
    }

    /** Tokens de salida: lo que cabe en cada red (acotado por la longitud del texto de entrada) sumado, con tope en `social.ai.adapt_max_tokens`. */
    private function adaptTokens(string $text, array $targets): int
    {
        $total = 150;
        foreach ($targets as $target) {
            $max = (int) $this->validator->spec($target['content_type'], null, $target['account'] ?? null)['text']['max'];
            $total += (int) ceil(min($max, max(300, 2 * mb_strlen($text))) / 2) + 30;
        }

        return min($total, (int) config('social.ai.adapt_max_tokens', 8000));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>|null una cadena por cada id pedido (y ninguna otra cosa), o null si la respuesta no cumple el esquema
     */
    private function parseVersions(array $data, array $ids): ?array
    {
        if (array_keys($data) !== ['versions'] || ! is_array($data['versions']) || ! array_is_list($data['versions'])) {
            return null;
        }

        $versions = [];
        foreach ($data['versions'] as $row) {
            if (! is_array($row) || count($row) !== 2 || ! is_string($row['id'] ?? null) || ! is_string($row['text'] ?? null)
                || ! in_array($row['id'], $ids, true) || array_key_exists($row['id'], $versions)) {
                return null;
            }
            $versions[$row['id']] = $row['text'];
        }

        return count($versions) === count($ids) ? $versions : null;
    }

    /** Explica por qué la propuesta no conserva los datos originales. */
    private function markerProblem(string $version, array $expected, array $literal): ?string
    {
        $found = GeneratedMarkers::in($version);
        if (array_diff($found, $expected, $literal) !== [] || PrivateText::contains($version)) {
            return 'La versión contiene un enlace, correo o teléfono que no está en tu texto.';
        }
        foreach (array_count_values($found) as $marker => $count) {
            if ($count > max(1, count(array_keys($literal, $marker, true)))) {
                return 'Un enlace, correo o teléfono de tu texto aparece más de una vez en la propuesta.';
            }
        }
        if (array_diff($expected, $found) !== []) {
            return 'La versión omite un enlace, correo o teléfono de tu texto; no se propone para no perder ese dato.';
        }

        return null;
    }

    /**
     * Delimitadores de los marcadores que no aparecen ya en el texto del usuario: si el usuario escribe «[email3]», el modelo lo repetiria y
     * se confundiria con un marcador del servidor (y se rechazarian todas las versiones).
     *
     * @return array{0: string, 1: string}
     *
     * @throws PostValidationException si el texto usa todos los delimitadores posibles
     */
    private function markerDelimiters(string $text): array
    {
        $markers = GeneratedMarkers::in($text);
        foreach (GeneratedMarkers::DELIMITERS as $d) {
            if (! array_any($markers, fn (string $marker) => str_starts_with($marker, $d[0]))) {
                return $d;
            }
        }

        throw new PostValidationException(['text' => ['El texto contiene marcas reservadas del asistente (como «[enlace1]»). Quítalas y vuelve a intentarlo.']]);
    }

    /**
     * Quita emails, enlaces y telefonos en UNA pasada y con prioridad para el enlace (una URL nunca se trocea, aunque lleve un correo dentro).
     * Sin `$restore` los cambia por «[enlace]»; con el, por marcadores numerados («[enlace1]») que guarda en `$restore` (marcador => original)
     * para restaurarlos en la version devuelta en lugar de entregar un texto con «[enlace]» donde iba el enlace real.
     *
     * @param  array<string, string>|null  $restore
     * @param  array{0: string, 1: string}  $d
     */
    private function scrub(string $text, ?array &$restore = null, array $d = ['[', ']']): string
    {
        return PrivateText::replace($text, function (string $original, string $label) use (&$restore, $d): string {
            if ($restore === null) {
                return '['.$label.']';
            }
            $marker = $d[0].$label.(count($restore) + 1).$d[1];
            $restore[$marker] = $original;

            return $marker;
        });
    }

    /**
     * Reserva una unidad y devuelve los datos decodificados para que cada función valide su respuesta.
     */
    public function complete(User $user, AiTask $task, string $field, string $system, array $input, int $maxTokens, ?string $truncated = null): array
    {
        if (! $this->enabled()) {
            throw new PostValidationException([$field => ['El asistente IA no está activado.']]);
        }
        $content = $task === AiTask::Alt ? $input : json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $reservation = $this->consume($user, $field);
        try {
            return $this->claude->request($task, $system, $content, $maxTokens, $truncated);
        } catch (ClaudeException $e) {
            if ($e->httpRejected) {
                $this->refund($reservation);
            }

            throw new PostValidationException([$field => [$e->getMessage()]]);
        }
    }

    /**
     * Esquema estricto de la respuesta del modelo: JSON con exactamente `datetime` (YYYY-MM-DDTHH:MM[:SS], hora local sin zona) y
     * `networks` (lista de redes ofrecidas); la fecha, futura y como mucho a `social.ai.schedule_max_days` dias, y existente en la zona.
     *
     * @param  list<string>  $offered
     * @return array{scheduled_at: string, timezone: string, utc: string, label: string, networks: list<string>, ignored_networks: list<string>}
     */
    private function validatedProposal(array $data, Brand $brand, string $zone, CarbonImmutable $now, array $offered): array
    {
        $invalid = fn (string $why = 'No he podido entender esa fecha. Prueba con algo como «el viernes a las 18».') => new PostValidationException(['phrase' => [$why]]);

        if (count($data) !== 2 || ! array_key_exists('datetime', $data) || ! array_key_exists('networks', $data)) {
            throw $invalid();
        }

        $datetime = $data['datetime'];
        if (! is_string($datetime) || ! preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::00)?$/', $datetime, $m)) {
            throw $invalid();
        }

        if (! is_array($data['networks']) || ! array_is_list($data['networks'])) {
            throw $invalid();
        }
        foreach ($data['networks'] as $network) {
            // Cualquier valor que no sea un nombre de red conocido invalida la respuesta (una red conocida pero apagada aqui se ignora luego).
            if (! is_string($network) || Network::tryFrom($network) === null) {
                throw $invalid();
            }
        }

        $local = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $m[1].'T'.$m[2], $zone);
        if ($local !== false && $local->format('Y-m-d\TH:i') === $m[1].'T'.$m[2] && $this->isRepeatedHour($local)) {
            // Decision (spec.md, fila «ambigua o imposible»): la hora repetida del cambio de hora (02:30 del 31-10 en Madrid) se RECHAZA con un
            // mensaje en lugar de adivinar la pasada: el usuario elige otra hora y no hay forma de que la publicacion salga una hora antes de lo esperado.
            throw $invalid('Esa hora se repite en tu zona horaria por el cambio de hora y no sé a cuál te refieres. Elige otra hora.');
        }
        if ($local === false || $local->format('Y-m-d\TH:i') !== $m[1].'T'.$m[2]) {
            // PHP normaliza una hora inexistente (cambio de hora) a la siguiente: se detecta porque no vuelve igual.
            $existsAsDate = $local !== false && $local->format('Y-m-d') === $m[1];
            throw $invalid($existsAsDate
                ? 'Esa hora no existe en tu zona horaria por el cambio de hora. Elige otra hora.'
                : 'No he podido entender esa fecha. Prueba con algo como «el viernes a las 18».');
        }

        if ($local->lte($now)) {
            throw $invalid('La fecha propuesta ya ha pasado. Indica una fecha futura.');
        }
        if ($local->gt($now->addDays((int) config('social.ai.schedule_max_days', 365)))) {
            throw $invalid('La fecha propuesta queda a más de un año. Indica una fecha más cercana.');
        }

        // Redes conectadas (cuenta activa) en la marca y ofrecidas por esta instalacion; el resto se avisa y no se aplica.
        $connected = SocialAccount::ownedBy($brand->user_id)->where('brand_id', $brand->id)
            ->where('status', SocialAccount::STATUS_ACTIVE)->pluck('network')
            ->map(fn ($n) => $n instanceof Network ? $n->value : (string) $n)->unique()->all();

        $networks = [];
        $ignored = [];
        foreach (array_values(array_unique($data['networks'])) as $network) {
            if (in_array($network, $offered, true) && in_array($network, $connected, true)) {
                $networks[] = $network;
            } else {
                $ignored[] = $network;
            }
        }

        return [
            'scheduled_at' => $local->format('Y-m-d\TH:i'),
            'timezone' => $zone,
            'utc' => $local->utc()->format('Y-m-d\TH:i:s\Z'),
            'label' => $local->locale('es')->isoFormat('dddd, D [de] MMMM [de] YYYY, HH:mm'),
            'networks' => $networks,
            'ignored_networks' => $ignored,
        ];
    }

    /**
     * ¿La hora local ocurre dos veces (fin del horario de verano)? Se mira con las transiciones reales de la zona (cubre cambios de
     * 30 min como Lord_Howe): es ambigua si mas de un desfase UTC de la zona alrededor de esa hora la hace valida.
     */
    private function isRepeatedHour(CarbonImmutable $local): bool
    {
        $zone = $local->getTimezone();
        $wall = CarbonImmutable::parse($local->format('Y-m-d H:i:s'), 'UTC')->getTimestamp();
        $offsets = [$zone->getOffset(new \DateTimeImmutable('@'.($wall - 86400)))];
        foreach ($zone->getTransitions($wall - 2 * 86400, $wall + 2 * 86400) as $t) {
            $offsets[] = $t['offset'];
        }

        $valid = 0;
        foreach (array_unique($offsets) as $offset) {
            if ($zone->getOffset(new \DateTimeImmutable('@'.($wall - $offset))) === $offset) {
                $valid++;
            }
        }

        return $valid > 1;
    }

    /** Quita emails, telefonos y enlaces del brief: no se envian a un tercero. */
    public function redact(string $brief): string
    {
        return $this->scrub($brief);
    }

    /**
     * Reserva antes de llamar al proveedor. La fila de usuario también serializa
     * el alta de trabajos de imagen; las llamadas de red se hacen tras el commit.
     *
     * @return array{user: User, day: string} reserva, para devolverla si el proveedor la rechaza
     */
    private function consume(User $user, string $field = 'brief'): array
    {
        return DB::transaction(function () use ($user, $field): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $at = CarbonImmutable::now('UTC');
            $snapshot = $this->quota->snapshot($user, $at);
            if ($this->quota->textRemaining($snapshot) < 1) {
                $message = $snapshot['text'] >= (int) config('social.ai.daily_limit', 20)
                    ? 'Has alcanzado el límite diario de sugerencias.'
                    : 'Has alcanzado tu cuota diaria de IA compartida entre texto e imágenes.';
                throw new PostValidationException([$field => [$message]]);
            }

            $day = $at->toDateString();
            DailyQuota::add(AiDailyQuota::textCounter($user), $day, 1);
            DailyQuota::add(AiDailyQuota::GLOBAL_COUNTER, $day, 1);
            $global = (int) config('social.ai.global_daily_limit', 0);
            // La excepcion deshace la transaccion y, con ella, las dos reservas.
            if ($global > 0 && DailyQuota::used(AiDailyQuota::GLOBAL_COUNTER, $day) > $global) {
                throw new PostValidationException([$field => ['Se alcanzó el límite diario del asistente. Inténtalo mañana.']]);
            }

            return ['user' => $user, 'day' => $day];
        });
    }

    /** @param array{user: User, day: string} $reservation */
    private function refund(array $reservation): void
    {
        DailyQuota::refund(AiDailyQuota::textCounter($reservation['user']), $reservation['day'], 1);
        DailyQuota::refund(AiDailyQuota::GLOBAL_COUNTER, $reservation['day'], 1);
    }
}
