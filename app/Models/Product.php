<?php

namespace App\Models;

use App\Enums\ProductType;
use App\Services\Shop\Files\Versions;
use App\Services\Shop\Legal\PriceMemory;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\Shipping\Zones;
use App\Services\Shop\Stock;
use App\Support\Cart;
use App\Support\Money;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
 * @property int|null $low_at tell the owner when so many or fewer are left
 * @property array{kind: string, note: string, most: int}|null $later sold when none is left, with the owner's own words about when it comes
 * @property list<int>|null $related products the owner chose to go with it, in this order
 * @property list<string>|null $wants sides (VIEWS) that must have a picture before it is shown
 * @property string|null $sample_path a short part of a song everyone may hear
 */
class Product extends Model
{
    public const CURRENCIES = Money::CURRENCIES;

    /** What a buyer can do: buy it here, buy it on another site, or neither. */
    /** Stands for “no limit” where pieces are counted. The cart has its own limit for one buyer. */
    public const PLENTY = 1_000_000;

    public const ON_SITE = 'site';

    public const ELSEWHERE = 'elsewhere';

    public const SOLD_OUT = 'sold_out';

    public const SOON = 'soon';

    /** Sides of a product. The front is media_id; the others are in "pictures". */
    public const VIEWS = ['front' => 'Front', 'back' => 'Back', 'side' => 'Side', 'worn' => 'Worn', 'detail' => 'Close-up'];

    /** Facts about the thing itself, in the order buyers read them. None is ever filled in by the site. */
    public const SPECS = ['brand' => 'Brand', 'for' => 'For whom', 'edition' => 'Limited edition', 'material' => 'Material', 'fabric_weight' => 'Fabric weight', 'weight' => 'Weight', 'care' => 'Washing and care', 'safety' => 'Safety', 'maker' => 'Made by', 'origin' => 'Made in', 'production' => 'Time to make it', 'returns' => 'Returns'];

    /** What a buyer reads beside a size that comes later. */
    public const LATER = ['preorder' => 'Preorder', 'backorder' => 'Sent later'];

    /** @var array<string, int>|null */
    private ?array $owed = null;

    /** @var array{0: array<string, mixed>, 1: array<string, int>|null, 2: string}|null what stateShown() was worked out from, and the answer */
    private ?array $shown = null;

    /** Not a column: see withDesign(). */
    private int $printedSides = 0;

    protected $fillable = ['related', 'wants', 'low_at', 'later', 'studio', 'barcode', 'collection_id', 'summary', 'colour', 'tags', 'specs', 'design_preview', 'publish_at', 'archived_at', 'name', 'slug', 'sku', 'type', 'description', 'price_minor', 'currency', 'other_prices', 'media_id', 'buy_url', 'published', 'position', 'options', 'stock', 'file_path', 'file_name', 'file_size', 'pictures', 'size_guide', 'details', 'sample_path'];

    protected static function booted(): void
    {
        static::saved(function (self $product): void {
            Versions::follow($product);
            if ($product->wasRecentlyCreated || $product->wasChanged(['price_minor', 'currency', 'other_prices', 'published', 'archived_at'])) {
                PriceMemory::note($product);
            }
        });
    }

    protected function casts(): array
    {
        return ['type' => ProductType::class, 'price_minor' => 'integer', 'other_prices' => 'array', 'published' => 'boolean', 'position' => 'integer',
            'options' => 'array', 'stock' => 'integer', 'file_size' => 'integer', 'pictures' => 'array', 'size_guide' => 'array',
            'related' => 'array', 'wants' => 'array', 'low_at' => 'integer', 'later' => 'array', 'studio' => 'array', 'tags' => 'array', 'specs' => 'array', 'design_preview' => 'boolean', 'publish_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    /** The picture on the front; none when it may be used for news only (what staff chose stays in media_id). */
    public function getMediaAttribute(): ?Media
    {
        return Media::forSaleOnly($this->getRelationValue('media'));
    }

    /** An address nobody else has. It is chosen once, so shared links keep working when the name changes. */
    public static function freeSlug(string $name): string
    {
        $slug = $base = Str::limit(Str::slug($name) ?: 'product', 150, '');
        // These are pages of the shop itself.
        for ($n = 2; in_array($slug, ['help', 'withdraw', 'suggest', 'compare', 'seen', 'recalls'], true) || self::query()->where('slug', $slug)->exists(); $n++) {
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

    /** @return HasOne<ProductLabel, $this> ask ProductLabel::ready() first */
    public function label(): HasOne
    {
        return $this->hasOne(ProductLabel::class);
    }

    /** What the owner says beside it; null when nothing, or while a release is under way. */
    public function said(): ?ProductLabel
    {
        return ProductLabel::ready() ? $this->label : null;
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

        return collect(self::VIEWS)->map(fn (string $label, string $view) => $media->get($ids[$view] ?? 0))->filter(fn (?Media $m) => Media::forSaleOnly($m)?->isPublic() === true);
    }

    /** @return list<string> the pictures the owner wants first and buyers could not see yet, in words */
    public function waitsFor(): array
    {
        $wants = $this->wants ?? [];

        return $wants === [] ? [] : array_values(array_map(mb_strtolower(...), array_diff_key(array_intersect_key(self::VIEWS, array_flip($wants)), $this->gallery()->all())));
    }

    /** @return list<string> "Sport, sport, Green" is two tags */
    public static function tagsFrom(string $text): array
    {
        return collect(explode(',', $text))->map(fn (string $tag) => mb_substr(trim($tag), 0, 40))->filter(fn (string $tag) => $tag !== '')->unique(fn (string $tag) => mb_strtolower($tag))->take(12)->values()->all();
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
        $query->where('published', true)->orderBy('position')->orderByDesc('id')->afterQuery(function (mixed $found): void {
            // While the products are read, so a fault of the shop stays inside Rooms::products() and never reaches the news.
            if ($found instanceof \Illuminate\Database\Eloquent\Collection) {
                Stock::knowOwed($found->whereInstanceOf(self::class));
                ProductLabel::know($found->whereInstanceOf(self::class));
            }
        });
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
        $copy->shown = null;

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
        $charged = match ($this->stateShown()) {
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

    /**
     * The same for a page that only shows it, worked out once and not again for every currency. It is worked out anew as soon as anything
     * of the product or of what is owed changed. Whoever sells it (cart, checkout) asks state().
     */
    public function stateShown(): string
    {
        if ($this->shown === null || $this->shown[0] !== $this->attributes || $this->shown[1] !== $this->owed) {
            $state = $this->state();
            $this->shown = [$this->attributes, $this->owed, $state];
        }

        return $this->shown[2];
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
            // Where every delivery price depends on the weight, a product without one cannot be sent anywhere.
            $missing[] = $this->isPosted() && Zones::weigh() && Load::grams([['product' => $this, 'quantity' => 1]]) === null ? 'its weight, or a delivery price in the same currency'
                : (Shop::takes() === ['NGN'] ? 'a price in naira' : 'a price in dollars or naira');
        }

        return $missing;
    }

    private function canBeCharged(): bool
    {
        $zones = $this->isPosted() ? Shop::zones() : [null];
        $grams = Load::grams([['product' => $this, 'quantity' => 1]]);

        return collect($zones)->contains(fn (?string $zone) => Shop::chargeCurrency('NGN', [$this], $zone, $grams) !== null);
    }

    public function isSoldOut(): bool
    {
        foreach (array_keys($this->options ?: ['' => 0]) as $option) {
            if ($this->leftOf((string) $option) !== 0 || $this->comesLater((string) $option)) {
                return false;
            }
        }

        return true;
    }

    /** How many a new buyer can have now, without those owed to people who paid already; null = no limit. */
    public function leftOf(?string $option): ?int
    {
        $left = $this->options ? $this->options[(string) $option] ?? null : $this->stock;

        return $left === null || $left === 0 || ! $this->isPosted() || ! Stock::hasBook() ? $left : max(0, $left - $this->owes($option));
    }

    /** None is left, but it is sold with the owner's words about when it comes. */
    public function comesLater(?string $option): bool
    {
        $left = $this->options ? $this->options[(string) $option] ?? null : $this->stock;

        return $this->later() !== null && $this->leftOf($option) === 0 && $this->later()['most'] > $this->owes($option) - (int) $left;
    }

    /** Some size comes later. */
    public function hasLater(): bool
    {
        return $this->laterSizes() !== [];
    }

    /** "Preorder", or "L and XL: preorder" while other sizes are here. */
    public function laterLabel(): string
    {
        $label = self::LATER[$this->later()['kind'] ?? 'preorder'];
        $sizes = $this->laterSizes();

        return count($sizes) === count($this->options ?: ['']) ? $label : collect($sizes)->join(', ', ' and ').': '.mb_strtolower($label);
    }

    /** @return list<string> */
    private function laterSizes(): array
    {
        return $this->later() === null ? [] : array_values(array_filter(array_map('strval', array_keys($this->options ?: ['' => 0])), fn (string $option) => $this->comesLater($option)));
    }

    /** Nothing is here now; everything still sold comes later. */
    public function onlyLater(): bool
    {
        return $this->hasLater() && collect(array_keys($this->options ?: ['' => 0]))->every(fn (int|string $option) => $this->leftOf((string) $option) === 0);
    }

    /** @param  array<string, int>  $owed  by size (Stock::knowOwed) */
    public function knowOwed(array $owed): void
    {
        $this->owed = $owed;
    }

    /** How many of a size people paid for that are not there; more than there are when it is above the number. */
    public function owes(?string $option): int
    {
        $this->owed ??= $this->exists ? Stock::owed($this->id) : [];

        return $this->owed[(string) $option] ?? 0;
    }

    /** @return array{kind: string, note: string, most: int}|null */
    public function later(): ?array
    {
        return Stock::hasBook() && $this->isPosted() && $this->later !== null && ShopSwitch::Later->isOn() ? $this->later : null;
    }

    /** Whether this is a size it comes in; null for a product without sizes. */
    public function hasOption(?string $option): bool
    {
        return $this->options ? $option !== null && array_key_exists($option, $this->options) : $option === null;
    }

    /**
     * The most one buyer can take now. A file is bought once.
     *
     * @param  array{held: int, owed: int, later: int}|null  $promised  as for room()
     */
    public function most(?string $option, ?int $ownOrder = null, ?array $promised = null): int
    {
        return min(array_sum($this->room($option, $ownOrder, $promised)), $this->isPosted() ? Cart::MAX_QUANTITY : 1);
    }

    /**
     * What a buyer can have now, and what they can have later. Unlike leftOf() it also leaves out pieces held for people
     * who are paying at this moment, but not for the buyer's own order.
     *
     * @param  array{held: int, owed: int, later: int}|null  $promised  when it was read for many at once (Stock::promisedOf)
     * @return array{now: int, later: int}
     */
    public function room(?string $option, ?int $ownOrder = null, ?array $promised = null): array
    {
        $left = $this->options ? $this->options[(string) $option] ?? null : $this->stock;
        if ($left === null) {
            return ['now' => self::PLENTY, 'later' => 0];
        }
        if (! Stock::hasBook()) {
            return ['now' => $left, 'later' => 0];
        }
        $promised ??= Stock::promised($this->id, (string) $option, $ownOrder);
        $free = $left - $promised['held'] - $promised['owed'];
        $later = $this->later();

        return ['now' => max(0, $free), 'later' => $later === null ? 0 : max(0, $later['most'] - max(0, -$free) - $promised['later'])];
    }

    /** Takes pieces away and says how many were not there. The row must be locked. */
    public function takeFromStock(?string $option, int $quantity): int
    {
        if (! $this->hasOption($option)) {
            return $quantity;
        }
        $left = $this->options ? $this->options[(string) $option] : $this->stock;
        if ($left === null) {
            return 0;
        }
        $this->setLeft($option, max(0, $left - $quantity));

        return max(0, $quantity - $left);
    }

    /** The row must be locked, and App\Services\Shop\Stock::record() must follow. */
    public function setLeft(?string $option, int $left): void
    {
        $this->update($this->options ? ['options' => array_replace($this->options, [(string) $option => $left])] : ['stock' => $left]);
    }

    public function url(): string
    {
        return route('shop.product', $this->slug);
    }
}
