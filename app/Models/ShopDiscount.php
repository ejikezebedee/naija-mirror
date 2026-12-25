<?php

namespace App\Models;

use App\Services\Shop\Loyalty;
use App\Support\Money;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Money off, as the owner decided it: with a code, or by itself. App\Services\Shop\Totals works out what it takes off.
 *
 * @property int $id
 * @property string $name
 * @property string|null $code
 * @property 'percent'|'amount'|'delivery'|'buy_get' $kind
 * @property int|null $percent
 * @property array<string, int>|null $amounts by currency
 * @property array<string, int>|null $minimum by currency
 * @property list<int>|null $products only these; null for all
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property int|null $most how many orders can use it
 * @property bool $once one order per buyer
 * @property bool $active whether it counts; stored in two columns, see booted()
 * @property bool|null $first_order only for a buyer who never paid for an order
 * @property list<int>|null $collections also what is in these
 * @property int|null $buy_pieces "buy 2, get 1": the cheapest pieces cost less by the percent, or nothing when it is empty
 * @property int|null $get_pieces
 * @property int|null $min_pieces
 * @property 'home'|'abroad'|null $zone only for parcels in Nigeria, or only to other countries; never a delivery zone
 * @property bool|null $stacks counts together with others that allow it too
 */
class ShopDiscount extends Model
{
    public const KINDS = ['percent' => 'A part of the price, in percent', 'amount' => 'A fixed amount', 'delivery' => 'Free usual delivery', 'buy_get' => 'Buy some, get some free or cheaper'];

    public const HOME = 'home';

    public const ABROAD = 'abroad';

    protected $fillable = ['name', 'code', 'kind', 'percent', 'amounts', 'minimum', 'products', 'starts_at', 'ends_at', 'most', 'once', 'active', 'first_order', 'collections', 'buy_pieces', 'get_pieces', 'min_pieces', 'zone', 'stacks'];

    protected function casts(): array
    {
        return ['percent' => 'integer', 'amounts' => 'array', 'minimum' => 'array', 'products' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'most' => 'integer', 'once' => 'boolean', 'active' => 'boolean',
            'first_order' => 'boolean', 'collections' => 'array', 'buy_pieces' => 'integer', 'get_pieces' => 'integer', 'min_pieces' => 'integer', 'stacks' => 'boolean', 'counts' => 'boolean'];
    }

    /**
     * The release before milestone 16 does not know the newer rules: it would take 50% off everything for a collection, and
     * fail on "buy 2, get 1". So one with such a rule is off in the old column and on in a new one that only we read.
     */
    protected static function booted(): void
    {
        static::saving(function (self $one): void {
            if (self::hasMore()) {
                [$on, $new] = [(bool) $one->active, $one->hasNewRule()];
                $one->attributes['active'] = $on && ! $new;
                $one->attributes['counts'] = $new ? $on : null;
            }
        });
    }

    /** @return Attribute<bool, bool> */
    protected function active(): Attribute
    {
        return Attribute::make(get: fn ($value, array $all) => (bool) ($all['counts'] ?? $value),
            set: fn ($value) => ['active' => (bool) $value] + (self::hasMore() ? ['counts' => null] : []));
    }

    private function hasNewRule(): bool
    {
        return $this->kind === 'buy_get' || $this->first_order || $this->stacks || $this->collections !== null || $this->min_pieces !== null || $this->zone !== null;
    }

    /** @param  Builder<self>  $query */
    public function scopeOn(Builder $query): void
    {
        $query->where(fn ($q) => $q->where('active', true)->when(self::hasMore(), fn ($q) => $q->orWhere('counts', true)));
    }

    public static function ready(): bool
    {
        return Tables::ready('shop_discounts');
    }

    /** First orders, collections, "buy 2, get 1", places, and discounts that count together. */
    public static function hasMore(): bool
    {
        return Tables::ready('shop_order_discounts');
    }

    /** Whether it is about this product. */
    public function isFor(Product $product): bool
    {
        return ($this->products === null && $this->collections === null) || in_array($product->id, $this->products ?? [], true) || ($product->collection_id !== null && in_array($product->collection_id, $this->collections ?? [], true));
    }

    /**
     * Whether it is only for a first order, and this buyer paid for one before or is paying for one with it now. Free
     * downloads do not count.
     *
     * @param  list<int>  $except  as for isUsedUp()
     */
    public function isTooLate(?string $buyer, array $except = []): bool
    {
        return $this->first_order && $buyer !== null && (ShopOrder::query()->where('email_hash', $buyer)->where('status', '!=', ShopOrder::PENDING)->where('amount_minor', '>', 0)->exists()
            || $this->uses($except)->where('email_hash', $buyer)->exists());
    }

    /**
     * Whether another order of this buyer has it too and can still be paid. It is only for one order, and a payment page that
     * was opened can be paid until the payment company says it cannot, however long ago that was.
     *
     * @param  int|null  $own  the order that asks
     */
    public function isPromised(?string $buyer, ?int $own = null): bool
    {
        if ($buyer === null || (! $this->once && ! $this->first_order) || ! Loyalty::ready()) {
            return false;
        }
        $ids = $this->first_order ? self::query()->where('first_order', true)->pluck('id')->push($this->id) : [$this->id];

        return ShopOrder::query()->where('email_hash', $buyer)->where('status', ShopOrder::PENDING)->whereNotNull('checkout_url')->whereNull('pay_closed_at')->when($own !== null, fn ($q) => $q->whereKeyNot($own))
            ->where(fn ($q) => $q->whereIn('discount_id', $ids)->when(self::hasMore(), fn ($q) => $q->orWhereIn('id', DB::table('shop_order_discounts')->whereIn('discount_id', $ids)->select('order_id'))))->exists();
    }

    /** "naija 60" and "NAIJA60" are one code. */
    public static function plain(?string $code): ?string
    {
        $code = mb_strtoupper((string) preg_replace('/\s+/u', '', (string) $code));

        return $code === '' ? null : $code;
    }

    public function runs(): bool
    {
        return $this->active && ($this->starts_at === null || $this->starts_at->isPast()) && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /** What it takes off, for the owner's list. */
    public function takesOff(): string
    {
        $what = match ($this->kind) {
            'percent' => $this->percent.'%',
            'delivery' => 'Usual delivery',
            'buy_get' => 'Buy '.$this->buy_pieces.', get '.$this->get_pieces.($this->percent === null || $this->percent === 100 ? ' free' : ' for '.$this->percent.'% less'),
            'amount' => collect($this->amounts)->map(fn (int $minor, string $code) => Money::label($minor, $code))->join(', '),
        };

        return $what.($this->min_pieces ? ', from '.$this->min_pieces.' pieces' : '').($this->first_order ? ', first order only' : '').($this->zone === null ? '' : ($this->zone === self::HOME ? ', in Nigeria only' : ', other countries only')).($this->stacks ? ', counts with others' : '');
    }

    /** What the buyer sees in the order. */
    public function label(): string
    {
        return $this->code ?? $this->name;
    }

    /**
     * Whether it was used as often as the owner allows, by everyone or by this buyer. An order counts from the moment its
     * payment page opens, for half an hour, and for ever once it is paid.
     *
     * @param  list<int>  $except  orders of the same visitor that do not count against them while they are unpaid
     */
    public function isUsedUp(?string $buyer, array $except = []): bool
    {
        return ($this->most !== null && $this->uses($except)->count() >= $this->most) || ($this->once && $buyer !== null && $this->uses($except)->where('email_hash', $buyer)->exists());
    }

    /**
     * Orders that used it, alone or together with others.
     *
     * @param  list<int>  $except
     * @return Builder<ShopOrder>
     */
    private function uses(array $except): Builder
    {
        return ShopOrder::query()->where(fn ($q) => $q->where('discount_id', $this->id)
            ->when(self::hasMore(), fn ($q) => $q->orWhereIn('id', DB::table('shop_order_discounts')->where('discount_id', $this->id)->select('order_id'))))
            ->where(fn ($q) => $q->where('status', '!=', ShopOrder::PENDING)->orWhere(fn ($open) => $open->where('discount_until', '>', now())->whereKeyNot($except)));
    }
}
