<?php

namespace App\Models;

use App\Services\Shop\OrderDesk;
use App\Services\Studio\DesignContent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something to print or sew: pieces of one line of an order, a sample, or pieces made again. Holds nothing about the buyer.
 *
 * @property string $kind
 * @property string $status
 * @property int|null $order_id
 * @property int|null $item_id
 * @property int|null $supplier_id null = the owner's own workshop
 * @property int|null $supplier_order_id
 * @property int|null $again_of the job whose bad pieces this one replaces
 * @property int|null $product_id
 * @property int|null $artwork_id
 * @property string $option
 * @property string $name
 * @property string|null $sku
 * @property int $quantity
 * @property string|null $colour
 * @property string|null $method
 * @property string|null $blank the piece it is printed on
 * @property string|null $neck_label
 * @property string|null $packaging
 * @property string|null $positions where it is printed, when there is no design of a customer
 * @property string|null $note
 * @property string|null $reason
 * @property \Illuminate\Support\Carbon|null $due_on
 * @property int|null $cost_minor
 * @property string|null $currency
 * @property int|null $good
 * @property int|null $bad
 * @property \Illuminate\Support\Carbon|null $made_at
 * @property \Illuminate\Support\Carbon|null $checked_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ShopOrder|null $order
 * @property-read OrderArtwork|null $artwork
 * @property-read Supplier|null $supplier
 * @property-read SupplierOrder|null $supplierOrder
 */
class ProductionJob extends Model
{
    protected $fillable = ['kind', 'status', 'order_id', 'item_id', 'supplier_id', 'supplier_order_id', 'again_of', 'product_id', 'artwork_id', 'option', 'name', 'sku', 'quantity', 'colour', 'method', 'blank',
        'neck_label', 'packaging', 'positions', 'note', 'reason', 'due_on', 'cost_minor', 'currency', 'good', 'bad', 'made_at', 'checked_at', 'late_told_at', 'user_id', 'form'];

    protected $attributes = ['kind' => 'order', 'status' => 'waiting', 'option' => ''];

    protected function casts(): array
    {
        return ['order_id' => 'integer', 'item_id' => 'integer', 'supplier_id' => 'integer', 'supplier_order_id' => 'integer', 'again_of' => 'integer', 'product_id' => 'integer', 'artwork_id' => 'integer', 'quantity' => 'integer',
            'cost_minor' => 'integer', 'good' => 'integer', 'bad' => 'integer', 'due_on' => 'date', 'made_at' => 'datetime', 'checked_at' => 'datetime', 'late_told_at' => 'datetime'];
    }

    public const STATUSES = ['waiting' => 'Waiting', 'making' => 'Being made', 'made' => 'Made, not checked yet', 'checked' => 'Checked', 'failed' => 'Went wrong', 'cancelled' => 'Cancelled'];

    public const KINDS = ['order' => 'For an order', 'sample' => 'Sample', 'again' => 'Made again'];

    public const METHODS = ['dtg' => 'Printed directly on the fabric (DTG)', 'dtf' => 'Film transfer (DTF)', 'screen' => 'Screen printing', 'sublimation' => 'Sublimation', 'embroidery' => 'Embroidery',
        'all_over' => 'All-over print', 'cut_sew' => 'Cut and sewn', 'other' => 'Something else (see the note)'];

    /** Not finished. */
    public const OPEN = ['waiting', 'making', 'made'];

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return BelongsTo<OrderArtwork, $this> */
    public function artwork(): BelongsTo
    {
        return $this->belongsTo(OrderArtwork::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<SupplierOrder, $this> */
    public function supplierOrder(): BelongsTo
    {
        return $this->belongsTo(SupplierOrder::class);
    }

    /** @return HasMany<QualityCheck, $this> */
    public function checks(): HasMany
    {
        return $this->hasMany(QualityCheck::class, 'job_id')->orderBy('id');
    }

    /** @return HasMany<SupplyEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SupplyEvent::class, 'job_id')->orderBy('id');
    }

    /** @return HasMany<ProductionJob, $this> the ones that replace bad pieces of this one */
    public function again(): HasMany
    {
        return $this->hasMany(ProductionJob::class, 'again_of')->orderBy('id');
    }

    /**
     * Not cancelled, and not at a supplier who said no or whose order was cancelled: those pieces do not come.
     *
     * @param  Builder<ProductionJob>  $jobs
     */
    public function scopeLive(Builder $jobs): void
    {
        $jobs->where('status', '!=', 'cancelled')->where(fn (Builder $q) => $q->whereNull('supplier_order_id')->orWhereHas('supplierOrder', fn (Builder $o) => $o->whereNotIn('status', SupplierOrder::ENDED)));
    }

    /** @param  Builder<ProductionJob>  $jobs */
    public function scopeLate(Builder $jobs): void
    {
        $jobs->whereIn('status', self::OPEN)->where('due_on', '<', now()->toDateString());
    }

    public function isLate(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->due_on !== null && $this->due_on->toDateString() < now()->toDateString();
    }

    public function number(): string
    {
        return 'J-'.$this->id;
    }

    public function label(): string
    {
        return $this->name.($this->option === '' ? '' : ', '.$this->option);
    }

    public function maker(): string
    {
        return $this->supplier_id === null ? 'Your own workshop' : (string) $this->supplier?->name;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status].($this->status === 'checked' && $this->bad > 0 ? ', '.$this->bad.' bad' : '');
    }

    /** Bad pieces that nobody makes again yet. */
    public function toRepeat(): int
    {
        if ($this->status === 'cancelled') {
            return 0;
        }
        $again = $this->again->reject(fn (ProductionJob $job) => $job->status === 'cancelled' || in_array($job->supplierOrder?->status, SupplierOrder::ENDED, true));

        return max(0, (int) $this->bad - (int) $again->sum('quantity'));
    }

    /** Its supplier order was approved: what is made may not change any more. */
    public function isFixed(): bool
    {
        return $this->supplierOrder !== null && ! $this->supplierOrder->isDraft();
    }

    /** Why the supplier cannot be making it; null when they can, or when it is made here. */
    public function supplierObstacle(): ?string
    {
        return match (true) {
            $this->supplierOrder === null, in_array($this->supplierOrder->status, SupplierOrder::SHOWN, true) => null,
            in_array($this->supplierOrder->status, SupplierOrder::ENDED, true) => 'The supplier order '.$this->supplierOrder->number().' ended. The supplier does not make this.',
            default => 'The supplier does not have this yet. First somebody approves and sends the supplier order '.$this->supplierOrder->number().'.',
        };
    }

    /** A remake at a supplier ends with its supplier order. Work here that went wrong can be given up, so a supplier can do it. */
    public function canBeCancelled(): bool
    {
        return in_array($this->status, ['waiting', 'making'], true) ? ! ($this->kind === 'again' && $this->supplier_order_id !== null)
            : $this->status === 'failed' && $this->kind === 'order' && $this->supplier_id === null && $this->toRepeat() === $this->quantity;
    }

    /** @return array<string, string> side => "Front, 280 × 350 mm" */
    public function printed(): array
    {
        $printed = [];
        foreach ($this->artwork?->sides() ?? [] as $side) {
            $area = $this->artwork->areas[$side];
            $printed[$side] = (DesignContent::SIDES[$side] ?? $side).', '.$area['w'].' × '.$area['h'].' mm';
        }

        return $printed;
    }

    /** Why it cannot be printed now; null when it can. */
    public function obstacle(): ?string
    {
        return match (true) {
            $this->order !== null && ! $this->order->isPaid() => 'This order was refunded. Do not make it.',
            $this->order !== null && OrderDesk::holds($this->order) => 'This order is on hold. Do not make it yet.',
            $this->artwork_id === null => null,
            $this->artwork === null || ! $this->artwork->isIntact() => 'Do not print this. It is not what the customer approved.',
            ! $this->artwork->hasPrints() => 'The files for the printer are not ready. Look at the order’s page.',
            default => null,
        };
    }
}
