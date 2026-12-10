<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DeleteWithdrawnArtifact implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(private readonly string $disk, private readonly string $path)
    {
        $this->onQueue((string) config('reports.queue', 'reports'));
    }

    public function handle(): void
    {
        if (! Storage::disk($this->disk)->delete($this->path)) {
            throw new RuntimeException('No se pudo borrar el fichero retirado.');
        }
    }
}
