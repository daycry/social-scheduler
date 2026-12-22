<?php

namespace App\Services;

use App\Connectors\Data\PublishResult;
use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PublishException;
use App\Connectors\Google\YouTubeResumableUpload;
use App\Connectors\Network;
use App\Enums\FirstCommentStatus;
use App\Enums\PostStatus;
use App\Jobs\PostFirstComment;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\User;
use App\Notifications\PublishFailed;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Unico punto donde un destino cambia de estado como consecuencia de publicar o sondear. Cada salida
 * deja una fila en `publish_attempts` y pasa por `PostService::transition` (estados validados).
 */
class PublishOutcomes
{
    /** Claves de `progress` con URLs firmadas de subida (Pinterest `pinterest_upload`, TikTok `upload_url`, LinkedIn `linkedin_upload`, YouTube `youtube_session`). */
    private const SENSITIVE_PROGRESS_KEYS = ['pinterest_upload', 'upload_url', 'linkedin_upload', YouTubeResumableUpload::SESSION];

    public function __construct(private readonly PostService $posts) {}

    /** Abre el intento n-esimo (historial). */
    public function startAttempt(PostTarget $target): PublishAttempt
    {
        $attempt = new PublishAttempt([
            'post_target_id' => $target->id,
            'attempt_no' => $target->attempts,
            'outcome' => PublishAttempt::OUTCOME_STARTED,
            'started_at' => now(),
        ]);
        $attempt->user_id = $target->user_id;
        $attempt->save();

        return $attempt;
    }

    public function published(PostTarget $target, PublishResult $result, ?PublishAttempt $attempt = null): PostTarget
    {
        $this->close($attempt, PublishAttempt::OUTCOME_PUBLISHED);

        // Primer comentario (C-01b): unico punto de entrada, asi que cubre los tres caminos a `publicada`. Queda `pendiente`
        // en la misma transaccion que la publicacion y el job se encola al confirmarla; su fallo nunca degrada el destino.
        $wantsComment = trim((string) $target->first_comment) !== '' && $target->first_comment_external_id === null;

        $published = $this->posts->transition($target, PostStatus::Published, [
            'external_id' => $result->externalId,
            'external_url' => $result->url,
            'external_reference' => $result->reference ?? $target->external_reference,
            'status_note' => $result->note !== null ? mb_substr($result->note, 0, 300) : null,
        ] + $this->verificationTime($target)
          + ($result->progress !== null ? ['progress' => $result->progress] : [])
          + ($wantsComment ? ['first_comment_status' => FirstCommentStatus::Pending, 'first_comment_attempts' => 0, 'first_comment_error' => null, 'first_comment_at' => null] : []));

        if ($wantsComment) {
            DB::afterCommit(fn () => PostFirstComment::dispatch($published->id));
        }

        return $published;
    }

    /** Publicacion asincrona en la red: se sondea hasta que termine. */
    public function processing(PostTarget $target, PublishResult $result, ?PublishAttempt $attempt = null): PostTarget
    {
        $this->close($attempt, PublishAttempt::OUTCOME_PROCESSING);

        return $this->posts->transition($target, PostStatus::Processing, [
            'external_reference' => $result->reference,
            'next_attempt_at' => now()->addSeconds((int) config('publishing.poll_interval_seconds', 30)),
        ] + $this->verificationTime($target)
          + ($result->progress !== null ? ['progress' => $result->progress] : []));
    }

    /**
     * Aun en proceso tras un sondeo: reprograma el siguiente y guarda el avance del paso (referencia/progreso).
     *
     * @param  array<string, mixed>  $extra  Campos a fijar a la vez (espera por cuota o reconexion).
     */
    public function stillProcessing(PostTarget $target, ?PublishResult $result = null, array $extra = []): PostTarget
    {
        if ($result?->reference !== null) {
            $extra += ['external_reference' => $result->reference];
        }
        if ($result?->progress !== null) {
            $extra += ['progress' => $result->progress];
        }
        if ($extra !== []) {
            $extra += $this->verificationTime($target);
        }

        return $this->posts->transition($target, PostStatus::Processing, $extra + [
            'next_attempt_at' => now()->addSeconds((int) config('publishing.poll_interval_seconds', 30)),
        ]);
    }

    /** Error transitorio: vuelve a `programada` con espera creciente, o falla si se agotaron los intentos. */
    public function transient(PostTarget $target, string $message, ?string $code, ?PublishAttempt $attempt = null): PostTarget
    {
        $this->close($attempt, PublishAttempt::OUTCOME_TRANSIENT, $code, $message);

        return $this->retry($target, $target->attempts, $message, $code, fn (array $wait) => $this->posts->transition($target, PostStatus::Scheduled, $wait + $this->verificationTime($target)));
    }

    /**
     * La creacion de la publicacion fallo durante un sondeo: misma espera y mismo tope que `transient()`, contando las creaciones enviadas. El
     * destino sigue `procesando`, porque lo ya subido vale, y el plazo del sondeo empieza de nuevo para que la espera no lo agote.
     */
    public function creationFailed(PostTarget $target, int $creations, string $message, ?string $code): PostTarget
    {
        return $this->retry($target, $creations, $message, $code, fn (array $wait) => $this->stillProcessing($target, null, $wait + ['started_at' => now()]));
    }

    /** @param  Closure(array<string, mixed>): PostTarget  $wait */
    private function retry(PostTarget $target, int $attempts, string $message, ?string $code, Closure $wait): PostTarget
    {
        if ($attempts >= (int) config('publishing.max_attempts', 4)) {
            return $this->failed($target, 'reintentos_agotados', 'No se pudo publicar tras '.$attempts.' intentos: '.$message);
        }

        $backoff = (array) config('publishing.backoff_seconds', [60]);
        $seconds = (int) ($backoff[min($attempts, count($backoff)) - 1] ?? end($backoff));

        return $wait([
            'next_attempt_at' => now()->addSeconds(max(1, $seconds)),
            'error_code' => $code ?? 'transitorio',
            'error_message' => mb_substr($message, 0, 500),
        ]);
    }

    /** Un error que no descarta el envio marca el destino; la marca sobrevive a cualquier error posterior (solo la quita publicar o comprobar). */
    public function rememberDoubt(PostTarget $target, ConnectorException $e): void
    {
        if (! $e instanceof PublishException || $e->mayHaveBeenSent()) {
            PostTarget::withoutUserScope()->whereKey($target->id)->update(['delivery_uncertain' => true]);
        }
    }

    /** Cuota agotada: se aplaza hasta `$retryAt` (el intento no cuenta). */
    public function quota(PostTarget $target, string $message, CarbonInterface $retryAt, ?PublishAttempt $attempt = null): PostTarget
    {
        $this->close($attempt, PublishAttempt::OUTCOME_QUOTA, 'cuota', $message);

        return $this->posts->transition($target, PostStatus::Scheduled, [
            'attempts' => max(0, $target->attempts - 1),
            'next_attempt_at' => $retryAt,
            'error_code' => 'cuota',
            'error_message' => mb_substr($message, 0, 500),
        ] + $this->verificationTime($target));
    }

    /** Credenciales invalidas: la publicacion se conserva, `programada`, hasta reconectar la cuenta. */
    public function awaitingReconnection(PostTarget $target, string $message, ?PublishAttempt $attempt = null): PostTarget
    {
        $this->close($attempt, PublishAttempt::OUTCOME_TRANSIENT, 'reconexion', $message);

        return $this->posts->transition($target, PostStatus::Scheduled, [
            'attempts' => max(0, $target->attempts - 1),
            'next_attempt_at' => null,
            'error_code' => 'reconexion',
            'error_message' => mb_substr($message, 0, 500),
        ] + $this->verificationTime($target));
    }

    /** Fallo definitivo con motivo legible. */
    public function failed(PostTarget $target, string $code, string $message, ?PublishAttempt $attempt = null): PostTarget
    {
        $this->close($attempt, PublishAttempt::OUTCOME_PERMANENT, $code, $message);

        $failed = $this->posts->transition($target, PostStatus::Failed, [
            'error_code' => $code,
            'error_message' => mb_substr($message, 0, 500),
            'next_attempt_at' => null,
        ] + $this->verificationTime($target) + $this->scrubbedProgress($target));

        $this->notifyFailure($failed, $message);

        return $failed;
    }

    private function verificationTime(PostTarget $target): array
    {
        return $target->network === Network::YouTube ? ['youtube_verified_at' => now()] : [];
    }

    /**
     * Un destino en `fallida` no necesita las URLs prefirmadas de subida (credenciales temporales, CWE-312): se quitan de su `progress`
     * por cualquier camino de fallo (permanente, reintentos agotados, colgado). El resto del progreso se conserva.
     *
     * @return array{progress?: array<string, mixed>}
     */
    private function scrubbedProgress(PostTarget $target): array
    {
        // Los conectores guardan el progreso directamente en la fila: el modelo que trae el trabajo puede no tener el ultimo.
        $progress = PostTarget::withoutUserScope()->find($target->id)?->progress;
        if (! is_array($progress)) {
            return [];
        }
        $clean = array_diff_key($progress, array_flip(self::SENSITIVE_PROGRESS_KEYS));

        return $clean === $progress ? [] : ['progress' => $clean];
    }

    /** Avisa al usuario (in-app + email) UNA vez: solo se llega aqui en la transicion a `fallida`. */
    private function notifyFailure(PostTarget $target, string $message): void
    {
        try {
            User::find($target->user_id)?->notify(new PublishFailed($target, $message));
        } catch (Throwable $e) {
            // El aviso nunca debe impedir que el estado quede registrado.
            report($e);
            Log::error('publish.failure_notification_failed', ['target_id' => $target->id, 'exception' => $e::class]);
        }
    }

    private function close(?PublishAttempt $attempt, string $outcome, ?string $code = null, ?string $message = null): void
    {
        $attempt?->forceFill([
            'outcome' => $outcome,
            'error_code' => $code,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'finished_at' => now(),
        ])->save();
    }
}
