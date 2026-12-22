<?php

namespace App\Services\Studio;

use App\Jobs\Studio\RenderStudioThumbnail;
use App\Models\Brand;
use App\Models\Studio\Design;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Miniaturas del listado del estudio (T-35). La miniatura es la primera pagina del diseno reducida a `MAX_SIDE` px, en JPEG, guardada en el
 * disco `local` y cacheada por revision y version del catalogo de fuentes de la marca. Editar o autoguardar NO renderiza nada
 * (no bloquea el guardado): el listado, al verla caducada, encola
 * `RenderStudioThumbnail` en la cola `studio` (bajo demanda, unico por diseno) y muestra el hueco hasta que esta lista. Un render fallido aplaza
 * esa revision unos minutos para no insistir en cada visita. El render reutiliza el mismo Chromium de las exportaciones.
 */
class StudioThumbnails
{
    public const ROOT = 'studio-thumbnails';

    public const MAX_SIDE = 480;

    /** Disenos sin miniatura que un listado encola como mucho (el resto se encola en visitas siguientes). */
    private const QUEUE_PER_LISTING = 12;

    private const RETRY_AFTER_FAILURE_MINUTES = 10;

    public function __construct(private readonly StudioRenderer $renderer, private readonly StudioPreviewFiles $files) {}

    public static function enabled(): bool
    {
        return (bool) config('studio.thumbnails.enabled', true);
    }

    /**
     * Anade `thumbnail_url` (null si no hay miniatura vigente) a cada fila del listado y encola las que faltan.
     *
     * @param  list<array<string, mixed>>  $rows  filas del listado (`id`, `revision`, `deleted_at`)
     * @return list<array<string, mixed>>
     */
    public function decorate(User $user, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $stored = DB::table('studio_designs')->join('brands', 'brands.id', '=', 'studio_designs.brand_id')
            ->where('studio_designs.user_id', $user->id)->whereIn('studio_designs.uuid', array_column($rows, 'id'))
            ->get(['studio_designs.id', 'studio_designs.uuid', 'thumbnail_path', 'thumbnail_revision', 'thumbnail_font_catalog_version', 'studio_font_catalog_version'])->keyBy('uuid');
        $queued = 0;
        $expires = now()->startOfHour()->addHours(2); // misma URL durante la hora: el navegador la reutiliza
        foreach ($rows as $i => $row) {
            $current = $stored->get($row['id']);
            $catalogVersion = (int) ($current->studio_font_catalog_version ?? 0);
            $fresh = $current !== null && $current->thumbnail_path !== null && (int) $current->thumbnail_revision === (int) $row['revision']
                && (int) $current->thumbnail_font_catalog_version === $catalogVersion;
            $rows[$i]['thumbnail_url'] = $fresh
                ? URL::temporarySignedRoute('studio.designs.thumbnail', $expires, ['design' => $current->uuid, 'owner' => $user->uuid, 'v' => $row['revision'], 'fonts' => $catalogVersion]) : null;
            // ready | pending (en cola o por encolar: merece sondear) | failed (aplazada) | off (apagadas o en la papelera: no se sondea).
            $status = 'ready';
            if (! $fresh) {
                $status = $current === null || ! self::enabled() || ($row['deleted_at'] ?? null) !== null ? 'off' : (Cache::has($this->failedKey((int) $current->id, (int) $row['revision'], $catalogVersion)) ? 'failed' : 'pending');
            }
            if ($status === 'pending' && $queued < self::QUEUE_PER_LISTING) {
                RenderStudioThumbnail::dispatch((int) $current->id);
                $queued++;
            }
            $rows[$i]['thumbnail_status'] = $status;
        }

        return $rows;
    }

    /** El archivo anotado no está en el disco: se olvida para que el siguiente listado la vuelva a pedir, salvo que ya haya otra. */
    public function forgetMissing(string $design, string $path): void
    {
        DB::table('studio_designs')->where('uuid', $design)->where('thumbnail_path', $path)->update(['thumbnail_path' => null]);
    }

    /** Renderiza la miniatura de la revision actual del diseno (la que lee al empezar). No lanza: un fallo solo aplaza esa revision. */
    public function generate(int $designId): void
    {
        $design = Design::withoutUserScope()->find($designId);
        if ($design === null || ! self::enabled()) {
            return;
        }
        $revision = (int) $design->revision;
        $brand = Brand::ownedBy($design->user_id)->find($design->brand_id);
        if ($brand === null) {
            return;
        }
        $catalogVersion = (int) $brand->studio_font_catalog_version;
        $fresh = $design->thumbnail_path !== null && (int) $design->thumbnail_revision === $revision
            && (int) $design->thumbnail_font_catalog_version === $catalogVersion;
        if ($fresh || Cache::has($this->failedKey($designId, $revision, $catalogVersion))) {
            return;
        }
        $disk = Storage::disk('local');
        $directory = self::ROOT.'/'.$design->user_id;
        $user = User::find($design->user_id);
        if ($user === null) {
            return;
        }
        $work = $this->files->folder($user);
        try {
            $document = $design->document;
            $rendered = $this->renderer->previewPage($user, $brand, $document, (string) $document['pages'][0]['id'], self::MAX_SIDE, $work);
            $path = $directory.'/'.$design->id.'-r'.$revision.'.jpg';
            $disk->makeDirectory($directory);
            if (! $disk->move($rendered, $path)) {
                throw new StudioRenderFailure('No se pudo guardar la miniatura.');
            }
            $previous = $design->thumbnail_path;
            // Query builder: no toca `updated_at` (la fecha del listado es la de la ultima edicion) ni `revision`.
            DB::table('studio_designs')->where('id', $design->id)->update([
                'thumbnail_path' => $path, 'thumbnail_revision' => $revision, 'thumbnail_font_catalog_version' => $catalogVersion,
            ]);
            if (! DB::table('studio_designs')->where('id', $design->id)->exists()) {
                $disk->delete($path); // el diseño se eliminó mientras se dibujaba

                return;
            }
            if ($previous !== null && $previous !== $path) {
                $disk->delete($previous);
            }
        } catch (\Throwable $e) {
            $this->rememberFailure($designId, $revision, $catalogVersion);
            Log::warning('studio.thumbnail_failed', ['design' => $designId, 'error' => $e instanceof StudioRenderFailure ? $e->getMessage() : $e::class]);
        } finally {
            $disk->deleteDirectory($work);
        }
    }

    /** Borra las miniaturas que ningún diseño usa: las que el disco no dejó borrar y las de un trabajo que se cortó sin guardar su ruta. */
    public function prune(): int
    {
        $disk = Storage::disk('local');
        $limit = now()->subHour()->getTimestamp();
        $removed = 0;
        foreach ($disk->directories(self::ROOT) as $owner) {
            foreach (array_chunk($disk->files($owner), 500) as $files) {
                $designs = array_filter(array_map(fn (string $file) => preg_match('/^(\d+)-r\d+\.jpg$/D', basename($file), $match) ? (int) $match[1] : null, array_combine($files, $files)));
                $used = DB::table('studio_designs')->whereIn('id', array_unique($designs))->whereNotNull('thumbnail_path')->pluck('thumbnail_path')->flip();
                foreach (array_keys($designs) as $file) {
                    $removed += (int) (! $used->has($file) && @filemtime($disk->path($file)) < $limit && $disk->delete($file));
                }
            }
        }

        return $removed;
    }

    /** Aplaza la revision actual del diseno unos minutos tras un fallo (render, timeout o kill del worker). */
    public function markFailed(int $designId): void
    {
        $design = DB::table('studio_designs')->join('brands', 'brands.id', '=', 'studio_designs.brand_id')
            ->where('studio_designs.id', $designId)->first(['revision', 'studio_font_catalog_version']);
        if ($design !== null) {
            $this->rememberFailure($designId, (int) $design->revision, (int) $design->studio_font_catalog_version);
        }
    }

    private function rememberFailure(int $designId, int $revision, int $catalogVersion): void
    {
        Cache::put($this->failedKey($designId, $revision, $catalogVersion), true, now()->addMinutes(self::RETRY_AFTER_FAILURE_MINUTES));
    }

    private function failedKey(int $designId, int $revision, int $catalogVersion): string
    {
        return 'studio:thumbnail:failed:'.$designId.':'.$revision.':'.$catalogVersion;
    }
}
