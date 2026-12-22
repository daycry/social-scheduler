<?php

namespace App\Services\Studio;

use App\Models\Brand;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/** Deja en la carpeta del trabajo los recursos privados de un render de páginas o miniatura del Estudio; `render.mjs` los lee de ahí. */
final class StudioRenderResources
{
    /** Subcarpeta con las copias. Quien lanza el render la borra al terminar. */
    public const FOLDER = 'resources';

    public function __construct(
        private readonly StudioAssets $assets,
        private readonly StudioFonts $fonts,
        private readonly StudioFrames $frames,
        private readonly StudioChartFiles $charts,
    ) {}

    /**
     * @param  list<string>  $pageIds
     * @param  array<string, float|int>  $times
     * @return array{assets: list<array<string, mixed>>, fonts: list<array<string, mixed>>, chartFiles: array}
     */
    public function prepare(User $user, Brand $brand, array $document, array $pageIds, array $times, string $directory): array
    {
        [$sampledPages, $assetIds] = $this->sampleReferences($document, $pageIds, $times);
        $sampled = ['pages' => $sampledPages];
        if (! empty($document['timeline']['captions']['cues'])) {
            $sampled['timeline']['captions'] = $document['timeline']['captions'];
        }
        $fontIds = $this->fonts->resolvedIdsFromDocument($user->id, $brand->id, $sampled);
        $chartFiles = $this->charts->materialize($user, $brand, ['pages' => $sampledPages], $directory);
        $bytes = 0;
        $assets = $this->stageAssets($user, $brand, $assetIds, $directory, $bytes);
        $fonts = $this->stageFonts($user, $brand, $fontIds, $directory, $bytes);

        return ['assets' => $assets, 'fonts' => $fonts, 'chartFiles' => $chartFiles];
    }

    /**
     * Elementos de las páginas pedidas (muestreados en su instante si el documento es animado) y los ids de sus recursos.
     *
     * @return array{0: list<array{elements: array<int, mixed>}>, 1: array<string, true>}
     */
    private function sampleReferences(array $document, array $pageIds, array $times): array
    {
        $assetIds = [];
        $walk = function (array $elements) use (&$walk, &$assetIds): void {
            foreach ($elements as $element) {
                if (isset($element['asset_id'])) {
                    $assetIds[$element['asset_id']] = true;
                }
                if ($element['type'] === 'group') {
                    $walk($element['elements']);
                }
            }
        };
        $sampledPages = [];
        foreach ($document['pages'] as $page) {
            if (in_array($page['id'], $pageIds, true)) {
                $elements = ($document['schema_version'] ?? 1) === 2
                    ? $this->frames->elements($page['elements'], $times[$page['id']] ?? 0, $page['duration'])
                    : $page['elements'];
                $walk($elements);
                $sampledPages[] = ['elements' => $elements];
            }
        }

        return [$sampledPages, $assetIds];
    }

    /**
     * Copia los recursos del diseño a la carpeta del trabajo; `$bytes` acumula el tope de 64 MB compartido con las fuentes.
     *
     * @param  array<string, true>  $assetIds
     * @return list<array<string, mixed>>
     */
    private function stageAssets(User $user, Brand $brand, array $assetIds, string $directory, int &$bytes): array
    {
        $assets = [];
        foreach ($this->assets->many($user, $brand, array_keys($assetIds)) as $asset) {
            $size = Storage::disk($asset->disk)->size($asset->path);
            $bytes += $size;
            if ($bytes > 64000000) {
                throw new StudioRenderFailure('Los recursos del trabajo superan 64 MB. Reduce su tamaño.');
            }
            $file = self::FOLDER.'/asset-'.$asset->uuid;
            if (! $this->copy($asset->disk, $asset->path, $directory.'/'.$file, $size)) {
                throw new StudioRenderFailure('No se pudo leer un recurso del diseño.');
            }
            $assets[] = ['id' => $asset->uuid] + $asset->only(['kind', 'mime', 'width', 'height', 'duration']) + ['file' => $file, 'bytes' => $size];
        }

        return $assets;
    }

    /**
     * Copia las fuentes privadas del diseño y verifica la copia (tamaño, firma WOFF2 y hash); comparten el tope de bytes con los recursos.
     *
     * @param  list<string>  $fontIds
     * @return list<array<string, mixed>>
     */
    private function stageFonts(User $user, Brand $brand, array $fontIds, string $directory, int &$bytes): array
    {
        $fonts = [];
        foreach ($this->fonts->many($user, $brand, $fontIds) as $font) {
            $size = Storage::disk($font->disk)->size($font->path);
            $bytes += $size;
            if ($size !== $font->size || $size > 8 * 1024 * 1024 || $bytes > 64000000) {
                throw new StudioRenderFailure('Las fuentes o los recursos del trabajo superan su tamaño permitido.');
            }
            $file = self::FOLDER.'/font-'.$font->uuid;
            $path = Storage::disk('local')->path($directory.'/'.$file);
            if (! $this->copy($font->disk, $font->path, $directory.'/'.$file, $size)
                || file_get_contents($path, length: 4) !== 'wOF2' || ! hash_equals($font->sha256, hash_file('sha256', $path))) {
                throw new StudioRenderFailure('No se pudo verificar una fuente privada del diseño.');
            }
            $metadata = $this->fonts->present($font);
            unset($metadata['file_url']);
            $fonts[] = $metadata + ['file' => $file, 'bytes' => $size];
        }

        return $fonts;
    }

    /** Copia por flujo, sin cargar el fichero en memoria. Falso si no se pudo leer entero. */
    private function copy(string $disk, string $path, string $target, int $size): bool
    {
        $stream = Storage::disk($disk)->readStream($path);
        if (! is_resource($stream)) {
            return false;
        }
        try {
            $local = Storage::disk('local');

            return $local->writeStream($target, $stream) && $local->size($target) === $size;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
