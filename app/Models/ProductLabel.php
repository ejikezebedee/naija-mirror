<?php

namespace App\Models;

use App\Support\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * What the owner says about a product beside its price: size table, fibres, washing, who made it, safety, and where it may be sent.
 * Nothing is filled in by the site, and buyers see only what is filled in.
 *
 * @property int $product_id
 * @property int|null $size_chart_id
 * @property int|null $maker_id
 * @property int|null $responsible_id who answers for it in the EU, when the maker is not there
 * @property list<array{part: string|null, fibres: list<array{name: string, percent: float|int}>}>|null $fibres
 * @property bool $animal_parts
 * @property array<string, string>|null $care by App\Services\Shop\Legal\Care
 * @property string|null $identifier
 * @property string|null $warnings
 * @property string|null $warnings_de
 * @property bool $no_warnings the owner says that none are needed
 * @property bool $show_reduced
 * @property array{only: bool, countries: list<string>}|null $countries
 */
class ProductLabel extends Model
{
    protected $fillable = ['product_id', 'size_chart_id', 'maker_id', 'responsible_id', 'fibres', 'animal_parts', 'care', 'identifier', 'warnings', 'warnings_de', 'no_warnings', 'show_reduced', 'countries'];

    protected function casts(): array
    {
        return ['fibres' => 'array', 'animal_parts' => 'boolean', 'care' => 'array', 'no_warnings' => 'boolean', 'show_reduced' => 'boolean', 'countries' => 'array'];
    }

    public static function ready(): bool
    {
        return Tables::ready('product_labels');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<SizeChart, $this> */
    public function chart(): BelongsTo
    {
        return $this->belongsTo(SizeChart::class, 'size_chart_id');
    }

    /** @return BelongsTo<ShopMaker, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(ShopMaker::class, 'maker_id');
    }

    /** @return BelongsTo<ShopMaker, $this> */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(ShopMaker::class, 'responsible_id');
    }

    /**
     * Reads the labels of many products at once.
     *
     * @param  Collection<int, Product>  $products
     */
    public static function know(Collection $products): void
    {
        if ($products->isEmpty() || ! self::ready()) {
            return;
        }
        $labels = self::query()->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
        $products->each(fn (Product $p) => $p->setRelation('label', $labels->get($p->id)));
    }

    public function goesTo(string $country): bool
    {
        return $this->countries === null || in_array($country, $this->countries['countries'], true) === $this->countries['only'];
    }

    /** Whether buyers read anything of it beside the product. */
    public function speaks(): bool
    {
        return $this->instead() !== [] || $this->warnings_de !== null || $this->animal_parts || $this->identifier !== null || $this->countries !== null;
    }

    /** "95% Cotton, 5% Elastane"; null when no fibres are filled in. */
    public function madeOf(): ?string
    {
        return $this->fibres === null ? null : collect($this->fibres)->map(fn (array $part) => ($part['part'] === null ? '' : $part['part'].': ').collect($part['fibres'])->map(fn (array $one) => $one['percent'].'% '.$one['name'])->join(', '))->join('; ');
    }

    /** The owner's free words that something here says already. @return array<string, true> by Product::SPECS */
    public function instead(): array
    {
        return array_filter(['material' => $this->fibres !== null, 'care' => $this->care !== null, 'maker' => $this->maker_id !== null, 'safety' => $this->warnings !== null]);
    }

    /** What the European rules ask for beside an offer and is not there yet (docs/commerce/COMPLIANCE.md). @return list<string> */
    public function lacksForEu(): array
    {
        return array_values(array_filter([
            $this->fibres === null ? 'fibres' : null,
            $this->maker === null ? 'who made it' : null,
            $this->maker !== null && ! $this->maker->isInEu() && $this->responsible === null ? 'who answers for it in the EU' : null,
            $this->warnings === null && $this->warnings_de === null && ! $this->no_warnings ? 'safety information, or that none is needed' : null,
        ]));
    }
}
