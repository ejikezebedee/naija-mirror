<?php

namespace App\Models;

use App\Enums\MembershipPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One person's membership, known by the email hash of reader sign-in. It is active until ends_at, and only a payment, a
 * gift or the newsroom moves that date: when a renewal does not arrive, the membership ends by itself.
 *
 * @property string $email
 * @property MembershipPlan $plan
 * @property string $source
 * @property bool $renews
 * @property string|null $provider
 * @property string|null $provider_customer
 * @property int|null $provider_customer_id
 * @property \Illuminate\Support\Carbon|null $renewal_stopped_at the member said stop: nothing may charge them until they join again
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon $ends_at
 */
class Membership extends Model
{
    public const PAID = 'paid';

    public const GIFT = 'gift';

    public const GRANTED = 'granted';

    protected $fillable = ['email_hash', 'email', 'plan', 'source', 'renews', 'started_at', 'ends_at', 'provider', 'provider_customer', 'provider_customer_id', 'renewal_stopped_at'];

    protected $hidden = ['email', 'email_hash', 'provider_customer', 'provider_customer_id'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'plan' => MembershipPlan::class, 'renews' => 'boolean', 'started_at' => 'datetime', 'ends_at' => 'datetime', 'renewal_stopped_at' => 'datetime'];
    }

    /** Known to a payment company, which may still charge whatever our own record says. */
    public function hasCustomer(): bool
    {
        return $this->provider_customer !== null;
    }

    public function isActive(): bool
    {
        return $this->ends_at->isFuture();
    }

    /** @param  Builder<Membership>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('ends_at', '>', now());
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            self::GIFT => 'Gift',
            self::GRANTED => 'Given by you',
            default => 'Paid',
        };
    }
}
