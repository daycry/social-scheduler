<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** Las publicaciones de competidores salen en la web, la API y el MCP: necesitan un identificador publico (N-BE-16). */
    public function up(): void
    {
        Schema::table('competitor_posts', fn (Blueprint $table) => $table->char('uuid', 36)->nullable()->after('id'));

        DB::table('competitor_posts')->select(['id', 'created_at'])->chunkById(500, function ($rows): void {
            DB::transaction(function () use ($rows): void {
                foreach ($rows as $row) {
                    $createdAt = $row->created_at === null ? null : CarbonImmutable::parse($row->created_at, 'UTC');
                    DB::table('competitor_posts')->where('id', $row->id)->update(['uuid' => (string) Str::uuid7($createdAt)]);
                }
            });
        });

        Schema::table('competitor_posts', fn (Blueprint $table) => $table->unique('uuid'));
        Schema::table('competitor_posts', fn (Blueprint $table) => $table->char('uuid', 36)->nullable(false)->change());
    }

    public function down(): void
    {
        Schema::table('competitor_posts', fn (Blueprint $table) => $table->dropUnique(['uuid']));
        Schema::table('competitor_posts', fn (Blueprint $table) => $table->dropColumn('uuid'));
    }
};
