<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's design they still work on. What is printed is an OrderArtwork, never this.
 *
 * @property string $uuid
 * @property string $owner Studio::owner()
 * @property int|null $product_id
 * @property string $name
 * @property array{sides: array<string, list<array<string, mixed>>>} $content App\Services\Studio\DesignContent
 * @property int $revision goes up with every save
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read Product|null $product
 */
class Design extends Model
{
    protected $fillable = ['uuid', 'owner', 'product_id', 'name', 'content', 'revision'];

    protected function casts(): array
    {
        return ['content' => 'array', 'revision' => 'integer', 'product_id' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasMany<DesignVersion, $this> newest first */
    public function versions(): HasMany
    {
        return $this->hasMany(DesignVersion::class)->orderByDesc('revision');
    }

    public static function uses(string $file): bool
    {
        return self::query()->where('content', 'like', '%'.$file.'%')->exists()
            || DesignVersion::query()->where('content', 'like', '%'.$file.'%')->exists();
    }
}
