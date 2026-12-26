<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One change of a stock number. Written by App\Services\Shop\Stock, never changed afterwards.
 *
 * @property int $product_id
 * @property string|null $option
 * @property string $reason
 * @property int|null $before null = no limit, or the first number
 * @property int|null $after null = no limit
 * @property int|null $order_id
 * @property int|null $user_id
 * @property int|null $quantity pieces that moved or broke without changing the number
 * @property int|null $place_id null = the main place
 * @property int|null $to_place_id
 * @property int|null $purchase_line_id
 * @property string|null $lot
 * @property string|null $note
 * @property \Illuminate\Support\Carbon $created_at
 */
class StockMovement extends Model
{
    public const REASONS = ['opening' => 'First number', 'sale' => 'Sold', 'owner' => 'You changed it', 'removed' => 'Size taken away', 'correction' => 'Corrected at the nightly check',
        'owed' => 'Sent to a buyer who waited', 'resent' => 'Sent to a buyer again', 'refund' => 'Put back after a refund', 'received' => 'Arrived from the supplier', 'arrived_damaged' => 'Arrived damaged', 'counted' => 'Counted',
        'found' => 'Found more', 'lost' => 'Missing', 'used' => 'Given away or used', 'damaged' => 'Damaged', 'returned' => 'Came back, good', 'returned_damaged' => 'Came back damaged', 'spoilt' => 'Put back too early: not here, or cannot be sold', 'refused_back' => 'Refused, so it goes back to the buyer', 'scrapped' => 'Damaged ones thrown away', 'moved' => 'Moved to another place',
        'swapped' => 'The buyer takes another size'];

    public const UPDATED_AT = null;

    protected $fillable = ['option', 'reason', 'before', 'after', 'order_id', 'user_id', 'quantity', 'place_id', 'to_place_id', 'purchase_line_id', 'lot', 'note', 'form'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock history is append-only.'));
    }

    protected function casts(): array
    {
        return ['before' => 'integer', 'after' => 'integer', 'quantity' => 'integer', 'place_id' => 'integer', 'to_place_id' => 'integer'];
    }

    public function label(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<Product, $this> */
    public function product(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<ShopOrder, $this> */
    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<User, $this> */
    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Where it was, or from where to where.
     *
     * @param  \Illuminate\Support\Collection<int, string>  $names  of all places
     */
    public function spot(\Illuminate\Support\Collection $names): string
    {
        $name = fn (?int $id): string => $id === null ? 'Main place' : (string) $names->get($id);

        return $name($this->place_id).($this->reason === 'moved' ? ' → '.$name($this->to_place_id) : '');
    }

    /** "5 → 3" */
    public function numbers(): string
    {
        $after = $this->after ?? 'no limit';
        if ($this->before === $this->after && $this->quantity !== null) {
            return $this->quantity.($this->quantity === 1 ? ' piece' : ' pieces');
        }

        return $this->reason === 'opening' ? (string) $after : ($this->before ?? 'no limit').' → '.$after;
    }
}
