<?php

namespace App\Models;

use App\Support\Money;
use App\Support\ShopSwitch;
use App\Services\Shop\Rewards;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a supplier makes or sends for one customer's order. It waits for a yes, and a person sends it. Pieces for the
 * owner's own stock are a Purchase instead.
 *
 * @property int $supplier_id
 * @property int $order_id
 * @property string $status
 * @property string $currency
 * @property int|null $delivery_minor null = not written down
 * @property string $ship_to "shop" or "buyer"
 * @property string|null $note what the supplier reads
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 * @property \Illuminate\Support\Carbon|null $dispatched_at
 * @property \Illuminate\Support\Carbon|null $arrived_at
 * @property \Illuminate\Support\Carbon|null $ended_at refused or cancelled
 * @property \Illuminate\Support\Carbon|null $expected_on
 * @property string|null $their_number
 * @property string|null $tracking
 * @property string|null $ended_note
 * @property string|null $invoice_number
 * @property int|null $invoice_minor
 * @property \Illuminate\Support\Carbon|null $invoice_on
 * @property \Illuminate\Support\Carbon|null $paid_on
 * @property string|null $problem
 * @property \Illuminate\Support\Carbon|null $problem_at
 * @property \Illuminate\Support\Carbon|null $problem_solved_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read Supplier $supplier
 * @property-read ShopOrder $order
 */
class SupplierOrder extends Model
{
    protected $fillable = ['supplier_id', 'order_id', 'status', 'currency', 'delivery_minor', 'ship_to', 'note', 'user_id', 'approved_by', 'approved_at', 'sent_at', 'confirmed_at', 'dispatched_at', 'arrived_at',
        'ended_at', 'expected_on', 'their_number', 'tracking', 'ended_note', 'invoice_number', 'invoice_minor', 'invoice_on', 'paid_on', 'problem', 'problem_at', 'problem_solved_at', 'late_told_at'];

    protected $attributes = ['status' => 'draft', 'ship_to' => 'shop'];

    protected function casts(): array
    {
        return ['supplier_id' => 'integer', 'order_id' => 'integer', 'delivery_minor' => 'integer', 'invoice_minor' => 'integer', 'approved_by' => 'integer', 'approved_at' => 'datetime', 'sent_at' => 'datetime', 'confirmed_at' => 'datetime',
            'dispatched_at' => 'datetime', 'arrived_at' => 'datetime', 'ended_at' => 'datetime', 'expected_on' => 'date', 'invoice_on' => 'date', 'paid_on' => 'date', 'problem_at' => 'datetime', 'problem_solved_at' => 'datetime', 'late_told_at' => 'datetime'];
    }

    public const STATUSES = ['draft' => 'Waits for approval', 'approved' => 'Approved, not sent yet', 'sent' => 'Sent, no answer yet', 'confirmed' => 'The supplier said yes', 'dispatched' => 'On its way',
        'arrived' => 'Arrived', 'refused' => 'The supplier said no', 'cancelled' => 'Cancelled'];

    /** These hold no pieces of the customer's order: another supplier can be asked. */
    public const ENDED = ['refused', 'cancelled'];

    /** The supplier has it and something is still to come. */
    public const RUNNING = ['sent', 'confirmed', 'dispatched'];

    /** What the supplier's own people see. */
    public const SHOWN = ['sent', 'confirmed', 'dispatched', 'arrived'];

    /** Days after a parcel left until its address is hidden from the supplier, also when nobody writes that it arrived. The privacy page says so. */
    public const ADDRESS_DAYS = 14;

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return HasMany<SupplierOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SupplierOrderLine::class)->orderBy('id');
    }

    /** @return HasMany<ProductionJob, $this> */
    public function jobs(): HasMany
    {
        return $this->hasMany(ProductionJob::class)->orderBy('id');
    }

    /** @return HasMany<SupplyEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SupplyEvent::class)->orderBy('id');
    }

    /** @param  Builder<SupplierOrder>  $orders */
    public function scopeLate(Builder $orders): void
    {
        $orders->whereIn('status', self::RUNNING)->where('expected_on', '<', now()->toDateString());
    }

    public function number(): string
    {
        return 'S-'.$this->id;
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }

    public function isLate(): bool
    {
        return $this->isRunning() && $this->expected_on !== null && $this->expected_on->toDateString() < now()->toDateString();
    }

    /** A cost nobody wrote down. Such an order is not approved. */
    public function lacksCosts(): bool
    {
        return $this->delivery_minor === null || $this->lines->contains(fn (SupplierOrderLine $line) => $line->unit_minor === null);
    }

    /** What the owner pays the supplier, from the costs that are written down. */
    public function costs(): int
    {
        return (int) $this->lines->sum(fn (SupplierOrderLine $line) => (int) $line->unit_minor * $line->quantity) + (int) $this->delivery_minor;
    }

    /** What the customer paid for these pieces, after their part of the discount, of the points and of money given back; null when the currencies differ. Pieces made again bring nothing. */
    public function earned(): ?int
    {
        if ($this->order->currency !== $this->currency) {
            return null;
        }
        $sold = (int) $this->lines->whereNull('again_of')->sum(fn (SupplierOrderLine $line) => (int) $line->item?->unit_minor * $line->quantity);

        $off = (int) $this->order->discount_minor + (int) $this->order->points_minor;

        return Rewards::kept($this->order, $sold - ($this->order->items_minor > 0 ? intdiv($off * $sold, $this->order->items_minor) : 0));
    }

    /** The address of a customer is shown while the supplier needs it, and only with the owner's switch on. */
    public function showsBuyer(): bool
    {
        $left = collect([$this->dispatched_at, $this->order->sent_at])->filter()->min();
        if ($left !== null && $left->copy()->addDays(self::ADDRESS_DAYS)->isPast()) {
            return false;
        }

        return $this->ship_to === 'buyer' && $this->status !== 'arrived' && ! in_array($this->status, self::ENDED, true) && ShopSwitch::DirectSupply->isOn() && $this->order->isPaid() && $this->order->delivery !== null && $this->order->pickup === null;
    }

    /** Name, address and phone for the parcel. Never the email address or what was paid. */
    public function parcelTo(): string
    {
        $to = $this->order->delivery ?? [];

        return collect([$to['name'] ?? '', $to['street'] ?? '', trim(($to['postcode'] ?? '').' '.($to['city'] ?? '')), $to['region'] ?? '', ($to['country'] ?? '') === '' ? '' : (string) \Locale::getDisplayRegion('-'.$to['country'], 'en'), $to['phone'] ?? ''])->filter()->join("\n");
    }

    public function money(?int $minor): string
    {
        return $minor === null ? 'Not written down' : Money::label($minor, $this->currency);
    }
}
