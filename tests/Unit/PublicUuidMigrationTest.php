<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

uses(TestCase::class);

test('PublicUuidMigration upgrades existing rows in batches and can be reapplied and rolled back', function () {
    $migrationPath = database_path('migrations/2026_12_04_090000_add_public_uuid_columns.php');
    $legacy = array_values(array_diff(glob(database_path('migrations/*.php')), [$migrationPath]));

    expect(Schema::getTables(Schema::getCurrentSchemaName()))->toBeEmpty('Use an empty test database for this migration test.');
    $this->artisan('migrate', ['--path' => $legacy, '--realpath' => true])->assertSuccessful();

    try {
        // A previous attempt already added an optional column and wrote one UUID.
        Schema::table('users', fn (Blueprint $table) => $table->char('uuid', 36)->nullable());
        $preserved = (string) Str::uuid7();
        DB::table('users')->insert(['name' => 'Preserved', 'email' => 'preserved@example.test', 'password' => 'unused', 'uuid' => $preserved]);
        $users = collect(range(1, 502))->map(fn (int $number) => [
            'name' => 'Legacy user',
            'email' => "legacy-{$number}@example.test",
            'password' => 'unused',
            'created_at' => $number === 1 ? '2021-08-03 14:02:01' : '2020-07-02 13:01:00',
        ]);
        $users->chunk(100)->each(fn ($batch) => DB::table('users')->insert($batch->all()));
        DB::table('passkeys')->insert([
            'user_id' => 2,
            'name' => 'Existing credential',
            'credential_id' => 'credential',
            'credential' => '{}',
        ]);

        // Simulate the late create migrations having run before F1 on an existing installation.
        foreach (['studio_ai_jobs', 'canva_jobs'] as $tableName) {
            if (Schema::hasColumn($tableName, 'uuid')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropUnique(['uuid']));
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn('uuid'));
            }
        }

        expect(is_file($migrationPath))->toBeTrue();
        $migration = require $migrationPath;
        $migration->up();

        $uuids = DB::table('users')->orderBy('id')->pluck('uuid');
        expect($uuids)->toHaveCount(503)
            ->and($uuids->unique())->toHaveCount(503)
            ->and($uuids->every(fn ($uuid) => Str::isUuid($uuid, 7)))->toBeTrue()
            ->and($uuids[0])->toBe($preserved)
            ->and(strcmp($uuids[502], $uuids[1]))->toBeLessThan(0)
            ->and(Uuid::fromString($uuids[502])->getDateTime()->format('Y-m-d H:i:s'))->toBe('2020-07-02 13:01:00')
            ->and(Str::isUuid(DB::table('passkeys')->where('user_id', 2)->value('uuid'), 7))->toBeTrue();

        $migration->up();
        expect(DB::table('users')->orderBy('id')->pluck('uuid')->all())->toBe($uuids->all())
            ->and(Schema::hasColumn('studio_ai_jobs', 'uuid'))->toBeTrue()
            ->and(Schema::hasColumn('canva_jobs', 'uuid'))->toBeTrue();

        $migration->down();
        expect(Schema::hasColumn('users', 'uuid'))->toBeFalse()
            ->and(Schema::hasIndex('users', ['uuid'], 'unique'))->toBeFalse()
            ->and(DB::table('users')->count())->toBe(503)
            ->and(DB::table('passkeys')->where('user_id', 2)->exists())->toBeTrue();
    } finally {
        $this->artisan('migrate:reset', ['--path' => $legacy, '--realpath' => true])->assertSuccessful();
        Schema::dropIfExists('migrations');
    }
});
