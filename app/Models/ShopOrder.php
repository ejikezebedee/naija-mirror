<?php

namespace App\Models;

use App\Services\Comments\CommentGuard;
use App\Services\Shop\History;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Rewards;
use App\Services\Shop\Stock;
use App\Support\AddressFormat;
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
 * @property \Illuminate\Support\Carbon|null $office_due_at since when the office has to be told that it was paid; null when nobody has to be
 * @property \Illuminate\Support\Carbon|null $office_told_at when that email left
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $refunded_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property int|null $discount_id
 * @property string|null $discount_name
 * @property int|null $discount_minor
 * @property \Illuminate\Support\Carbon|null $discount_until
 * @property string|null $delivery_method null for the usual one
 * @property string|null $delivery_days
 * @property string|null $download_wish the exact words with which the buyer agreed to get a paid download at once
 * @property \Illuminate\Support\Carbon|null $download_wish_at
 * @property string|null $language how the buyer read the shop, when our emails can say it too
 * @property int|null $wrap_minor
 * @property string|null $gift_message
 * @property array<string, string>|null $billing
 * @property int|null $tax_minor inside the amount
 * @property int|null $tax_rate in hundredths of a percent
 * @property string|null $tax_country
 * @property string|null $shipping_state how far its parcels are: part, sent, delivered or problem; stopped when nothing of it will be sent
 * @property array{name: string, address: string, hours: string|null}|null $pickup where the buyer collects it
 * @property int|null $points_used the buyer's points that paid a part
 * @property int|null $points_minor what they were worth
 * @property \Illuminate\Support\Carbon|null $held_at nothing of it is packed or sent until the hold ends (App\Services\Shop\OrderDesk)
 * @property string|null $held_reason
 * @property int|null $assigned_to the colleague who looks after it
 * @property int|null $partner_id who brought the buyer (App\Models\ShopPartner)
 */
class ShopOrder extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const REFUNDED = 'refunded';

    protected $fillable = ['uuid', 'fingerprint', 'status', 'currency', 'items_minor', 'delivery_minor', 'amount_minor', 'email_hash', 'email', 'needs_delivery', 'delivery',
        'provider', 'provider_reference', 'checkout_url', 'oversold', 'paid_at', 'receipt_sent_at', 'sent_at', 'tracking', 'refunded_at',
        'discount_id', 'discount_name', 'discount_minor', 'discount_until', 'delivery_method', 'delivery_days', 'wrap_minor', 'gift_message', 'billing', 'tax_minor', 'tax_rate', 'tax_country', 'shipping_state', 'pickup', 'points_used', 'points_minor', 'points_short', 'pay_closed_at', 'partner_id', 'held_at', 'held_reason', 'assigned_to', 'language', 'download_wish', 'download_wish_at', 'office_due_at', 'office_told_at'];

    protected $attributes = ['status' => self::PENDING, 'delivery_minor' => 0, 'needs_delivery' => false, 'oversold' => false];

    protected $hidden = ['fingerprint', 'email', 'email_hash', 'delivery', 'checkout_url', 'gift_message', 'billing'];

    protected static function booted(): void
    {
        static::updated(function (self $order): void {
            if ($order->wasChanged('status')) {
                Rewards::settle($order);
            }
        });
    }

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'delivery' => 'encrypted:array', 'items_minor' => 'integer', 'delivery_minor' => 'integer', 'amount_minor' => 'integer',
            'needs_delivery' => 'boolean', 'oversold' => 'boolean', 'paid_at' => 'datetime', 'receipt_sent_at' => 'datetime', 'sent_at' => 'datetime', 'refunded_at' => 'datetime',
            'discount_id' => 'integer', 'discount_minor' => 'integer', 'discount_until' => 'datetime', 'wrap_minor' => 'integer', 'gift_message' => 'encrypted', 'billing' => 'encrypted:array', 'tax_minor' => 'integer', 'tax_rate' => 'integer', 'pickup' => 'array',
            'points_used' => 'integer', 'points_minor' => 'integer', 'points_short' => 'boolean', 'pay_closed_at' => 'datetime', 'partner_id' => 'integer', 'held_at' => 'datetime', 'assigned_to' => 'integer', 'download_wish_at' => 'datetime', 'office_due_at' => 'datetime', 'office_told_at' => 'datetime'];
    }

    /** @return HasMany<ShopOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class, 'order_id');
    }

    /** @return HasMany<PaymentAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class, 'order_id')->orderBy('number');
    }

    /** @return HasMany<ShopRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(ShopRefund::class, 'order_id')->orderBy('id');
    }

    /** @return HasMany<ShopOrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShopOrderEvent::class, 'order_id')->orderBy('id');
    }

    /** @return HasMany<Shipment, $this> its parcels; ask Parcels::ready() first */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'order_id')->orderBy('number');
    }

    /** @return HasMany<ShopReturn, $this> ask Returns::ready() first */
    public function returns(): HasMany
    {
        return $this->hasMany(ShopReturn::class, 'order_id')->orderBy('id');
    }

    /** The return this free order sends new pieces for. */
    public function replaces(): ?ShopReturn
    {
        return $this->amount_minor === 0 && Returns::ready() ? ShopReturn::query()->with('order')->where('new_order_id', $this->id)->first() : null;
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

    /** Over before anything left: the money went back, or it was cancelled. Whoever makes or sends it for us stops. */
    public function isOff(): bool
    {
        return ! $this->isPaid() || $this->shipping_state === 'stopped';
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
        return array_map(fn (array $line) => [$line[0], $line[1] === 0 ? 'Free' : Money::signed($line[1], $this->currency)], $this->between());
    }

    /**
     * The same in minor units; what is taken off is below 0.
     *
     * @return list<array{0: string, 1: int}>
     */
    public function between(): array
    {
        $lines = [];
        if ($this->discount_name !== null && $this->discount_minor > 0) {
            $lines[] = [$this->discount_name, -$this->discount_minor];
        }
        if ($this->points_used > 0) {
            $lines[] = [number_format($this->points_used).' of your points', -(int) $this->points_minor];
        }
        if ($this->needs_delivery) {
            $lines[] = [($this->pickup !== null ? (string) $this->delivery_method : 'Delivery'.($this->delivery_method === null ? '' : ', '.$this->delivery_method)).($this->discount_name !== null && $this->discount_minor === 0 ? ' ('.$this->discount_name.')' : ''), $this->delivery_minor];
        }
        if ($this->wrap_minor !== null) {
            $lines[] = ['Gift wrapping', $this->wrap_minor];
        }

        return $lines;
    }

    /** The bill's address, one line each. */
    public function billTo(): string
    {
        $b = $this->billing ?? [];

        return collect([$b['company'] ?? '', $b['tax_number'] ?? '', ...AddressFormat::lines($b)])->filter()->join("\n");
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
            $this->shipping_state === 'problem' => $this->pickup === null ? 'Problem with a parcel' : 'Not collected',
            $this->shipping_state === 'stopped' => 'Not sent',
            $this->shipping_state === 'part' => $this->pickup === null ? 'Partly sent' : 'Partly ready to collect',
            $this->toSend() => $this->pickup === null ? 'To send' : 'To get ready',
            $this->needs_delivery && $this->pickup !== null => $this->shipping_state === 'delivered' ? 'Collected' : 'Ready to collect',
            $this->needs_delivery => $this->shipping_state === 'delivered' ? 'Delivered' : 'Sent',
            default => 'Done',
        };
    }
}
