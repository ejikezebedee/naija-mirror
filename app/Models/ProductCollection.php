<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Products that belong together, with a page of their own.
 *
 * @property string $name
 * @property string $slug
 * @property string|null $slogan
 */
class ProductCollection extends Model
{
    protected $fillable = ['name', 'slug', 'slogan'];

    /** An address nobody else has. It is chosen once, so shared links keep working when the name changes. */
    public static function freeSlug(string $name): string
    {
        $slug = $base = Str::limit(Str::slug($name) ?: 'collection', 150, '');
        for ($n = 2; self::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'collection_id');
    }

    public function url(): string
    {
        return route('shop.collection', $this->slug);
    }
}
