<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los colores y las fuentes sin elegir son nulos. Hasta ahora, guardar solo un logotipo o la marca de agua escribía la identidad
 * de muestra como si fuera de la marca, y las plantillas la aplicaban.
 */
return new class extends Migration
{
    private const SAMPLE = ['palette' => ['#7c3aed', '#111827', '#ffffff'], 'fonts' => ['Arial']];

    public function up(): void
    {
        Schema::table('studio_brand_kits', function (Blueprint $table) {
            $table->json('palette')->nullable()->change();
            $table->json('fonts')->nullable()->change();
        });
        foreach (DB::table('studio_brand_kits')->lazyById(200) as $kit) {
            $sample = array_filter(self::SAMPLE, fn (array $value, string $key) => json_decode((string) $kit->$key, true) === $value, ARRAY_FILTER_USE_BOTH);
            if ($sample !== []) {
                DB::table('studio_brand_kits')->where('id', $kit->id)->update(array_fill_keys(array_keys($sample), null));
            }
        }
    }

    public function down(): void
    {
        foreach (self::SAMPLE as $key => $value) {
            DB::table('studio_brand_kits')->whereNull($key)->update([$key => json_encode($value)]);
        }
        Schema::table('studio_brand_kits', function (Blueprint $table) {
            $table->json('palette')->nullable(false)->change();
            $table->json('fonts')->nullable(false)->change();
        });
    }
};
