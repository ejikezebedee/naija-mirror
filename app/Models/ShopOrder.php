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
 * @property int|null $discount_id
 * @property string|null $discount_name
 * @property int|null $discount_minor
 * @property \Illuminate\Support\Carbon|null $discount_until
 * @property string|null $delivery_method null for the usual one
 * @property string|null $delivery_days
 * @property int|null $wrap_minor
 * @property string|null $gift_message
 * @property array<string, string>|null $billing
 * @property int|null $tax_minor inside the amount
 * @property int|null $tax_rate in hundredths of a percent
 * @property string|null $tax_country
 */
class ShopOrder extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const REFUNDED = 'refunded';

    protected $fillable = ['uuid', 'fingerprint', 'status', 'currency', 'items_minor', 'delivery_minor', 'amount_minor', 'email_hash', 'email', 'needs_delivery', 'delivery',
        'provider', 'provider_reference', 'checkout_url', 'oversold', 'paid_at', 'receipt_sent_at', 'sent_at', 'tracking', 'refunded_at',
        'discount_id', 'discount_name', 'discount_minor', 'discount_until', 'delivery_method', 'delivery_days', 'wrap_minor', 'gift_message', 'billing', 'tax_minor', 'tax_rate', 'tax_country'];

    protected $attributes = ['status' => self::PENDING, 'delivery_minor' => 0, 'needs_delivery' => false, 'oversold' => false];

    protected $hidden = ['fingerprint', 'email', 'email_hash', 'delivery', 'checkout_url', 'gift_message', 'billing'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'delivery' => 'encrypted:array', 'items_minor' => 'integer', 'delivery_minor' => 'integer', 'amount_minor' => 'integer',
            'needs_delivery' => 'boolean', 'oversold' => 'boolean', 'paid_at' => 'datetime', 'receipt_sent_at' => 'datetime', 'sent_at' => 'datetime', 'refunded_at' => 'datetime',
            'discount_id' => 'integer', 'discount_minor' => 'integer', 'discount_until' => 'datetime', 'wrap_minor' => 'integer', 'gift_message' => 'encrypted', 'billing' => 'encrypted:array', 'tax_minor' => 'integer', 'tax_rate' => 'integer'];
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

    /**
     * What stands between the products and the total, for the order's page, its emails and the office.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function extras(): array
    {
        $lines = [];
        if ($this->discount_name !== null && $this->discount_minor > 0) {
            $lines[] = [$this->discount_name, '−'.Money::label($this->discount_minor, $this->currency)];
        }
        if ($this->needs_delivery) {
            $lines[] = ['Delivery'.($this->delivery_method === null ? '' : ', '.$this->delivery_method).($this->discount_name !== null && $this->discount_minor === 0 ? ' ('.$this->discount_name.')' : ''),
                $this->delivery_minor === 0 ? 'Free' : Money::label($this->delivery_minor, $this->currency)];
        }
        if ($this->wrap_minor !== null) {
            $lines[] = ['Gift wrapping', $this->wrap_minor === 0 ? 'Free' : Money::label($this->wrap_minor, $this->currency)];
        }

        return $lines;
    }

    /** The bill's address, one line each. */
    public function billTo(): string
    {
        $b = $this->billing ?? [];

        return collect([$b['company'] ?? '', $b['tax_number'] ?? '', $b['street'] ?? '', trim(($b['postcode'] ?? '').' '.($b['city'] ?? '')), $b['region'] ?? '', ($b['country'] ?? '') === '' ? '' : (string) \Locale::getDisplayRegion('-'.$b['country'], 'en')])->filter()->join("\n");
    }

    /** "Includes 7.5% tax: ₦837.21"; null when the owner entered no rate for the buyer's country. */
    public function taxLabel(): ?string
    {
        return $this->tax_minor === null || $this->tax_minor === 0 ? null : 'Includes '.($this->tax_rate / 100).'% tax: '.Money::label($this->tax_minor, $this->currency);
    }

    /** What the owner and the buyer call it. */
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
