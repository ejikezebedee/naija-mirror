<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file a product has or had (App\Services\Shop\Files\Versions).
 *
 * @property int $id
 * @property int $product_id
 * @property int $number
 * @property string|null $label the owner's own name for it, like "2.0"
 * @property string|null $note what is new in it
 * @property string $file_path
 * @property string $file_name
 * @property int $file_size
 * @property bool $tell
 * @property \Illuminate\Support\Carbon|null $told_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Product $product
 */
class ProductVersion extends Model
{
    protected $fillable = ['product_id', 'number', 'label', 'note', 'file_path', 'file_name', 'file_size', 'tell', 'told_at', 'user_id'];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'file_size' => 'integer', 'tell' => 'boolean', 'told_at' => 'datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function name(): string
    {
        return $this->label ?? (string) $this->number;
    }

    /** "WAV, 41.5 MB" */
    public function kind(): string
    {
        return strtoupper(pathinfo($this->file_name, PATHINFO_EXTENSION)).', '.max(0.1, round($this->file_size / 1048576, 1)).' MB';
    }
}
