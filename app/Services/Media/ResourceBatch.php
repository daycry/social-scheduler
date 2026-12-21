<?php

namespace App\Services\Media;

use App\Exceptions\OwnershipException;
use App\Models\Brand;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\MediaUploadService;
use App\Services\Posts\ComposerResources;
use App\Services\Studio\StudioAssets;
use App\Support\Ownership;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ResourceBatch
{
    public function __construct(private ResourceLibrary $library, private StudioAssets $assets, private MediaUploadService $uploads, private ComposerResources $composer, private AuditLog $audit) {}

    public function run(User $user, Brand $brand, array $data, string $channel): array
    {
        Ownership::assert($brand, $user);
        $key = 'resource-batch:'.$user->id;
        if ($data['operation'] !== 'compose' && RateLimiter::hit($key, 60) > 10) {
            $seconds = max(1, RateLimiter::availableIn($key));
            abort(429, "Espera {$seconds} s antes de enviar otro lote.", ['Retry-After' => $seconds]);
        }
        $protectedAssets = $data['operation'] === 'delete'
            ? app(DesignResourceIndex::class)->protectedAssets($user->id, $data['media_ids']) : [];
        $results = [];
        foreach ($data['media_ids'] as $id) {
            $status = 200;
            $reason = null;
            try {
                $this->apply($user, $brand, $id, $data, $protectedAssets);
            } catch (ModelNotFoundException|OwnershipException) {
                $status = 404;
                $reason = 'Recurso o carpeta no disponible.';
            } catch (HttpExceptionInterface $error) {
                $status = $error->getStatusCode();
                $reason = match ($status) {
                    404 => 'Recurso o carpeta no disponible.',
                    409 => $error->getMessage(),
                    default => $this->unexpected($error),
                };
                if (! in_array($status, [404, 409], true)) {
                    $status = 500;
                }
            } catch (DomainException $error) {
                $status = 409;
                $reason = $error->getMessage();
            } catch (\Throwable $error) {
                $status = 500;
                $reason = $this->unexpected($error);
            }
            $this->audit->record($user, 'resource_batch_'.$data['operation'], match ($status) {
                200 => AuditLog::OK,
                404 => AuditLog::DENIED,
                default => AuditLog::ERROR,
            }, 'media', $id, detail: $reason, channel: $channel, brandId: $brand->id);
            $results[] = ['id' => $id, 'status' => $status, 'reason' => $reason];
        }
        $succeeded = count(array_filter($results, fn ($item) => $item['status'] === 200));
        $response = ['results' => $results, 'succeeded' => $succeeded, 'failed' => count($results) - $succeeded];
        if ($data['operation'] === 'compose' && $response['failed'] === 0) {
            $response['url'] = route('brands.posts.create', ['brand' => $brand->uuid, 'media_ids' => $data['media_ids']], false);
        }

        return $response;
    }

    public static function status(array $result): int
    {
        if ($result['succeeded'] > 0) {
            return 200;
        }

        $statuses = array_column($result['results'], 'status');
        if (in_array(500, $statuses, true)) {
            return 500;
        }

        return in_array(409, $statuses, true) ? 409 : 404;
    }

    private function unexpected(\Throwable $error): string
    {
        report($error);

        return 'Error interno al procesar el archivo.';
    }

    private function apply(User $user, Brand $brand, string $id, array $data, array $protectedAssets): void
    {
        $action = ['move' => 'move_media', 'attach' => 'attach', 'unlink' => 'unlink'][$data['operation']] ?? null;
        if ($action !== null) {
            $this->library->change($user, $brand, ['action' => $action, 'media_id' => $id, 'parent_id' => $data['parent_id'] ?? null]);

            return;
        }
        if ($data['operation'] === 'delete' && ($data['scope'] ?? 'folder') === 'unclassified') {
            $this->uploads->delete($this->library->unclassified($user, $id), protectedAssets: $protectedAssets);

            return;
        }
        $asset = $this->assets->ownedByUuid($user, $brand, $id);
        if ($data['operation'] === 'delete') {
            $this->uploads->delete($asset, $brand, protectedAssets: $protectedAssets);
        } elseif (! $this->composer->supports($asset)) {
            throw new DomainException('Solo puedes publicar imágenes y vídeos listos.');
        }
    }
}
