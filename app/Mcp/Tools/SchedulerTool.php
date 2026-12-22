<?php

namespace App\Mcp\Tools;

use App\Enums\Audience;
use App\Exceptions\InvalidPostTransition;
use App\Exceptions\OwnershipException;
use App\Exceptions\PostStateConflict;
use App\Exceptions\PostValidationException;
use App\Models\Brand;
use App\Models\Post;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\ExternalAccess;
use App\Services\PostPresenter;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Base de las herramientas: identifica al usuario de la key, exige la ability, ejecuta sobre los servicios
 * con ese usuario explicito, traduce los errores de dominio a mensajes legibles y deja la auditoria.
 * Un recurso ajeno responde igual que uno inexistente (sin filtrar su existencia) y queda registrado.
 */
abstract class SchedulerTool extends Tool
{
    /** @var array<int, true> Marcas verificadas durante esta llamada. */
    private array $auditBrands = [];

    protected function attributeBrand(?int $brandId): void
    {
        if ($brandId !== null) {
            $this->auditBrands[$brandId] = true;
        }
    }

    private function auditBrand(): ?int
    {
        return count($this->auditBrands) === 1 ? (int) array_key_first($this->auditBrands) : null;
    }

    /** Ability de Sanctum que exige la herramienta. */
    abstract protected function ability(): string;

    /** Tools with read and write actions can require the exact scope for the requested operation. */
    protected function abilityFor(Request $request): string|array
    {
        return $this->ability();
    }

    /** Recurso sobre el que actua (para la auditoria). */
    protected function resource(): ?string
    {
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function run(Request $request, User $user): array;

    public function handle(Request $request): Response
    {
        $this->auditBrands = [];
        $audit = app(AuditLog::class);
        $user = $request->user();
        $action = $this->name();
        $resourceId = collect($request->only(['post_id', 'report_id', 'design_id', 'export_id', 'dataset_id', 'comment_id', 'font_id', 'media_id', 'job_id', 'site_id', 'series_id', 'run_id', 'brand_id']))
            ->first(fn ($value) => Str::isUuid($value));

        if (! $user instanceof User) {
            return Response::error('No autenticado.');
        }

        try {
            foreach ((array) $this->abilityFor($request) as $ability) {
                if (! $user->tokenCan($ability)) {
                    throw new MissingAbilityException($ability);
                }
            }

            $result = $this->run($request, $user);
        } catch (MissingAbilityException $e) {
            $reason = 'Falta el permiso '.implode(', ', $e->abilities());
            $audit->record($user, $action, AuditLog::DENIED, $this->resource(), $resourceId, $reason);

            return Response::error('403: '.$reason.'.');
        } catch (NotOwned $e) {
            $audit->record($user, $action, AuditLog::DENIED, $e->resource, $e->id, $e->crossUser ? 'Recurso de otro usuario' : 'Recurso inexistente');

            return Response::error($e->getMessage());
        } catch (ModelNotFoundException $e) {
            $audit->record($user, $action, AuditLog::DENIED, $this->resource(), $resourceId, 'Recurso inexistente o ajeno');

            return Response::error('404: Recurso no encontrado.');
        } catch (HttpExceptionInterface|OwnershipException $e) {
            $status = $e instanceof OwnershipException ? 404 : $e->getStatusCode();
            $audit->record($user, $action, $status === 404 ? AuditLog::DENIED : AuditLog::ERROR, $this->resource(), $resourceId, 'HTTP '.$status, brandId: $this->auditBrand());

            return Response::error(in_array($status, [403, 409, 429], true) ? $status.': '.$e->getMessage() : ($status === 404 ? '404: Recurso no encontrado.' : ($status === 503 && $this->resource() === 'studio_dataset' ? '503: Dataset snapshot unavailable.' : 'No se pudo completar la operación.')));
        } catch (PostStateConflict $e) {
            // Estado que no admite la operacion: distinguible de un error de datos (como el 409 de la API).
            $audit->record($user, $action, AuditLog::ERROR, $this->resource(), $resourceId, 'Conflicto de estado', brandId: $this->auditBrand());

            return Response::error('409: '.$e->getMessage());
        } catch (ValidationException|PostValidationException $e) {
            $audit->record($user, $action, AuditLog::ERROR, $this->resource(), $resourceId, 'Validacion', brandId: $this->auditBrand());

            return Response::error('Datos no válidos: '.collect($e->errors())->map(fn ($m, $k) => "$k: ".implode(' ', $m))->implode(' | '));
        } catch (InvalidPostTransition|InvalidArgumentException $e) {
            $audit->record($user, $action, AuditLog::ERROR, $this->resource(), $resourceId, $e->getMessage(), brandId: $this->auditBrand());

            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            // Fallo inesperado (BD, lock...): se audita como error sin volcar datos y el cliente recibe un mensaje generico.
            $audit->record($user, $action, AuditLog::ERROR, $this->resource(), $resourceId, 'Error interno: '.class_basename($e), brandId: $this->auditBrand());
            report($e);

            return Response::error('Error interno al ejecutar la herramienta. Inténtalo de nuevo.');
        }

        $response = $this->resultResponse($result);
        $audit->record($user, $action, $response->isError() ? AuditLog::ERROR : AuditLog::OK, $this->resource(), $result['id'] ?? collect($result)->first(fn ($value) => is_array($value) && isset($value['id']))['id'] ?? $resourceId, brandId: $this->auditBrand());

        return $response;
    }

    protected function resultResponse(array $result): Response
    {
        return Response::json($result);
    }

    /**
     * Busca un recurso SOLO del usuario de la key; si no existe o es de otro, lanza el mismo error.
     *
     * @param  class-string<Model>  $model
     */
    protected function owned(string $model, User $user, mixed $id, string $field, string $label, bool $masculine = false): Model
    {
        $found = PublicId::query($model::ownedBy($user->id), $id, $field)->first();

        if ($found !== null) {
            $this->attributeBrand($found instanceof Brand ? (int) $found->getKey() : (is_numeric($found->getAttribute('brand_id')) ? (int) $found->getAttribute('brand_id') : null));

            return $found;
        }

        $crossUser = $model::withoutUserScope()->where('uuid', $id)->exists();

        throw new NotOwned($label.($masculine ? ' no encontrado.' : ' no encontrada.'), strtolower(class_basename($model)), $id, $crossUser);
    }

    /**
     * Marca del usuario por `brand_id` o por su nombre (`brand`, sin distinguir mayusculas ni espacios de los extremos):
     * quien usa el MCP no tiene por que conocer los ids. Un nombre repetido obliga a usar el UUID.
     */
    protected function brandFrom(Request $request, User $user, bool $required = true): ?Brand
    {
        if ($request->get('brand_id') !== null) {
            return $this->owned(Brand::class, $user, $request->get('brand_id'), 'brand_id', 'Marca');
        }

        $name = trim((string) $request->get('brand'));
        if ($name === '') {
            if ($required) {
                throw new InvalidArgumentException('Indica la marca: brand (su nombre) o brand_id. Usa list_brands para verlas.');
            }

            return null;
        }

        $matches = Brand::ownedBy($user->id)->get()
            ->filter(fn (Brand $b) => mb_strtolower(trim($b->name)) === mb_strtolower($name))->values();

        if ($matches->count() > 1) {
            throw new InvalidArgumentException("Hay varias marcas llamadas «{$name}»: indica brand_id (".$matches->pluck('uuid')->implode(', ').').');
        }

        $brand = $matches->first() ?? throw new NotOwned("Marca «{$name}» no encontrada. Usa list_brands para ver los nombres.", 'brand', null, false);
        $this->attributeBrand($brand->id);

        return $brand;
    }

    /**
     * Parametros de marca del esquema: el nombre o, si hay dos con el mismo, el UUID.
     *
     * @return array<string, mixed>
     */
    protected function brandSchema(JsonSchema $schema, string $purpose = 'Marca'): array
    {
        return [
            'brand' => $schema->string()->description("$purpose: su nombre, tal como sale en list_brands (alternativa a brand_id)"),
            'brand_id' => $schema->string()->format(PublicId::FORMAT)->description("UUID de la marca. $purpose (alternativa a brand; obligatorio si hay dos marcas con el mismo nombre)"),
        ];
    }

    /**
     * Nombre de cada marca del usuario por UUID, para acompanar los brand_id de las respuestas.
     *
     * @return array<string, string>
     */
    protected function brandNames(User $user): array
    {
        return Brand::ownedBy($user->id)->pluck('name', 'uuid')->all();
    }

    /** @return array<string, mixed> */
    protected function presentPost(Post $post): array
    {
        return app(PostPresenter::class)->present($post, Audience::External);
    }

    /** Publicación del usuario que se va a cambiar: si va a una red que solo se gestiona desde la web, 403 sin tocar nada. */
    protected function writablePost(User $user, mixed $id): Post
    {
        /** @var Post $post */
        $post = $this->owned(Post::class, $user, $id, 'post_id', 'Publicación');
        ExternalAccess::assertWritable($post);

        return $post;
    }

    /** Publicación del usuario que se consulta: si solo va a redes que se gestionan desde la web, 403. */
    protected function readablePost(User $user, mixed $id): Post
    {
        /** @var Post $post */
        $post = $this->owned(Post::class, $user, $id, 'post_id', 'Publicación');
        ExternalAccess::assertReadable($post);

        return $post;
    }
}
