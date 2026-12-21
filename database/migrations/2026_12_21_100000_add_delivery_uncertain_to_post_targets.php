<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Duda sobre un envio anterior como dato propio del destino (N-BE-03): antes se deducia del ultimo `error_code`, y un error posterior
// la borraba. Los destinos sin publicar con algun intento que pudo llegar a la red se marcan ya (comprobar de mas no publica nada).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->boolean('delivery_uncertain')->default(false);
        });

        DB::table('post_targets')
            ->whereIn('status', ['programada', 'publicando', 'fallida'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('publish_attempts')
                ->whereColumn('publish_attempts.post_target_id', 'post_targets.id')
                ->whereIn('publish_attempts.outcome', ['iniciado', 'transitorio'])
                ->where(fn ($c) => $c->whereNull('publish_attempts.error_code')
                    ->orWhereNotIn('publish_attempts.error_code', ['reconexion', 'rate_limit', 'rate_limit_exceeded', 'youtube_limite_ritmo', 'limite_temporal'])))
            ->update(['delivery_uncertain' => true]);
    }

    public function down(): void
    {
        Schema::table('post_targets', function (Blueprint $table) {
            $table->dropColumn('delivery_uncertain');
        });
    }
};
