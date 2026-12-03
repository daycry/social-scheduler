<?php

namespace App\Jobs\Studio;

use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\Studio\DesignExport;
use App\Models\User;
use App\Services\Studio\StudioCollab;
use App\Services\Studio\StudioPreview;
use App\Services\Studio\StudioPreviewRenderer;
use App\Services\Studio\StudioRenderFailure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class RenderStudioPreview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 110;

    public bool $failOnTimeout = true;

    /** @param  array{design_id: int, revision: int, page_id: string, max_side: int, font_catalog_version: int}|array{export_id: int, at_ms: ?int, max_side: int}  $source */
    public function __construct(
        public readonly int $userId,
        public readonly array $source,
        public readonly string $fingerprint,
        public readonly string $attempt,
        public readonly int $startBy,
    ) {
        $this->onConnection(app()->runningUnitTests() ? config('queue.default') : 'database')
            ->onQueue((string) config('studio.thumbnail_queue', 'studio'));
    }

    public function handle(StudioPreview $preview, StudioPreviewRenderer $renderer, StudioCollab $collab): void
    {
        if (! $preview->claim($this)) {
            return;
        }

        $disk = Storage::disk('local');
        $directory = null;
        try {
            $this->cleanOrphans();
            $user = User::find($this->userId) ?? throw new StudioRenderFailure('El usuario de la vista previa ya no existe.');
            $source = $this->source;
            if (isset($source['design_id'])) {
                $design = Design::withoutUserScope()->find($source['design_id']) ?? throw new StudioRenderFailure('Diseño no encontrado.');
                $owner = $collab->authorize($user, $design, 'view');
                $brand = Brand::ownedBy($owner)->find($design->brand_id) ?? throw new StudioRenderFailure('Marca no encontrada.');
                $document = $preview->document($design, $source['revision']);
                $directory = 'studio-previews/'.$owner->id.'/'.$this->attempt;
                $result = $renderer->page($owner, $brand, $document, $source['page_id'], $source['max_side'], $directory);
            } else {
                $export = DesignExport::ownedBy($user)->find($source['export_id']) ?? throw new StudioRenderFailure('Exportación no encontrada.');
                $asset = $preview->asset($user, $export, $source['at_ms']);
                $directory = 'studio-previews/'.$user->id.'/'.$this->attempt;
                $result = $renderer->export($asset, $export->format, $source['at_ms'], $source['max_side'], $directory);
            }
        } catch (ValidationException $e) {
            $result = ['validation' => $e->errors()];
        } catch (StudioRenderFailure $e) {
            $result = ['error' => $e->getMessage()];
        } catch (NotFoundHttpException) {
            $result = ['error' => 'No se encontró el diseño o alguno de sus recursos.'];
        } finally {
            if ($directory !== null) {
                $disk->deleteDirectory($directory);
            }
        }

        $preview->complete($this, $result);
    }

    public function failed(?Throwable $exception): void
    {
        app(StudioPreview::class)->complete($this, ['error' => 'No se pudo completar la vista previa en el worker. Vuelve a llamar en unos segundos.']);
    }

    private function cleanOrphans(): void
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subHour()->timestamp;
        foreach ($disk->directories('studio-previews') as $owner) {
            foreach ($disk->directories($owner) as $directory) {
                $path = $disk->path($directory);
                $modified = @filemtime($path);
                if (Str::isUuid(basename($directory)) && $modified !== false && $modified < $cutoff) {
                    $disk->deleteDirectory($directory);
                }
            }
        }
    }
}
