<?php

namespace App\Models;

use App\Enums\ProductType;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something in the shop. The site takes no payment itself: "Buy" opens buy_url, the seller's checkout page for this
 * product. Without one the product shows as "Available soon", never as a button that does nothing.
 *
 * @property ProductType $type
 * @property array<string, int>|null $other_prices
 */
class Product extends Model
{
    public const CURRENCIES = Money::CURRENCIES;

    protected $fillable = ['name', 'slug', 'type', 'description', 'price_minor', 'currency', 'other_prices', 'media_id', 'buy_url', 'published', 'position'];

    protected function casts(): array
    {
        return ['type' => ProductType::class, 'price_minor' => 'integer', 'other_prices' => 'array', 'published' => 'boolean', 'position' => 'integer'];
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /** @param  Builder<Product>  $query */
    public function scopeOnSale(Builder $query): void
    {
        $query->where('published', true)->orderBy('position')->orderByDesc('id');
    }

    /** "₦5,000" or "$12.50"; null when no price was entered; "Free" for a price of zero. */
    public function priceLabel(): ?string
    {
        if ($this->price_minor === null) {
            return null;
        }
        if ($this->price_minor === 0) {
            return 'Free';
        }

        return Money::label($this->price_minor, $this->currency);
    }

    /** "About €12 or ₦20,000": a guide for buyers elsewhere. The checkout charges priceLabel(). */
    public function otherPricesLabel(): ?string
    {
        if (! $this->price_minor || ! $this->other_prices) {
            return null;
        }
        $prices = array_intersect_key($this->other_prices, Money::WORLD);
        unset($prices[$this->currency]);

        return $prices === [] ? null : 'About '.collect($prices)->map(fn (int $minor, string $code) => Money::label($minor, $code))->join(', ', ' or ');
    }

    public function url(): string
    {
        return route('shop.product', $this->slug);
    }
}
