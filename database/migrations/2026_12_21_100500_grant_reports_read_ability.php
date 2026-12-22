<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const WRITE = 'reports:write';

    private const READ = 'reports:read';

    /** Consultar un informe pasa a exigir `reports:read` (BE-18): quien ya podia generarlos conserva lo que podia hacer. */
    public function up(): void
    {
        $this->rewrite(fn (array $abilities): array => array_values(array_unique([...$abilities, self::READ])));
    }

    /** Solo deshace lo que concede `up()`: una clave de solo lectura no lleva `reports:write` y no se toca. */
    public function down(): void
    {
        $this->rewrite(fn (array $abilities): array => array_values(array_diff($abilities, [self::READ])));
    }

    /** @param callable(list<string>): list<string> $change */
    private function rewrite(callable $change): void
    {
        DB::transaction(function () use ($change): void {
            // Los codigos OAuth aun canjeables llevan la lista que se copiara al token.
            foreach (['oauth_auth_codes', 'personal_access_tokens'] as $table) {
                DB::table($table)->select('id', 'abilities')->whereNotNull('abilities')->lockForUpdate()
                    ->chunkById(250, function (Collection $rows) use ($table, $change): void {
                        foreach ($rows as $row) {
                            $current = json_decode($row->abilities);
                            if (! is_array($current) || ! in_array(self::WRITE, $current, true)) {
                                continue;
                            }
                            DB::table($table)->where('id', $row->id)->update(['abilities' => json_encode($change($current), JSON_THROW_ON_ERROR)]);
                        }
                    });
            }
        }, attempts: 3);
    }
};
