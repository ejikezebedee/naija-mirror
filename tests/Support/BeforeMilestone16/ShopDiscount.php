<?php

namespace Tests\Support\BeforeMilestone16;

use App\Models\ShopOrder;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Model;

/**
 * Money off, as the owner decided it: with a code, or by itself. App\Services\Shop\Totals works out what it takes off.
 *
 * @property int $id
 * @property string $name
 * @property string|null $code
 * @property 'percent'|'amount'|'delivery' $kind
 * @property int|null $percent
 * @property array<string, int>|null $amounts by currency
 * @property array<string, int>|null $minimum by currency
 * @property list<int>|null $products only these; null for all
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property int|null $most how many orders can use it
 * @property bool $once one order per buyer
 * @property bool $active
 */
class ShopDiscount extends Model
{
    public const KINDS = ['percent' => 'A part of the price, in percent', 'amount' => 'A fixed amount', 'delivery' => 'Free usual delivery'];

    protected $fillable = ['name', 'code', 'kind', 'percent', 'amounts', 'minimum', 'products', 'starts_at', 'ends_at', 'most', 'once', 'active'];

    protected function casts(): array
    {
        return ['percent' => 'integer', 'amounts' => 'array', 'minimum' => 'array', 'products' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'most' => 'integer', 'once' => 'boolean', 'active' => 'boolean'];
    }

    public static function ready(): bool
    {
        return Tables::ready('shop_discounts');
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
        $uses = fn () => ShopOrder::query()->where('discount_id', $this->id)
            ->where(fn ($q) => $q->where('status', '!=', ShopOrder::PENDING)->orWhere(fn ($open) => $open->where('discount_until', '>', now())->whereKeyNot($except)));

        return ($this->most !== null && $uses()->count() >= $this->most) || ($this->once && $buyer !== null && $uses()->where('email_hash', $buyer)->exists());
    }
}
