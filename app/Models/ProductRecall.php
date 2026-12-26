<?php

namespace App\Models;

use App\Services\ContentCache;
use App\Support\Rooms;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A product that is not safe: a recall, or a warning without giving it back. What the notice must say follows Articles 35 to 37 of
 * Regulation (EU) 2023/988 (docs/commerce/COMPLIANCE.md, C-06). A person writes it, publishes it and presses the button that
 * emails the buyers; the site does none of it by itself.
 *
 * @property int|null $product_id
 * @property string $product_name
 * @property 'recall'|'warning' $kind
 * @property 'draft'|'published'|'ended' $status
 * @property list<string>|null $sizes only these; null for all of them
 * @property \Illuminate\Support\Carbon|null $sold_from
 * @property \Illuminate\Support\Carbon|null $sold_until
 * @property string|null $identifier what stands on the product, and where
 * @property string|null $hazard
 * @property string|null $hazard_de
 * @property string|null $todo
 * @property string|null $todo_de
 * @property list<string>|null $remedies
 * @property bool $only_one the owner says that no second remedy is possible
 * @property string|null $phone free of charge
 * @property \Illuminate\Support\Carbon|null $published_at
 */
class ProductRecall extends Model
{
    public const KINDS = ['recall' => 'Product safety recall', 'warning' => 'Safety warning'];

    public const REMEDIES = ['repair' => 'We repair it', 'replace' => 'You get a new, safe one', 'refund' => 'You get your money back'];

    /** Article 36: words that make a danger sound smaller, and that nobody was hurt. */
    private const SOFT = ['voluntary', 'precaution', 'discretion', 'in rare', 'in specific situations', 'freiwillig', 'vorsorglich', 'im ermessen', 'in seltenen', 'in spezifischen situationen'];

    private const HARMLESS = '/\b(no|not any|without|keine?n?)\s+(\w+\s+)?(accident|injur|incident|unfall|unfälle|verletz|vorfall|vorfälle)/iu';

    /** After so many minutes an email that was started counts as broken off. */
    public const STUCK = 60;

    protected $fillable = ['product_id', 'product_name', 'kind', 'status', 'sizes', 'sold_from', 'sold_until', 'identifier', 'hazard', 'hazard_de', 'todo', 'todo_de', 'remedies', 'only_one', 'phone', 'user_id', 'published_at', 'ended_at'];

    protected function casts(): array
    {
        return ['sizes' => 'array', 'sold_from' => 'date', 'sold_until' => 'date', 'remedies' => 'array', 'only_one' => 'boolean', 'published_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public static function ready(): bool
    {
        return Tables::ready('product_recalls');
    }

    public static function isOpen(): bool
    {
        return Rooms::shopEnabled() && ShopSwitch::Recalls->isOn() && self::ready();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasMany<ProductRecallNotice, $this> */
    public function notices(): HasMany
    {
        return $this->hasMany(ProductRecallNotice::class, 'recall_id');
    }

    /** @return Collection<int, self> what everybody may read now, about one product or all of them */
    public static function current(?int $product = null): Collection
    {
        return self::isOpen() ? self::query()->with('product.media')->where('status', 'published')->when($product !== null, fn ($q) => $q->where('product_id', $product))->orderByDesc('published_at')->orderByDesc('id')->get() : new Collection;
    }

    /** @return Collection<int, self> those that are about this order */
    public static function ofOrder(ShopOrder $order): Collection
    {
        return $order->paid_at === null ? new Collection : self::current()->filter(fn (self $one) => $one->affected()->whereKey($order->id)->exists());
    }

    /**
     * The sizes a published notice is about, also when the page of recalls is switched off. Not those of a notice about pieces
     * sold until a day that is over: the ones sold now are others.
     *
     * @return list<string> with "" for a product without sizes; empty when nothing is wrong
     */
    public static function unsafe(Product $product): array
    {
        $all = array_map(strval(...), array_keys($product->options ?: ['' => 0]));
        $notices = self::ready() ? self::query()->where('status', 'published')->where('product_id', $product->id)->where(fn ($q) => $q->whereNull('sold_until')->orWhere('sold_until', '>=', today()))->get() : new Collection;

        return array_values(array_filter($all, fn (string $size) => $notices->contains(fn (self $one) => $one->sizes === null || in_array($size, $one->sizes, true))));
    }

    /** For the foot of every page. News pages ask too, so a fault of the shop is reported and answered with no. */
    public static function inFooter(): bool
    {
        return rescue(fn () => self::isOpen() && app(ContentCache::class)->remember('shop-recalls', fn () => self::query()->where('status', 'published')->exists(), 60, 300), false);
    }

    /** @return Builder<ShopOrder> every order in which this product was paid for */
    public function affected(): Builder
    {
        return ShopOrder::query()->whereNotNull('paid_at')
            ->whereHas('items', fn ($q) => $q->where('product_id', $this->product_id ?? 0)->when($this->sizes !== null, fn ($q) => $q->whereIn('option', $this->sizes)))
            ->when($this->sold_from !== null, fn ($q) => $q->where('paid_at', '>=', $this->sold_from?->copy()->startOfDay()))
            ->when($this->sold_until !== null, fn ($q) => $q->where('paid_at', '<=', $this->sold_until?->copy()->endOfDay()));
    }

    /** @return Builder<ShopOrder> those whose buyer has not been told, also when the sending broke off: with a danger, twice is better than never */
    public function untold(): Builder
    {
        return $this->affected()->whereNotIn('id', $this->notices()->where(fn ($q) => $q->where('status', 'sent')->orWhere(fn ($q) => $q->whereIn('status', ['waiting', 'sending'])->where('updated_at', '>=', now()->subMinutes(self::STUCK))))->select('order_id'));
    }

    /** What the notice still needs before buyers may read it. @return list<string> */
    public function missing(): array
    {
        $texts = implode(' ', array_filter([$this->hazard, $this->hazard_de, $this->todo, $this->todo_de]));
        $soft = array_values(array_filter(self::SOFT, fn (string $word) => mb_stripos($texts, $word) !== false));
        $german = isset(Shop::countries()['DE']);

        return array_values(array_filter([
            $this->product_id === null ? 'the product' : null,
            $this->identifier === null ? 'how somebody recognises the product' : null,
            $this->hazard === null ? 'what the danger is' : null,
            $this->todo === null ? 'what people must do now' : null,
            $german && $this->hazard_de === null ? 'the danger in German, because you deliver to Germany' : null,
            $german && $this->todo_de === null ? 'what to do in German, because you deliver to Germany' : null,
            $this->kind === 'recall' && count($this->remedies ?? []) < ($this->only_one ? 1 : 2) ? 'at least two things the buyer can choose from, or the tick that only one is possible' : null,
            $soft !== [] ? 'other words for “'.implode('”, “', $soft).'”. A recall may not sound harmless' : null,
            preg_match(self::HARMLESS, $texts) === 1 ? 'the danger without saying that nobody was hurt so far' : null,
        ]));
    }
}
