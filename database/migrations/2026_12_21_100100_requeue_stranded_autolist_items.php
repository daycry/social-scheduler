<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Correctora (N-BE-02): al quitar los elementos usados, los nuevos recibian una posicion anterior al cursor y una lista sin reciclado no
// los publicaba nunca. Los que nunca salieron vuelven a la cola, delante de los que siguen pendientes y en el orden en que estaban.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('autolists')->where('recycle', false)->whereNotNull('last_position')->orderBy('id')->each(function (object $list) {
            $items = DB::table('autolist_items')->where('autolist_id', $list->id)->orderBy('position')->orderBy('id')->get(['id', 'position', 'times_used']);
            [$behind, $pending] = $items->partition(fn (object $i) => [(int) $i->position, (int) $i->id] <= [(int) $list->last_position, (int) $list->last_item_id]);
            $stranded = $behind->where('times_used', 0);

            if ($stranded->isEmpty()) {
                return;
            }
            foreach ($stranded->concat($pending)->values() as $n => $item) {
                DB::table('autolist_items')->where('id', $item->id)->update(['position' => $list->last_position + 1 + $n]);
            }
        });
    }

    /** Correccion de datos: las posiciones nuevas tambien valen para la version anterior. */
    public function down(): void {}
};
