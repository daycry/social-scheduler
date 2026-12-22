<?php

namespace App\Jobs;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Data\PublishRequest;
use App\Connectors\Data\PublishResult;
use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\PublishException;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\SupersededPassException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Exceptions\UnverifiablePublishException;
use App\Connectors\Support\StepBudget;
use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PublishAttempt;
use App\Models\SocialAccount;
use App\Services\CredentialRenewal;
use App\Services\Posts\PostTransitions;
use App\Services\PublishOutcomes;
use App\Services\PublishRequestFactory;
use App\Services\QuotaPolicy;
use App\Services\SocialAccountService;
use App\Services\YouTubeDataService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publica UN destino. Garantias (CA-06/CA-07):
 *  - Unico por destino (`ShouldBeUnique`) y, ademas, reclama la fila con `lockForUpdate`: pasa a `publicando`
 *    y se PERSISTE antes de llamar a la red; dos workers no publican a la vez.
 *  - Antes de cualquier reintento (o si ya hay referencia externa) consulta el estado externo
 *    (`Publisher::findPublished`) y solo publica si la red no tiene constancia: sin duplicados tras un timeout.
 *  - Los errores se clasifican: transitorio (vuelve a `programada` con backoff; el despachador lo relanza),
 *    permanente (`fallida` con motivo), cuota (se aplaza) y credenciales (conserva la publicacion).
 *  - Un fallo inesperado deja el destino `publicando`; `PublishRecovery` lo retoma pasado `stuck_after_minutes`.
 *
 * Presupuesto de tiempo: $timeout (110 s) < `--timeout` del worker (120 s) < `retry_after` de la cola (180 s).
 */
class PublishPostTarget implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 110;

    /** Solo cubre cortes de infraestructura; los reintentos de negocio los gestiona el estado del destino. */
    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [30];

    public int $uniqueFor = 600;

    /** Nota del destino cuando lo que se iba a publicar tras una edicion ya habia salido en el intento anterior. */
    public const EDIT_NOT_APPLIED = 'La edición no se aplicó: la publicación anterior ya había salido en la red.';

    public function __construct(public readonly int $targetId)
    {
        $this->onQueue((string) config('queue.map.publish'));
    }

    public function uniqueId(): string
    {
        return (string) $this->targetId;
    }

    public function handle(
        ConnectorRegistry $connectors,
        PublishOutcomes $outcomes,
        PublishRequestFactory $requests,
        SocialAccountService $accounts,
        PostTransitions $transitions,
        QuotaPolicy $quota,
        CredentialRenewal $renewal,
    ): void {
        $claim = $this->claim($outcomes, $transitions);

        if ($claim === null) {
            return; // ya publicada, en vuelo en otro worker, aplazada o replanificada
        }

        [$target, $attempt, $exhausted] = $claim;

        $account = $target->social_account_id ? SocialAccount::withoutUserScope()->find($target->social_account_id) : null;

        if (! $account || $account->status === SocialAccount::STATUS_DISCONNECTED) {
            $outcomes->failed($target, 'cuenta_no_disponible', 'La cuenta de destino se desconectó o se eliminó antes de publicar. Vuelve a conectarla y reprograma la publicación.', $attempt);

            return;
        }

        if (! $account->isActive()) {
            $outcomes->awaitingReconnection($target, 'La cuenta necesita reconectarse; la publicación se conserva y se enviará al reconectar.', $attempt);

            return;
        }

        $publisher = $connectors->publisherFor($target->network);

        if (! $publisher) {
            $outcomes->failed($target, 'red_no_soportada', "Aún no se puede publicar en {$target->network->label()}.", $attempt);

            return;
        }

        $budget = StepBudget::start();

        try {
            $result = $renewal->attempt($account, fn (bool $renewed): ?PublishResult => $this->send($publisher, $account, $requests, $outcomes, $target, $attempt, $budget, $exhausted, $renewed), $budget);
            if ($result === null) {
                return;
            }

            YouTubeDataService::whileAuthorized($account, fn () => $this->apply($outcomes, $target, $attempt, $result));
        } catch (SupersededPassException) {
            Log::notice('publish.superseded', ['target_id' => $target->id]);
        } catch (ReconnectRequiredException $e) {
            YouTubeDataService::whileAuthorized($account, fn () => $this->requireReconnection($accounts, $outcomes, $account, $target, $attempt, $e->getMessage()));
        } catch (QuotaExceededException $e) {
            YouTubeDataService::whileAuthorized($account, fn () => $quota->apply($target, $e, $attempt));
        } catch (PermanentPublishException $e) {
            $this->rememberDoubt($target, $e);
            YouTubeDataService::whileAuthorized($account, fn () => $outcomes->failed($target, $e->errorCode ?? 'rechazada', $e->getMessage(), $attempt));
        } catch (TransientPublishException|ConnectorException $e) {
            $this->rememberDoubt($target, $e);
            YouTubeDataService::whileAuthorized($account, fn () => $outcomes->transient($target, $e->getMessage(), $e instanceof TransientPublishException ? $e->errorCode : null, $attempt));
        } catch (Throwable $e) {
            // Inesperado: no se reintenta en caliente (podria duplicar). Queda `publicando` y lo recupera
            // PublishRecovery, que consulta la red antes de volver a publicar.
            report($e);
            Log::error('publish.unexpected_error', ['target_id' => $target->id, 'exception' => $e::class]);
        }
    }

    /**
     * Publica el destino, comprobando antes en la red lo que pudo salir. Devuelve `null` si el destino ya ha quedado cerrado aqui.
     *
     * Con `$renewed` es la segunda vuelta de la misma pasada, con credenciales nuevas: parte de lo que la primera dejo guardado.
     */
    private function send(Publisher $publisher, SocialAccount $account, PublishRequestFactory $requests, PublishOutcomes $outcomes, PostTarget $target, PublishAttempt $attempt, StepBudget $budget, bool $exhausted, bool $renewed): ?PublishResult
    {
        if ($renewed) {
            $target->refresh();
        }
        $request = $requests->make($target, $account, $budget);
        $result = null;

        // Edicion tras un intento ambiguo: antes de publicar lo nuevo se comprueba si lo VIEJO ya salio (sin duplicar).
        $reconcile = $target->progress['reconcile'] ?? null;
        if (is_array($reconcile)) {
            if ($this->reconcile($publisher, $account, $requests, $outcomes, $target, $attempt, $request, $reconcile)) {
                return null;
            }

            if (! YouTubeDataService::whileAuthorized($account, fn () => $target->forceFill(['progress' => null])->save())) {
                return null;
            }
        }

        // Idempotencia: si ya hubo un intento (o una referencia externa), la red manda.
        if ($renewed || $exhausted || $target->attempts > 1 || $target->delivery_uncertain || $target->external_reference !== null) {
            try {
                $result = $publisher->findPublished($account, $request);
            } catch (UnverifiablePublishException $e) {
                if ($exhausted || $target->delivery_uncertain || $target->external_reference !== null || $request->progress !== []) {
                    throw $e;
                }
                // Los intentos anteriores se rechazaron antes de enviar nada: no hay nada que duplicar.
            }
        }

        if ($exhausted && $result === null) {
            // Colgado en el ultimo intento y la red no tiene constancia: ahora si, fallo definitivo.
            $outcomes->failed($target, 'reintentos_agotados', 'La publicación se quedó colgada varias veces y se dio por fallida.', $attempt);

            return null;
        }

        return $result ?? $publisher->publish($account, $request);
    }

    /** Un error que no descarta el envio marca el destino; la marca sobrevive a cualquier error posterior (solo la quita publicar o comprobar). */
    private function rememberDoubt(PostTarget $target, ConnectorException $e): void
    {
        if (! $e instanceof PublishException || $e->mayHaveBeenSent()) {
            PostTarget::withoutUserScope()->whereKey($target->id)->update(['delivery_uncertain' => true]);
        }
    }

    /**
     * Reconcilia el intento previo a una edicion. Devuelve `true` si la red ya tenia el contenido viejo (el destino queda
     * `publicada`/`procesando` con la nota «la edicion no se aplico») y `false` si no hay constancia (se limpia el marcador y se publica).
     * Si la red rechaza la consulta no se sabe: no se publica y decide el usuario.
     *
     * @param  array<string, mixed>  $reconcile
     */
    private function reconcile(Publisher $publisher, SocialAccount $account, PublishRequestFactory $requests, PublishOutcomes $outcomes, PostTarget $target, PublishAttempt $attempt, PublishRequest $request, array $reconcile): bool
    {
        try {
            $found = $publisher->findPublished($account, $requests->makeReconcile($request, $reconcile));
        } catch (PermanentPublishException $e) {
            throw $e instanceof UnverifiablePublishException ? $e : new UnverifiablePublishException($target->network->label(), $e->getMessage(), $e);
        }

        $sent = $found !== null && ($found->isPublished() || ($found->isProcessing() && ! ($found->raw['not_published'] ?? false)));

        if (! $sent) {
            return false;
        }

        $note = self::EDIT_NOT_APPLIED.($found->note !== null ? ' '.$found->note : '');
        Log::notice('publish.reconciled_before_edit', ['target_id' => $target->id, 'status' => $found->status]);

        YouTubeDataService::whileAuthorized($account, function () use ($found, $outcomes, $target, $attempt, $note) {
            if ($found->isPublished()) {
                $outcomes->published($target, PublishResult::published((string) $found->externalId, $found->url, $found->raw, $note, ($found->progress ?? []) + ['reconciled' => true]), $attempt);
            } else {
                $this->startPolling($outcomes, $target, PublishResult::processing((string) $found->reference, $found->raw, $found->progress ?? ['reconciled' => true]), $attempt);
                PostTarget::withoutUserScope()->whereKey($target->id)->update(['status_note' => mb_substr($note, 0, 300)]);
            }
        });

        return true;
    }

    /**
     * Reclama el destino de forma atomica. Devuelve [destino, intento] o null si no hay nada que hacer.
     *
     * El tercer elemento es `true` cuando el destino se quedo colgado en el ultimo intento permitido: no se publica
     * otra vez, solo se consulta la red (`findPublished`) antes de darlo por fallido.
     *
     * @return array{0: PostTarget, 1: PublishAttempt, 2: bool}|null
     */
    private function claim(PublishOutcomes $outcomes, PostTransitions $transitions): ?array
    {
        return DB::transaction(function () use ($outcomes, $transitions): ?array {
            $exhausted = false;
            $target = PostTarget::withoutUserScope()->lockForUpdate()->find($this->targetId);
            $post = $target ? Post::withoutUserScope()->find($target->post_id) : null;

            if (! $target || ! $post) {
                return null;
            }

            // Defensas de T-19 (valen para cualquier entrada: cola, API, MCP, reintento): un destino manual nunca se envia a la red y un
            // post que requiere aprobacion no se publica hasta estar aprobado.
            if ($target->manual || ! $post->isPublishable()) {
                return null;
            }

            if ($target->status === PostStatus::Scheduled) {
                if ($post->scheduled_at === null || $post->scheduled_at->isFuture() || ($target->next_attempt_at && $target->next_attempt_at->isFuture())) {
                    return null;
                }

                $target = $transitions->transition($target, PostStatus::Publishing, ['attempts' => $target->attempts + 1]);
            } elseif ($target->status === PostStatus::Publishing) {
                // En vuelo en otro worker: no tocar. Colgado: se retoma como un reintento mas.
                $stuckAfter = (int) config('publishing.stuck_after_minutes', 10);
                if ($target->started_at && $target->started_at->gt(now()->subMinutes($stuckAfter))) {
                    return null;
                }

                $exhausted = $target->attempts >= (int) config('publishing.max_attempts', 4);
                // El worker murio con el intento abierto: no se sabe si llego a enviar.
                $target->forceFill(['delivery_uncertain' => true, 'started_at' => now()] + ($exhausted ? [] : ['attempts' => $target->attempts + 1]))->save();
            } else {
                return null;
            }

            return [$target, $outcomes->startAttempt($target), $exhausted];
        });
    }

    private function apply(PublishOutcomes $outcomes, PostTarget $target, PublishAttempt $attempt, PublishResult $result): void
    {
        match (true) {
            $result->isPublished() => $outcomes->published($target, $result, $attempt),
            $result->isProcessing() => $this->startPolling($outcomes, $target, $result, $attempt),
            default => $outcomes->failed($target, 'rechazada', $result->message ?? 'La red rechazó la publicación.', $attempt),
        };
    }

    private function startPolling(PublishOutcomes $outcomes, PostTarget $target, PublishResult $result, PublishAttempt $attempt): void
    {
        $target = $outcomes->processing($target, $result, $attempt);

        dispatch(PollPublishStatus::for($target)->delay(now()->addSeconds((int) config('publishing.poll_interval_seconds', 30))));
    }

    private function requireReconnection(SocialAccountService $accounts, PublishOutcomes $outcomes, SocialAccount $account, PostTarget $target, PublishAttempt $attempt, string $reason): void
    {
        $accounts->flagReconnection($account, $reason);
        $outcomes->awaitingReconnection($target, $reason, $attempt);
    }
}
