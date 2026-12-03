<?php

use App\Services\Studio\StudioDocumentMigration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->rebase(1);
    }

    public function down(): void
    {
        $this->rebase(-1);
    }

    private function rebase(int $direction): void
    {
        // Translation is relative to each immediate parent and must be applied once to every row.
        $properties = $direction > 0 ? ['group', 'mask'] : ['group'];
        DB::transaction(fn () => app(StudioDocumentMigration::class)->rewrite($properties, function (stdClass $node) use ($direction): void {
            // Unsupported line masks are discarded on upgrade.
            if ($direction > 0 && ($node->type ?? null) === 'line') {
                unset($node->mask);
            }
            if (($node->type ?? null) !== 'group' || ! is_array($node->elements ?? null)) {
                return;
            }

            $stroke = $node->strokeWidth ?? 0;
            $dx = $direction * (($node->width + $stroke) / 2);
            $dy = $direction * (($node->height + $stroke) / 2);
            foreach ($node->elements as $child) {
                $child->x += $dx;
                $child->y += $dy;
            }
        }, 'Se actualizó la geometría del diseño. Reintenta la exportación.', createRevision: true));
    }
};
