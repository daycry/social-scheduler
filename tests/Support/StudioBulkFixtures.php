<?php

use App\Jobs\Studio\RenderStudioDesign;
use App\Models\Brand;
use App\Models\MediaAsset;
use App\Models\Studio\DesignExport;
use App\Models\Studio\StudioBulkRun;
use App\Models\User;
use App\Services\Studio\Bulk\BulkProcessor;
use App\Services\Studio\StudioAssets;
use App\Services\Studio\StudioRenderer;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/** Un diseño con dos textos y una foto, como el del criterio de aceptación. */
function bulkDocument(string $photo, int $width = 400, int $height = 400): array
{
    return ['schema_version' => 1, 'width' => $width, 'height' => $height, 'pages' => [['id' => 'p1', 'name' => 'Uno', 'background' => '#ffffff', 'duration' => 5, 'elements' => [
        ['id' => 'titulo', 'type' => 'text', 'name' => 'Título', 'x' => 0, 'y' => 0, 'width' => 180, 'height' => 30, 'text' => 'Título de muestra'],
        ['id' => 'precio', 'type' => 'text', 'x' => 0, 'y' => 40, 'width' => 180, 'height' => 30, 'text' => 'Desde {{precio}} €'],
        ['id' => 'foto', 'type' => 'image', 'name' => 'Foto', 'x' => 0, 'y' => 80, 'width' => 100, 'height' => 100, 'asset_id' => $photo],
    ]]]];
}

function bulkPhoto(User $user, Brand $brand, string $name, int $width = 1600, int $height = 900): MediaAsset
{
    $asset = MediaAsset::factory()->for($user)->create(['original_name' => $name, 'width' => $width, 'height' => $height]);
    Storage::disk($asset->disk)->put($asset->path, 'jpeg');
    app(StudioAssets::class)->attach($user, $brand, $asset->id);

    return $asset;
}

/** Renderizador falso: imágenes con las dimensiones del documento, una por página pedida. */
function fakeBulkRenderer(?Closure $failWhen = null): void
{
    Process::fake(function ($process) use ($failWhen) {
        $input = json_decode($process->input, true);
        if ($failWhen && $failWhen($input)) {
            return Process::result(exitCode: 1, errorOutput: 'boom');
        }
        $extension = ['png' => 'png', 'jpeg' => 'jpg', 'webp' => 'webp'][$input['format']];
        $files = [];
        foreach ($input['pageIds'] as $index => $page) {
            $image = imagecreatetruecolor($input['document']['width'], $input['document']['height']);
            $name = sprintf('page-%03d.%s', $index + 1, $extension);
            $target = $process->command[2].DIRECTORY_SEPARATOR.$name;
            $input['format'] === 'png' ? imagepng($image, $target) : imagejpeg($image, $target);
            $files[] = ['name' => $name, 'mime' => 'image/'.$input['format']];
        }

        return Process::result(output: json_encode(['files' => $files]));
    });
}

/** Una pasada del lote y los renders que haya encolado, como harían los dos workers. */
function bulkPass(StudioBulkRun $run): bool
{
    $more = app(BulkProcessor::class)->advance($run->id);
    foreach (DesignExport::withoutUserScope()->where('status', 'pending')->pluck('id') as $id) {
        (new RenderStudioDesign($id))->handle(app(StudioRenderer::class));
    }

    return $more;
}

function finishBulk(StudioBulkRun $run): StudioBulkRun
{
    for ($pass = 0; bulkPass($run); $pass++) {
        if ($pass > 60) {
            throw new RuntimeException('El lote no termina.');
        }
    }

    return $run->refresh();
}
