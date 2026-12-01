<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A newsroom desk (Politics desk, Business desk, Audio & video ...): the sections it covers and its people.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 */
class Desk extends Model
{
    protected $fillable = ['name', 'slug', 'description'];

    /** @return BelongsToMany<Category, $this> */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('is_lead')->orderBy('name');
    }

    /** @return HasMany<Assignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }
}
