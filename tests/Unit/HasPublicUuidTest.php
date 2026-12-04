<?php

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

test('HasPublicUuid generates a v7 UUID alongside the integer primary key', function () {
    expect(trait_exists(HasPublicUuid::class))->toBeTrue();

    Schema::create('public_uuid_test_models', function (Blueprint $table) {
        $table->id();
        $table->char('uuid', 36)->unique();
    });

    try {
        $model = new class extends Model
        {
            use HasPublicUuid;

            public $timestamps = false;

            protected $table = 'public_uuid_test_models';

            protected $fillable = ['uuid'];
        };

        $generated = $model->newQuery()->create()->refresh();
        $uuid = (string) Str::uuid7();
        $provided = $model->newQuery()->create(['uuid' => $uuid])->refresh();

        expect($generated->uniqueIds())->toBe(['uuid'])
            ->and(Str::isUuid($generated->uuid, 7))->toBeTrue()
            ->and($provided->uuid)->toBe($uuid)
            ->and($generated->getIncrementing())->toBeTrue()
            ->and($generated->getKeyType())->toBe('int')
            ->and($generated->getKey())->toBe(1)
            ->and($provided->getKey())->toBe(2)
            ->and($generated->getRouteKeyName())->toBe('id')
            ->and($generated->resolveRouteBinding('1')->getKey())->toBe(1)
            ->and($generated->toArray())->toBe(['id' => 1]);
    } finally {
        Schema::drop('public_uuid_test_models');
    }
});
