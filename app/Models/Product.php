<?php

namespace App\Models;

use App\Enums\ProductType;
use App\Support\Cart;
use App\Support\Money;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Something in the shop, sold through the site's own cart (App\Services\Shop\ShopCheckout), or on another site when
 * buy_url is set. Until everything needed to sell it is there (missing()), it shows as "Available soon", never as a
 * button that does nothing. Every price is the owner's: an empty currency stays empty, nothing is converted.
 *
 * @property string|null $sku the owner's code; each size adds its own ending (App\Services\Shop\Stock)
 * @property ProductType $type
 * @property int|null $price_minor
 * @property string $currency
 * @property array<string, int>|null $other_prices
 * @property array<string, int|null>|null $options sizes, each with how many are left (null = no limit)
 * @property int|null $stock how many are left of a product without sizes (null = no limit)
 * @property string|null $file_path the file buyers download, on the private disk
 * @property string|null $file_name
 * @property int|null $file_size
 * @property array<string, int>|null $pictures the other sides, by view (VIEWS): media ids
 * @property array<string, array{0: float|int, 1: float|int}>|null $size_guide centimetres: width across the chest, length
 * @property string|null $details one fact on each line
 * @property int|null $collection_id
 * @property string|null $summary one line, for the page and for Google
 * @property string|null $colour
 * @property string|null $barcode GTIN: 8, 12, 13 or 14 numbers
 * @property list<string>|null $tags
 * @property array<string, string>|null $specs by SPECS, only what the owner filled in
 * @property bool $design_preview the pictures show a design, not a photo of the real thing
 * @property \Illuminate\Support\Carbon|null $publish_at shown from then on (shop:publish-due sets "published")
 * @property \Illuminate\Support\Carbon|null $archived_at
 * @property array{areas: array<string, array{w: int|float, h: int|float, safe: int|float}>, min_dpi: int|float, min_text: int|float, min_line: int|float, shirt?: string, extra?: array<string, int>}|null $studio what the printer can print, from the owner; without it customers cannot design this
 * @property string|null $sample_path a short part of a song everyone may hear
 */
class Product extends Model
{
    public const CURRENCIES = Money::CURRENCIES;

    /** What a buyer can do: buy it here, buy it on another site, or neither. */
    public const ON_SITE = 'site';

    public const ELSEWHERE = 'elsewhere';

    public const SOLD_OUT = 'sold_out';

    public const SOON = 'soon';

    /** Sides of a product. The front is media_id; the others are in "pictures". */
    public const VIEWS = ['front' => 'Front', 'back' => 'Back', 'side' => 'Side', 'worn' => 'Worn', 'detail' => 'Close-up'];

    /** Facts about the thing itself, in the order buyers read them. None is ever filled in by the site. */
    public const SPECS = ['material' => 'Material', 'fabric_weight' => 'Fabric weight', 'weight' => 'Weight', 'care' => 'Washing and care', 'safety' => 'Safety', 'maker' => 'Made by', 'origin' => 'Made in', 'production' => 'Time to make it', 'returns' => 'Returns'];

    /** Not a column: see withDesign(). */
    private int $printedSides = 0;

    protected $fillable = ['studio', 'barcode', 'collection_id', 'summary', 'colour', 'tags', 'specs', 'design_preview', 'publish_at', 'archived_at', 'name', 'slug', 'sku', 'type', 'description', 'price_minor', 'currency', 'other_prices', 'media_id', 'buy_url', 'published', 'position', 'options', 'stock', 'file_path', 'file_name', 'file_size', 'pictures', 'size_guide', 'details', 'sample_path'];

    protected function casts(): array
    {
        return ['type' => ProductType::class, 'price_minor' => 'integer', 'other_prices' => 'array', 'published' => 'boolean', 'position' => 'integer',
            'options' => 'array', 'stock' => 'integer', 'file_size' => 'integer', 'pictures' => 'array', 'size_guide' => 'array',
            'studio' => 'array', 'tags' => 'array', 'specs' => 'array', 'design_preview' => 'boolean', 'publish_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /** An address nobody else has. It is chosen once, so shared links keep working when the name changes. */
    public static function freeSlug(string $name): string
    {
        $slug = $base = Str::limit(Str::slug($name) ?: 'product', 150, '');
        for ($n = 2; self::query()->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** False while a release is under way and its tables are not there yet. */
    public static function hasCatalogue(): bool
    {
        return Tables::ready('product_collections');
    }

    /** @return BelongsTo<ProductCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(ProductCollection::class, 'collection_id');
    }

    /** @return HasMany<ProductChange, $this> newest first */
    public function history(): HasMany
    {
        return $this->hasMany(ProductChange::class)->orderByDesc('id');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<StockMovement, $this> newest first */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->orderByDesc('id');
    }

    /** @return Collection<string, Media> what buyers may see, by view, front first */
    public function gallery(): Collection
    {
        $ids = ['front' => $this->media_id] + ($this->pictures ?? []);
        $media = Media::query()->whereKey(array_filter($ids))->get()->keyBy('id');

        return collect(self::VIEWS)->map(fn (string $label, string $view) => $media->get($ids[$view] ?? 0))->filter(fn (?Media $m) => $m?->isPublic() === true);
    }

    /** Its pictures show a design of a T-shirt, not a photo. */
    public function isDesign(): bool
    {
        return $this->design_preview && $this->type === ProductType::Clothing;
    }

    /** @return list<string> */
    public function facts(): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", (string) $this->details)), fn (string $line) => $line !== ''));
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

    /** This product with the customer's own design on so many sides: a copy whose prices include them. Never save it. */
    public function withDesign(int $sides): static
    {
        $copy = clone $this;
        $copy->printedSides = $sides;

        return $copy;
    }

    /** @return array<string, int> the owner's prices by currency, dollars first */
    public function prices(): array
    {
        $all = ($this->price_minor === null ? [] : [$this->currency => $this->price_minor]) + ($this->other_prices ?? []);
        if ($this->printedSides > 0) {
            // Only where the owner chose what a printed side costs.
            $extra = $this->studio['extra'] ?? [];
            $all = array_intersect_key($all, $extra);
            foreach ($all as $code => $minor) {
                $all[$code] = $minor + $this->printedSides * $extra[$code];
            }
        }

        return array_filter(array_map(fn (string $code) => $all[$code] ?? null, array_combine(array_keys(Money::WORLD), array_keys(Money::WORLD))), fn (?int $minor) => $minor !== null);
    }

    public function isFree(): bool
    {
        return $this->price_minor === 0 && $this->printedSides === 0;
    }

    public function priceIn(string $currency): ?int
    {
        return $this->isFree() ? 0 : ($this->prices()[$currency] ?? null);
    }

    /** "€12", or "About €12" when the buyer is charged in another currency. */
    public function priceLabelIn(string $currency): string
    {
        $charged = match ($this->state()) {
            self::ELSEWHERE => $this->currency,
            self::ON_SITE => Shop::chargeCurrency($currency, [$this]),
            default => $currency,
        };

        return ($charged === $currency ? '' : 'About ').Money::label((int) $this->priceIn($currency), $currency);
    }

    public function state(): string
    {
        return match (true) {
            $this->buy_url !== null => self::ELSEWHERE,
            $this->isSoldOut() => self::SOLD_OUT,
            $this->missing() !== [] => self::SOON,
            default => self::ON_SITE,
        };
    }

    /** Customers may design this T-shirt themselves. */
    public function hasStudio(): bool
    {
        return self::studioIsOpen() && $this->type === ProductType::Clothing && $this->buy_url === null && ($this->studio['areas'] ?? []) !== [];
    }

    public static function studioIsOpen(): bool
    {
        return Tables::ready('designs') && ShopSwitch::Studio->isOn();
    }

    /** Sent by post, unlike a file. */
    public function isPosted(): bool
    {
        return $this->type === ProductType::Clothing;
    }

    /** @return list<string> what the owner still has to do before the site can sell this, in their words */
    public function missing(): array
    {
        if ($this->buy_url !== null) {
            return [];
        }
        $missing = [];
        if (! ShopSwitch::Orders->isOn()) {
            $missing[] = '“'.ShopSwitch::Orders->label().'” switched on';
        }
        if ($this->prices() === []) {
            $missing[] = 'a price';
        }
        if (! $this->isPosted() && $this->file_path === null) {
            $missing[] = 'the file buyers get';
        }
        if (! $this->isFree() && Shop::gateway() === null) {
            $missing[] = 'Paystack connected';
        } elseif ($this->isPosted() && ! Shop::delivers()) {
            $missing[] = 'a delivery price';
        } elseif ($this->prices() !== [] && ! $this->canBeCharged()) {
            $missing[] = Shop::takes() === ['NGN'] ? 'a price in naira' : 'a price in dollars or naira';
        }

        return $missing;
    }

    private function canBeCharged(): bool
    {
        $zones = $this->isPosted() ? [Shop::HOME, Shop::ABROAD] : [null];

        return collect($zones)->contains(fn (?string $zone) => Shop::chargeCurrency('NGN', [$this], $zone) !== null);
    }

    public function isSoldOut(): bool
    {
        return $this->options ? ! collect($this->options)->contains(fn (?int $left) => $left !== 0) : $this->stock === 0;
    }

    /** Whether this is a size it comes in; null for a product without sizes. */
    public function hasOption(?string $option): bool
    {
        return $this->options ? $option !== null && array_key_exists($option, $this->options) : $option === null;
    }

    /** The most one buyer can take now. A file is bought once. */
    public function most(?string $option): int
    {
        $left = $this->options ? $this->options[(string) $option] ?? null : $this->stock;

        return min($left ?? Cart::MAX_QUANTITY, $this->isPosted() ? Cart::MAX_QUANTITY : 1);
    }

    /** False when fewer were left than were paid for. The row must be locked. */
    public function takeFromStock(?string $option, int $quantity): bool
    {
        if (! $this->hasOption($option)) {
            return false;
        }
        $left = $this->options ? $this->options[(string) $option] : $this->stock;
        if ($left === null) {
            return true;
        }
        $after = max(0, $left - $quantity);
        $this->update($this->options ? ['options' => array_replace($this->options, [(string) $option => $after])] : ['stock' => $after]);

        return $left >= $quantity;
    }

    public function url(): string
    {
        return route('shop.product', $this->slug);
    }
}
