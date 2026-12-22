<?php

namespace App\Jobs;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Contracts\StatusPoller;
use App\Connectors\Data\PublishRequest;
use App\Connectors\Data\PublishResult;
use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PermanentPublishException;
use App\Connectors\Exceptions\QuotaExceededException;
use App\Connectors\Exceptions\ReconnectRequiredException;
use App\Connectors\Exceptions\SupersededPassException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Support\StepBudget;
use App\Enums\PostStatus;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Services\CredentialRenewal;
use App\Services\PublishOutcomes;
use App\Services\PublishRequestFactory;
use App\Services\QuotaPolicy;
use App\Services\SocialAccountService;
use App\Services\YouTubeDataService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sondea el estado de un destino `procesando` (contenedor de IG, video de FB, publish_id de TikTok) hasta
 * que acabe: publicada, fallida, o `poll_max_minutes` sin terminar. Un error pasajero al sondear NUNCA
 * falla el destino: se vuelve a sondear en la siguiente pasada (el despachador recupera los sondeos vencidos). Si lo que falla es la creacion de
 * la publicacion, los intentos si estan contados (`PublishOutcomes::creationFailed`).
 *
 * Varias redes suben o crean la publicacion durante el sondeo, asi que solo corre uno a la vez por destino: el cerrojo cubre la pasada
 * entera y, si se pierde la cache, `PublishRequest::claim` deja que solo una cree.
 */
class PollPublishStatus implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 110;

    public int $tries = 2;

    public int $uniqueFor = 120;

    public function __construct(public readonly int $targetId)
    {
        $this->onQueue((string) config('queue.map.poll'));
    }

    /** Mientras quede archivo por subir, cada pasada ocupa un worker mas de un minuto: va a la cola de subidas y no retrasa los sondeos. */
    public static function for(PostTarget $target): self
    {
        $job = new self($target->id);

        return PublishResult::isUploadingState($target->external_reference, $target->progress)
            ? $job->onQueue((string) config('queue.map.uploads'))
            : $job;
    }

    public function uniqueId(): string
    {
        return (string) $this->targetId;
    }

    public function handle(ConnectorRegistry $connectors, PublishOutcomes $outcomes, PublishRequestFactory $requests, SocialAccountService $accounts, QuotaPolicy $quota, CredentialRenewal $renewal): void
    {
        // Con el cerrojo ocupado termina sin tocar nada: el resultado lo guarda la otra pasada, y si murio, el despachador vuelve a sondear.
        Cache::lock('poll-publish-status:'.$this->targetId, $this->timeout + 10)->get(fn () => $this->poll($connectors, $outcomes, $requests, $accounts, $quota, $renewal));
    }

    private function poll(ConnectorRegistry $connectors, PublishOutcomes $outcomes, PublishRequestFactory $requests, SocialAccountService $accounts, QuotaPolicy $quota, CredentialRenewal $renewal): void
    {
        $target = PostTarget::withoutUserScope()->find($this->targetId);

        if (! $target || $target->status !== PostStatus::Processing || PublishRequest::isCreating($target->progress)) {
            return;
        }

        $creations = PublishRequest::creations($target->progress);
        if ($creations > 0 && $target->error_code !== null && $target->next_attempt_at?->isFuture()) {
            return; // espera antes de repetir una creacion fallida
        }

        $account = $target->social_account_id ? SocialAccount::withoutUserScope()->find($target->social_account_id) : null;
        $poller = $connectors->publisherFor($target->network);

        if (! $account || ! $poller instanceof StatusPoller) {
            $outcomes->failed($target, 'cuenta_no_disponible', 'No se puede consultar el estado: la cuenta ya no está disponible.');

            return;
        }

        if ($account->status === SocialAccount::STATUS_DISCONNECTED) {
            $outcomes->failed($target, 'cuenta_no_disponible', 'La cuenta se desconectó antes de terminar de publicar.');

            return;
        }

        if (! $account->isActive()) {
            $this->waitForReconnection($outcomes, $target);

            return;
        }

        // Fin de una espera (cuenta reconectada o cupo liberado): el reloj del sondeo empieza de nuevo.
        if (in_array($target->error_code, ['reconexion', 'cuota'], true)) {
            $target = $outcomes->stillProcessing($target, null, ['started_at' => now(), 'error_code' => null, 'error_message' => null]);
        }

        // La SUBIDA tiene plazo propio (videos grandes); el de procesado empieza cuando la subida termina.
        $uploading = PublishResult::isUploadingState($target->external_reference, $target->progress);
        // Cada red puede acotar la subida a la vigencia de su sesion (`social.<red>.upload_max_minutes`; TikTok: 1 h por URL).
        $limit = (int) ($uploading
            ? config('social.'.$target->network->value.'.upload_max_minutes', config('publishing.upload_max_minutes', 240))
            : config('publishing.poll_max_minutes', 30));

        if ($target->started_at && $target->started_at->lt(now()->subMinutes($limit))) {
            $outcomes->failed($target, 'timeout_procesado', $uploading
                ? 'La subida no terminó a tiempo (la sesión de subida caduca): reprograma la publicación.'
                : 'La red no termino de procesar el contenido a tiempo.');

            return;
        }

        // Ya se envio el maximo de veces y la ultima pasada murio sin anotar el resultado: solo se comprueba.
        $exhausted = $creations >= (int) config('publishing.max_attempts', 4);
        $budget = StepBudget::start();

        try {
            // La segunda vuelta (credenciales renovadas) parte de la referencia y el progreso que la primera dejo guardados.
            $result = $renewal->attempt($account, function (bool $renewed) use ($poller, $account, $requests, $target, $budget, $exhausted): ?PublishResult {
                $request = $requests->make($renewed ? $target->refresh() : $target, $account, $budget);

                return $exhausted ? $poller->findPublished($account, $request) : $poller->poll($account, $request);
            }, $budget);
        } catch (SupersededPassException) {
            Log::notice('publish.superseded', ['target_id' => $target->id]);

            return;
        } catch (PermanentPublishException $e) {
            $outcomes->rememberDoubt($target, $e);
            YouTubeDataService::whileAuthorized($account, fn () => $outcomes->failed($target, $e->errorCode ?? 'rechazada', $e->getMessage()));

            return;
        } catch (ReconnectRequiredException $e) {
            // No se pierde el contenido ya enviado: se marca la cuenta y el sondeo se retoma al reconectarla.
            $accounts->flagReconnection($account, $e->getMessage());
            YouTubeDataService::whileAuthorized($account, fn () => $this->waitForReconnection($outcomes, $target, $e->getMessage()));

            return;
        } catch (QuotaExceededException $e) {
            // `media_publish` sin cupo: el contenedor ya existe, se aplica la politica de cuota sin recrearlo.
            YouTubeDataService::whileAuthorized($account, fn () => $quota->applyWhileProcessing($target, $e));

            return;
        } catch (Throwable $e) {
            if (! $e instanceof ConnectorException) {
                report($e);
            }
            Log::notice('publish.poll_error', ['target_id' => $target->id, 'exception' => $e::class]);
            $sent = PublishRequest::creations(PostTarget::withoutUserScope()->find($target->id)?->progress);
            if ($e instanceof TransientPublishException && $sent > $creations) {
                $outcomes->rememberDoubt($target, $e);
                $outcomes->creationFailed($target, $sent, $e->getMessage(), $e->errorCode);

                return;
            }
            YouTubeDataService::whileAuthorized($account, fn () => $outcomes->stillProcessing($target));

            return;
        }

        YouTubeDataService::whileAuthorized($account, fn () => match (true) {
            $result === null => $outcomes->failed($target, 'reintentos_agotados', 'No se pudo publicar tras '.$creations.' intentos: la red no confirmó ninguno.'),
            $result->isPublished() => $outcomes->published($target, $result),
            $result->isFailed() => $outcomes->failed($target, 'rechazada', $result->message ?? 'La red no pudo procesar el contenido.'),
            // Termino la subida y empieza el procesado: el reloj de `poll_max_minutes` arranca ahora.
            default => $outcomes->stillProcessing($target, $result, $uploading && ! PublishResult::isUploadingState($result->reference, $result->progress) ? ['started_at' => now()] : []),
        });
    }

    /** Cuenta pendiente de reconectar: sigue `procesando` con el reloj del sondeo reiniciado (no vence por tiempo). */
    private function waitForReconnection(PublishOutcomes $outcomes, PostTarget $target, string $reason = 'La cuenta necesita reconectarse; la publicación se completará al reconectar.'): void
    {
        $outcomes->stillProcessing($target, null, [
            'started_at' => now(),
            'error_code' => 'reconexion',
            'error_message' => mb_substr($reason, 0, 500),
        ]);
    }
}
