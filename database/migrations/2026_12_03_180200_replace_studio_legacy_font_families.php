<?php

use App\Services\Studio\StudioDocumentMigration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->rewriteFamilies(['georgia' => 'Lora', 'times new roman' => 'Lora', 'verdana' => 'Inter', 'trebuchet ms' => 'Inter']);
    }

    public function down(): void
    {
        // Lossy: Times New Roman and Trebuchet MS cannot be recovered. Native Lora and Inter also become legacy families.
        $this->rewriteFamilies(['lora' => 'Georgia', 'inter' => 'Verdana']);
    }

    private function rewriteFamilies(array $replacement): void
    {
        app(StudioDocumentMigration::class)->rewrite(['fontFamily'], function (stdClass $node) use ($replacement): void {
            if (! is_string($node->fontFamily ?? null)) {
                return;
            }
            $node->fontFamily = preg_replace_callback('/[^,]+/', function (array $token) use ($replacement): string {
                $family = trim($token[0]);
                $name = $replacement[strtolower($family)] ?? null;

                return $name === null ? $token[0] : str_replace($family, $name, $token[0]);
            }, $node->fontFamily);
        }, 'Se actualizó el motor tipográfico; reintenta la exportación', restartAll: true);
        // MCP preview keys include the catalog version, even for revisions whose JSON did not change.
        DB::table('brands')->increment('studio_font_catalog_version');
    }
};
