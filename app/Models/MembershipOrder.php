<?php

namespace App\Models;

use App\Enums\MembershipPlan;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something a reader asked to pay for: a membership, or gifts. The amount is worked out on the server when it is made.
 *
 * @property string $uuid
 * @property string $kind
 * @property MembershipPlan $plan
 * @property int $quantity
 * @property int $amount_minor
 * @property string $currency
 * @property string $email
 * @property string $email_hash
 * @property string|null $checkout_url
 * @property array{to: list<string>, from: string, note: string}|null $gift
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class MembershipOrder extends Model
{
    public const JOIN = 'join';

    public const GIFT = 'gift';

    /** Made here when the payment company charged a member again. */
    public const RENEWAL = 'renewal';

    public const PENDING = 'pending';

    public const PAID = 'paid';

    protected $fillable = ['uuid', 'kind', 'plan', 'quantity', 'amount_minor', 'currency', 'email_hash', 'email', 'gift', 'status', 'provider', 'provider_reference', 'paid_at', 'checkout_url'];

    protected $attributes = ['status' => self::PENDING, 'quantity' => 1];

    protected $hidden = ['email', 'email_hash', 'gift', 'checkout_url'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'gift' => 'encrypted:array', 'plan' => MembershipPlan::class, 'quantity' => 'integer',
            'amount_minor' => 'integer', 'paid_at' => 'datetime'];
    }

    /** @return HasMany<MembershipGift, $this> */
    public function gifts(): HasMany
    {
        return $this->hasMany(MembershipGift::class, 'order_id');
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }

    /** An order is paid within a day; later the reader makes a new one. Payments are looked for much longer. */
    public function canBePaid(): bool
    {
        return $this->status === self::PENDING && $this->created_at->gt(now()->subDay());
    }

    public function isGift(): bool
    {
        return $this->kind === self::GIFT;
    }

    public function total(): string
    {
        return Money::label($this->amount_minor, $this->currency);
    }
}
