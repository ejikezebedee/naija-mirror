<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Counting what is really there, at one place.
 *
 * @property int|null $place_id null = the main place
 * @property string $place_name
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class Stocktake extends Model
{
    protected $fillable = ['place_id', 'place_name', 'user_id', 'closed_at'];

    protected function casts(): array
    {
        return ['place_id' => 'integer', 'closed_at' => 'datetime'];
    }

    /** @return HasMany<StocktakeLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StocktakeLine::class);
    }
}
