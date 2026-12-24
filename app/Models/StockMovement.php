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
 * @property \Illuminate\Support\Carbon $created_at
 */
class StockMovement extends Model
{
    public const REASONS = ['opening' => 'First number', 'sale' => 'Sold', 'owner' => 'You changed it', 'removed' => 'Size taken away', 'correction' => 'Corrected at the nightly check'];

    public const UPDATED_AT = null;

    protected $fillable = ['option', 'reason', 'before', 'after', 'order_id', 'user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock history is append-only.'));
    }

    protected function casts(): array
    {
        return ['before' => 'integer', 'after' => 'integer'];
    }

    public function label(): string
    {
        return self::REASONS[$this->reason] ?? $this->reason;
    }

    /** "5 → 3" */
    public function numbers(): string
    {
        $after = $this->after ?? 'no limit';

        return $this->reason === 'opening' ? (string) $after : ($this->before ?? 'no limit').' → '.$after;
    }
}
