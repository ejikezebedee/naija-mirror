<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One right given to one colleague on top of their role, for good or until a day. Only rights in Role::GRANTABLE work.
 *
 * @property int $id
 * @property int $user_id
 * @property string $ability
 * @property int|null $granted_by
 * @property \Illuminate\Support\Carbon|null $until
 */
class StaffGrant extends Model
{
    protected $fillable = ['user_id', 'ability', 'until', 'granted_by'];

    protected function casts(): array
    {
        return ['until' => 'datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereIn('ability', array_keys(Role::GRANTABLE))->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>', now()));
    }

    public function label(): string
    {
        return (Role::GRANTABLE[$this->ability] ?? $this->ability).($this->until ? ', until '.$this->until->format('j F Y') : '');
    }
}
