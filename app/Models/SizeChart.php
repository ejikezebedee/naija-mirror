<?php

namespace App\Models;

use App\Services\Shop\Legal\SizeTable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A size table of the owner, for one or more products. Every number is typed by the owner; the site only adds inches to centimetres,
 * or the other way round.
 *
 * @property string $name
 * @property 'garment'|'body' $measured
 * @property list<array{name: string, unit: 'cm'|'in'|null}> $columns without the size itself
 * @property list<array{size: string, cells: list<string>}> $sizes
 * @property string|null $note
 */
class SizeChart extends Model
{
    public const MEASURED = ['garment' => 'The T-shirt, lying flat', 'body' => 'The body of the person'];

    protected $fillable = ['name', 'measured', 'columns', 'sizes', 'note'];

    protected function casts(): array
    {
        return ['columns' => 'array', 'sizes' => 'array'];
    }

    /** @return HasMany<ProductLabel, $this> */
    public function labels(): HasMany
    {
        return $this->hasMany(ProductLabel::class);
    }

    /** As the owner types it. */
    public function text(): string
    {
        return SizeTable::text($this->columns, $this->sizes);
    }

    /** @return list<string> sizes of the product that are not in the table */
    public function lacks(Product $product): array
    {
        return array_values(array_diff(array_map(strval(...), array_keys($product->options ?? [])), array_column($this->sizes, 'size')));
    }
}
