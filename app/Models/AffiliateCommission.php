<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a partner earned with one order. It waits the owner's days, then he approves it, pays it himself and writes that down.
 *
 * @property int $id
 * @property int $partner_id
 * @property int $order_id
 * @property string $currency
 * @property int $base_minor
 * @property int $rate in hundredths of a percent
 * @property int $amount_minor
 * @property 'waiting'|'approved'|'refused'|'reversed'|'paid'|'owed'|'settled' $status
 * @property \Illuminate\Support\Carbon $due_at
 * @property int|null $payout_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read ShopPartner|null $partner
 * @property-read ShopOrder|null $order
 */
class AffiliateCommission extends Model
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    public const REVERSED = 'reversed';

    public const PAID = 'paid';

    /** Paid, and then the order was refunded: taken off the next payment. */
    public const OWED = 'owed';

    public const SETTLED = 'settled';

    public const LABELS = ['waiting' => 'Waiting', 'approved' => 'To be paid', 'refused' => 'Refused', 'reversed' => 'Order refunded', 'paid' => 'Paid', 'owed' => 'Paid, then refunded: comes off the next payment', 'settled' => 'Refunded and settled'];

    protected $fillable = ['partner_id', 'order_id', 'currency', 'base_minor', 'rate', 'amount_minor', 'status', 'due_at', 'payout_id', 'decided_by'];

    protected function casts(): array
    {
        return ['base_minor' => 'integer', 'rate' => 'integer', 'amount_minor' => 'integer', 'due_at' => 'datetime', 'payout_id' => 'integer'];
    }

    public function isDue(): bool
    {
        return $this->status === self::WAITING && $this->due_at->isPast();
    }

    /** @return BelongsTo<ShopPartner, $this> */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(ShopPartner::class, 'partner_id');
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }
}
