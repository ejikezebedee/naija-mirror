<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company that buys many pieces. It asks; the owner says yes and chooses its price list.
 *
 * @property int $id
 * @property string $name
 * @property string $status
 * @property array{registration_number?: string, tax_number?: string, street?: string, city?: string, region?: string, postcode?: string, country?: string, phone?: string, words?: string}|null $details
 * @property int|null $price_list_id
 * @property int|null $manager_id
 * @property string|null $answer what the company reads
 * @property string|null $note only for the office
 * @property \Illuminate\Support\Carbon|null $answered_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ShopPriceList|null $priceList
 * @property-read User|null $manager
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopCompanyPerson> $people
 */
class ShopCompany extends Model
{
    public const ASKED = 'asked';

    public const ACCEPTED = 'accepted';

    public const REFUSED = 'refused';

    public const CLOSED = 'closed';

    public const STATES = [self::ASKED => 'Waits for your answer', self::ACCEPTED => 'Accepted', self::REFUSED => 'Refused', self::CLOSED => 'Closed'];

    /** What the bill of an order takes from the details. */
    private const BILL = ['tax_number', 'street', 'city', 'region', 'postcode', 'country'];

    protected $fillable = ['name', 'status', 'details', 'price_list_id', 'manager_id', 'answer', 'note', 'answered_at'];

    protected $hidden = ['details', 'note'];

    protected $attributes = ['status' => self::ASKED];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array', 'price_list_id' => 'integer', 'manager_id' => 'integer', 'answered_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return $this->status === self::ACCEPTED && $this->price_list_id !== null;
    }

    /** @return array<string, string> */
    public function billing(): array
    {
        return array_filter(['company' => $this->name] + array_replace(array_fill_keys(self::BILL, ''), array_intersect_key($this->details ?? [], array_flip(self::BILL))), fn (string $part) => $part !== '');
    }

    /** @return BelongsTo<ShopPriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(ShopPriceList::class, 'price_list_id');
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** @return HasMany<ShopCompanyPerson, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(ShopCompanyPerson::class, 'company_id')->orderByDesc('is_main')->orderBy('id');
    }

    /** @return HasMany<ShopQuote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(ShopQuote::class, 'company_id')->orderByDesc('id');
    }

    /** @return HasMany<ShopCompanyOrder, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(ShopCompanyOrder::class, 'company_id')->orderByDesc('id');
    }
}
