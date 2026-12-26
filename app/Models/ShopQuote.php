<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company asks what a number of pieces costs, and the owner answers with a price for each and a last day.
 *
 * @property int $id
 * @property string $uuid
 * @property int $company_id
 * @property int|null $person_id
 * @property string $status
 * @property string $currency
 * @property string|null $words
 * @property string|null $answer
 * @property \Illuminate\Support\Carbon|null $valid_until the last day
 * @property int|null $order_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ShopCompany $company
 * @property-read ShopCompanyPerson|null $person
 * @property-read ShopOrder|null $order
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopQuoteLine> $lines
 */
class ShopQuote extends Model
{
    public const ASKED = 'asked';

    public const OFFERED = 'offered';

    public const REFUSED = 'refused';

    public const ORDERED = 'ordered';

    /** What the company reads. */
    public const STATES = [self::ASKED => 'We look at it', self::OFFERED => 'You have an offer', self::REFUSED => 'We cannot offer this', self::ORDERED => 'Ordered'];

    protected $fillable = ['uuid', 'company_id', 'person_id', 'status', 'currency', 'words', 'answer', 'valid_until', 'order_id'];

    protected $attributes = ['status' => self::ASKED];

    protected function casts(): array
    {
        return ['words' => 'encrypted', 'valid_until' => 'date', 'order_id' => 'integer'];
    }

    public function number(): string
    {
        return 'Q'.$this->id;
    }

    public function isOver(): bool
    {
        return $this->valid_until === null || $this->valid_until->copy()->endOfDay()->isPast();
    }

    /** Its order, unless nobody paid that one in time: then the offer is free again. */
    public function live(): ?ShopOrder
    {
        return $this->order?->status === ShopOrder::PENDING && ! $this->order->canBePaid() ? null : $this->order;
    }

    /** What counts now: an order that nobody paid in time, or that is gone, gives the offer back. */
    public function state(): string
    {
        return $this->status === self::ORDERED && $this->live() === null ? self::OFFERED : $this->status;
    }

    public function canBeOrdered(): bool
    {
        return $this->state() === self::OFFERED && ! $this->isOver();
    }

    public function said(): string
    {
        return $this->state() === self::OFFERED && $this->isOver() ? 'The offer is over' : self::STATES[$this->state()];
    }

    /** @return BelongsTo<ShopCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(ShopCompany::class, 'company_id');
    }

    /** @return BelongsTo<ShopCompanyPerson, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(ShopCompanyPerson::class, 'person_id');
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return HasMany<ShopQuoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ShopQuoteLine::class, 'quote_id')->orderBy('id');
    }
}
