<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Duda sobre un envio anterior como dato propio del destino (N-BE-03): antes se deducia del ultimo `error_code`, y un error posterior
// la borraba. Los destinos sin publicar con algun intento que pudo llegar a la red se marcan ya (comprobar de mas no publica nada).
//
// Pinterest y las fotos de TikTok, ademas, no anotaban en `progress.posting` que se habian enviado, y sin esa marca se repetirian: se añade a lo
// que quedo a medias. Los trabajadores de la cola con el codigo anterior tienen que estar parados mientras se ejecuta.
return new class extends Migration
{
    public function up(): void
    {
        // MySQL no deshace la columna si falla lo que sigue: repetir la migracion tiene que poder terminarla.
        if (! Schema::hasColumn('post_targets', 'delivery_uncertain')) {
            Schema::table('post_targets', function (Blueprint $table) {
                $table->boolean('delivery_uncertain')->default(false);
            });
        }

        DB::table('post_targets')
            ->whereIn('status', ['programada', 'publicando', 'fallida'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('publish_attempts')
                ->whereColumn('publish_attempts.post_target_id', 'post_targets.id')
                ->whereIn('publish_attempts.outcome', ['iniciado', 'transitorio'])
                ->where(fn ($c) => $c->whereNull('publish_attempts.error_code')
                    ->orWhereNotIn('publish_attempts.error_code', ['reconexion', 'rate_limit', 'rate_limit_exceeded', 'youtube_limite_ritmo', 'limite_temporal'])))
            ->update(['delivery_uncertain' => true]);

        DB::table('post_targets')->whereIn('content_type', ['pinterest_pin', 'pinterest_carousel', 'pinterest_video', 'tiktok_photo'])
            ->whereIn('status', ['borrador', 'programada', 'publicando', 'procesando', 'fallida'])
            ->where(fn ($q) => $q->where('delivery_uncertain', true)->orWhereNotNull('external_reference')->orWhereNotNull('progress'))
            ->select(['id', 'content_type', 'status', 'external_reference', 'error_code', 'delivery_uncertain', 'progress'])
            ->chunkById(500, function ($targets) {
                foreach ($targets as $target) {
                    $progress = (array) json_decode($target->progress ?? '[]', true);
                    if (isset($progress['reconcile'])) {
                        $progress['reconcile']['progress']['posting'] = true;
                    } elseif ($this->mayExist($target, $progress)) {
                        $progress['posting'] = true;
                    } else {
                        continue;
                    }
                    DB::table('post_targets')->where('id', $target->id)->update(['progress' => json_encode($progress)]);
                }
            });
    }

    /** @param  array<string, mixed>  $progress */
    private function mayExist(object $target, array $progress): bool
    {
        // El pin de un video se crea al sondear, con la subida ya cerrada (sin registros en el progreso) y el video aceptado.
        if ($target->content_type === 'pinterest_video') {
            return in_array($target->status, ['procesando', 'fallida'], true) && $target->external_reference !== null
                && ! isset($progress['pinterest_registrations']) && $target->error_code !== 'video_fallido';
        }

        return (bool) $target->delivery_uncertain && $target->status !== 'borrador';
    }

    public function down(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->dropColumn('delivery_uncertain');
        });
    }
};
