<?php

namespace App\Connectors\Data;

use App\Connectors\Exceptions\ConnectorException;
use App\Connectors\Exceptions\PublishException;
use App\Connectors\Exceptions\SupersededPassException;
use App\Connectors\Exceptions\TransientPublishException;
use App\Connectors\Support\StepBudget;
use App\Enums\ContentType;
use Carbon\CarbonInterface;

/**
 * Contenido normalizado que se entrega al conector. Contiene URLs firmadas: no loguear ni serializar al navegador.
 */
final class PublishRequest
{
    /** Segundos que se respeta una creacion sin respuesta como «en vuelo»: mas que el `$timeout` de los trabajos que publican. */
    public const CREATION_LEASE = 120;

    /** Clave de `progress`: veces que se ha enviado la creacion (sin las que rechazo por cuota o credenciales). */
    private const CREATIONS = 'create_attempts';

    /** Clave de `progress`: la creacion se envio y pudo llegar a la red. */
    private const POSTING = 'posting';

    /** Clave de `progress`: hasta cuando se considera en vuelo la creacion enviada. */
    private const CREATING_UNTIL = 'creating_until';

    /**
     * @param  list<PublishMedia>  $media  En orden de publicacion.
     * @param  array<string, mixed>  $options  Opciones por destino (p. ej. enlace, comentario).
     * @param  ?string  $reference  Referencia externa ya creada (contenedor de IG, publish_id) si la hay.
     * @param  ?CarbonInterface  $since  Cuando empezo el intento (para localizar lo ya publicado).
     * @param  array<string, mixed>  $progress  Progreso reanudable de publicaciones de varios pasos (carrusel de IG).
     * @param  ?\Closure  $checkpoint  `fn(?string $reference, ?array $progress)`: persiste la referencia/progreso EN EL ACTO,
     *                                 antes del siguiente paso irreversible (no perder un contenedor si el siguiente paso falla).
     *                                 Devuelve `false` si no se pudo guardar.
     * @param  ?\Closure  $claim  `fn(string $key, mixed $expected, array $progress, ?string $reference)`: lo mismo, pero solo si `progress.$key`
     *                            sigue valiendo `$expected` en la fila. Devuelve `false` si otra pasada se adelanto.
     * @param  ?\Closure  $taken  `fn(string $externalId): bool`: ¿es de otro destino de la aplicacion la publicacion con ese id?
     */
    public function __construct(
        public readonly int $targetId,
        public readonly ContentType $type,
        public readonly ?string $text,
        public readonly array $media,
        public readonly array $options = [],
        public readonly ?string $reference = null,
        public readonly ?CarbonInterface $since = null,
        public readonly array $progress = [],
        private readonly ?\Closure $checkpoint = null,
        private ?StepBudget $budget = null,
        private readonly ?\Closure $claim = null,
        private readonly ?\Closure $taken = null,
    ) {}

    /**
     * Presupuesto de tiempo de ESTE job: lo comparten `findPublished` y `publish`/`poll`, y las dos vueltas si hay que renovar las
     * credenciales (el job lo arranca y lo pasa), para que la suma de todas las llamadas quepa en el `$timeout`.
     */
    public function budget(): StepBudget
    {
        return $this->budget ??= StepBudget::start();
    }

    /**
     * Guarda ya la referencia externa y/o el progreso (si quien llama lo permite). `null` no cambia el valor guardado; un progreso `[]` lo borra.
     * Devuelve `false` si no se guardo porque se retiro la autorizacion de la cuenta (YouTube).
     */
    public function checkpoint(?string $reference, ?array $progress = null): bool
    {
        return $this->checkpoint === null || ($this->checkpoint)($reference, $progress) !== false;
    }

    /**
     * Guarda el avance solo si ninguna otra pasada del destino ha cambiado `progress.$key` desde que esta lo leyo. Es la proteccion que no
     * depende de la cache: de varias pasadas a la vez, gana una.
     *
     * @param  array<string, mixed>  $progress
     *
     * @throws SupersededPassException Se adelanto otra pasada.
     */
    public function claim(string $key, mixed $expected, array $progress, ?string $reference = null): void
    {
        if ($this->claim !== null && ! ($this->claim)($key, $expected, $progress, $reference)) {
            throw new SupersededPassException;
        }
    }

    /**
     * Envia a la red la creacion de la publicacion, que la red no deduplica: la reserva antes y deja escrito si pudo llegar. Lo que la red
     * rechaza no cuenta como enviado.
     *
     * @template T
     *
     * @param  array<string, mixed>  $progress  Avance que se conserva.
     * @param  \Closure(): T  $create
     * @return T
     */
    public function createOnce(array $progress, \Closure $create): mixed
    {
        $previous = self::creations($this->progress);
        $progress += array_intersect_key($this->progress, [self::CREATIONS => 1, self::POSTING => 1]);
        $counted = [self::CREATIONS => $previous + 1] + $progress;
        $sent = [self::POSTING => true] + $counted;
        $this->claim(self::CREATIONS, $previous === 0 ? null : $previous, $sent + [self::CREATING_UNTIL => now()->addSeconds(self::CREATION_LEASE)->timestamp]);

        try {
            return $create();
        } catch (ConnectorException $e) {
            $this->checkpoint(null, match (true) {
                $e instanceof PublishException && $e->mayHaveBeenSent() => $sent,
                $e instanceof TransientPublishException => $counted,
                default => $progress,
            });

            throw $e;
        }
    }

    /** ¿Pudo una pasada anterior crear la publicacion? Si no, no hay nada que buscar: lo que aparezca en la red es de otro. */
    public function mayHaveCreated(): bool
    {
        return ($this->progress[self::POSTING] ?? false) === true;
    }

    /** ¿Es de otro destino la publicacion que se ha encontrado en la red? Entonces no es la de este, aunque sean iguales. */
    public function isTaken(string $externalId): bool
    {
        return $this->taken !== null && ($this->taken)($externalId);
    }

    /** @param ?array<string, mixed> $progress */
    public static function creations(?array $progress): int
    {
        return (int) ($progress[self::CREATIONS] ?? 0);
    }

    /**
     * ¿Hay otra pasada esperando la respuesta de la creacion?
     *
     * @param  ?array<string, mixed>  $progress
     */
    public static function isCreating(?array $progress): bool
    {
        return (int) ($progress[self::CREATING_UNTIL] ?? 0) > now()->timestamp;
    }

    public function firstMedia(): ?PublishMedia
    {
        return $this->media[0] ?? null;
    }
}
