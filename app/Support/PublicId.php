<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PublicId
{
    public const FORMAT = 'uuid';

    public static function requireUuid(mixed $value, string $attribute): string
    {
        if (! Str::isUuid($value)) {
            throw ValidationException::withMessages([$attribute => ["{$attribute} debe ser un UUID."]]);
        }

        return $value;
    }

    public static function query(Builder $query, mixed $value, string $attribute): Builder
    {
        return $query->where($query->qualifyColumn('uuid'), self::requireUuid($value, $attribute));
    }

    /**
     * @param  class-string<Model>  $model
     * @return Closure(string, mixed, Closure): void
     */
    public static function exists(string $model, ?Closure $scope = null): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($model, $scope): void {
            $query = $model::query();
            $scope?->__invoke($query);

            if (! Str::isUuid($value) || ! $query->where('uuid', $value)->exists()) {
                $fail('validation.exists')->translate();
            }
        };
    }

    public static function resolve(Builder $query, mixed $uuid, string $attribute): ?int
    {
        if ($uuid === null) {
            return null;
        }

        $id = Str::isUuid($uuid) ? $query->where('uuid', $uuid)->value($query->getModel()->getQualifiedKeyName()) : null;

        return $id === null
            ? throw ValidationException::withMessages([$attribute => [__('validation.exists', ['attribute' => $attribute])]])
            : (int) $id;
    }

    /**
     * Translate the declared fields after HTTP validation. Wildcards preserve keys, order and
     * validation error paths, and all references to the same resource use one scoped query.
     *
     * @param  list<string>  $paths
     */
    public static function resolveFields(array $data, Builder $query, array $paths, bool $ignoreMissing = false): array
    {
        $fields = Arr::dot($data);
        $references = [];
        foreach ($fields as $field => $value) {
            if ($value !== null && Str::is($paths, $field)) {
                if (! Str::isUuid($value)) {
                    throw ValidationException::withMessages([$field => [__('validation.uuid', ['attribute' => $field])]]);
                }
                $references[$field] = $value;
            }
        }
        if ($references === []) {
            return $data;
        }
        $ids = $query->whereIn('uuid', array_unique($references))->pluck($query->getModel()->getQualifiedKeyName(), 'uuid');
        foreach ($references as $field => $uuid) {
            $id = $ids[$uuid] ?? null;
            if ($id === null && ! $ignoreMissing) {
                throw ValidationException::withMessages([$field => [__('validation.exists', ['attribute' => $field])]]);
            }
            Arr::set($data, $field, $id === null ? null : (int) $id);
        }

        return $data;
    }
}
