<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** La última lectura de los objetivos de toda la marca podía sumar YouTube con otras redes: se vuelve a calcular en la siguiente evaluación. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('goals')->whereNull('social_account_id')->whereIn('kind', ['milestone', 'drop'])
            ->update(['last_value' => null, 'last_period' => null, 'last_evaluated_at' => null]);
    }

    public function down(): void
    {
        // Las lecturas retiradas no se recuperan: la evaluación diaria calcula otras.
    }
};
