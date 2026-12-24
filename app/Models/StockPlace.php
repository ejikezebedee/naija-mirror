<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A place besides the main one where pieces are kept: another room, a warehouse, a friend's house.
 *
 * @property string $name
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $closed_at no longer used; its history stays
 */
class StockPlace extends Model
{
    protected $fillable = ['name', 'note', 'closed_at'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    /** @param  \Illuminate\Database\Eloquent\Builder<StockPlace>  $places */
    public function scopeUsed(\Illuminate\Database\Eloquent\Builder $places): void
    {
        $places->whereNull('closed_at')->orderBy('name');
    }

    /** @return HasMany<StockLevel, $this> */
    public function levels(): HasMany
    {
        return $this->hasMany(StockLevel::class, 'place_id');
    }
}
