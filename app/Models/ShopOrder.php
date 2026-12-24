<?php

namespace App\Models;

use App\Services\Comments\CommentGuard;
use App\Services\Shop\History;
use App\Services\Shop\Stock;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One purchase in the shop. Every amount is worked out on the server from the owner's prices when the order is made.
 *
 * @property string $uuid
 * @property string $status
 * @property string $currency
 * @property int $items_minor
 * @property int $delivery_minor
 * @property int $amount_minor
 * @property string $email
 * @property string $email_hash
 * @property bool $needs_delivery
 * @property array<string, string>|null $delivery
 * @property string $provider
 * @property string|null $checkout_url
 * @property bool $oversold
 * @property string|null $tracking
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon|null $receipt_sent_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $refunded_at
 * @property \Illuminate\Support\Carbon $created_at
 */
class ShopOrder extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const REFUNDED = 'refunded';

    protected $fillable = ['uuid', 'fingerprint', 'status', 'currency', 'items_minor', 'delivery_minor', 'amount_minor', 'email_hash', 'email', 'needs_delivery', 'delivery',
        'provider', 'provider_reference', 'checkout_url', 'oversold', 'paid_at', 'receipt_sent_at', 'sent_at', 'tracking', 'refunded_at'];

    protected $attributes = ['status' => self::PENDING, 'delivery_minor' => 0, 'needs_delivery' => false, 'oversold' => false];

    protected $hidden = ['fingerprint', 'email', 'email_hash', 'delivery', 'checkout_url'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'delivery' => 'encrypted:array', 'items_minor' => 'integer', 'delivery_minor' => 'integer', 'amount_minor' => 'integer',
            'needs_delivery' => 'boolean', 'oversold' => 'boolean', 'paid_at' => 'datetime', 'receipt_sent_at' => 'datetime', 'sent_at' => 'datetime', 'refunded_at' => 'datetime'];
    }

    /** @return HasMany<ShopOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class, 'order_id');
    }

    /** @return HasMany<ShopOrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShopOrderEvent::class, 'order_id')->orderBy('id');
    }

    public function note(string $event, ?User $user = null): void
    {
        if (Stock::ready()) {
            History::write(fn () => $this->events()->create(['event' => $event, 'user_id' => $user?->id]));
        }
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }

    /** An order is paid within a day; later the buyer makes a new one. Payments are looked for much longer. */
    public function canBePaid(): bool
    {
        return $this->status === self::PENDING && $this->created_at->gt(now()->subDay());
    }

    public function toSend(): bool
    {
        return $this->isPaid() && $this->needs_delivery && $this->sent_at === null;
    }

    public function total(): string
    {
        return Money::label($this->amount_minor, $this->currency);
    }

    /** What the owner and the buyer call it. */
    /**
     * By the order number, or by the buyer's whole email address when the person asking may see buyers.
     *
     * @param  Builder<ShopOrder>  $orders
     */
    public function scopeFound(Builder $orders, string $find, bool $buyers): void
    {
        if (preg_match('/^[0-9a-f]{4,8}$/i', $find) === 1) {
            $orders->where('uuid', 'like', strtolower($find).'%');
        } elseif ($buyers && str_contains($find, '@')) {
            $orders->where('email_hash', app(CommentGuard::class)->emailHash($find));
        } else {
            $orders->whereRaw('1 = 0');
        }
    }

    public function number(): string
    {
        return strtoupper(substr($this->uuid, 0, 8));
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->status === self::REFUNDED => 'Refunded',
            ! $this->isPaid() => 'Not paid',
            $this->toSend() => 'To send',
            $this->needs_delivery => 'Sent',
            default => 'Done',
        };
    }
}
