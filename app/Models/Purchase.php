<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the owner bought from a supplier. A note for the owner: the site sends it to nobody and pays nothing.
 *
 * @property int $supplier_id
 * @property string $status
 * @property string $currency
 * @property int|null $delivery_minor
 * @property \Illuminate\Support\Carbon|null $expected_on
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $ordered_at
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read Supplier $supplier
 */
class Purchase extends Model
{
    protected $fillable = ['supplier_id', 'status', 'currency', 'delivery_minor', 'expected_on', 'note', 'ordered_at', 'closed_at', 'user_id'];

    protected function casts(): array
    {
        return ['delivery_minor' => 'integer', 'expected_on' => 'date', 'ordered_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public const STATUSES = ['draft' => 'Not ordered yet', 'ordered' => 'On its way', 'part' => 'Partly here', 'received' => 'All here', 'closed' => 'Closed'];

    /** More is expected. */
    public const OPEN = ['ordered', 'part'];

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<PurchaseLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseLine::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function number(): string
    {
        return 'P-'.$this->id;
    }
}
