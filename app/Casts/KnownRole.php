<?php

namespace App\Casts;

use App\Enums\Role;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A role, where one this version does not know (after going back to an older release) means no access. The stored value
 * is kept: nothing is written back unless somebody chooses a role.
 *
 * @implements CastsAttributes<Role, Role|string>
 */
final class KnownRole implements CastsAttributes
{
    public bool $withoutObjectCaching = true;

    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): Role
    {
        return Role::tryFrom((string) $value) ?? Role::Reader;
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        return ($value instanceof Role ? $value : Role::from((string) $value))->value;
    }
}
