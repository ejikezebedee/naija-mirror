<?php

namespace App\Models;

use App\Enums\MembershipPlan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A paid gift for one friend. Only the hash of its link is stored; the link itself exists in the friend's email.
 *
 * @property string $recipient_email
 * @property MembershipPlan $plan
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $redeemed_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property-read MembershipOrder $order
 */
class MembershipGift extends Model
{
    protected $fillable = ['order_id', 'recipient_email', 'plan', 'token_hash', 'sent_at', 'redeemed_at', 'expires_at'];

    protected $hidden = ['recipient_email', 'token_hash'];

    protected function casts(): array
    {
        return ['recipient_email' => 'encrypted', 'plan' => MembershipPlan::class, 'sent_at' => 'datetime', 'redeemed_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<MembershipOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(MembershipOrder::class, 'order_id');
    }

    public function canBeOpened(): bool
    {
        return $this->redeemed_at === null && $this->expires_at->isFuture();
    }
}
