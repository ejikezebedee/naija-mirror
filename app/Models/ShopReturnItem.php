<?php

namespace App\Models;

use App\Services\Shop\Returns\ReturnRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pieces of one line of an order in a return.
 *
 * @property int $id
 * @property int $return_id
 * @property int $order_item_id
 * @property int $quantity
 * @property string|null $wish_option the size the buyer wants instead
 * @property int|null $stopped pieces that are not with the buyer and are not sent any more
 * @property int|null $back good ones that went into the stock; null until somebody looked
 * @property int|null $bad damaged ones, written down as damaged
 * @property int|null $arrived all that was in the parcel, with those that are neither good nor damaged
 * @property int|null $missing not in the parcel
 * @property int|null $found turned up while a refund for them waited for its end: with the buyer, when it does not go
 * @property string|null $condition
 * @property int|null $new_item_id
 * @property-read ShopOrderItem $line
 */
class ShopReturnItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['return_id', 'order_item_id', 'quantity', 'wish_option', 'stopped', 'back', 'bad', 'missing', 'found', 'arrived', 'condition', 'new_item_id'];

    protected function casts(): array
    {
        return ['order_item_id' => 'integer', 'quantity' => 'integer', 'stopped' => 'integer', 'back' => 'integer', 'bad' => 'integer', 'missing' => 'integer', 'found' => 'integer', 'arrived' => 'integer', 'new_item_id' => 'integer'];
    }

    /** @return BelongsTo<ShopOrderItem, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(ShopOrderItem::class, 'order_item_id');
    }

    public function label(?int $many = null): string
    {
        $many ??= $this->quantity;

        return $this->line->name.($this->line->option === null ? '' : ', '.$this->line->option).($many > 1 ? ' × '.$many : '');
    }

    /** Pieces the buyer has and sends back, when they have to send something back. A file stays where it is. */
    public function comesBack(): int
    {
        return ReturnRules::sort($this->line) === 'file' ? 0 : $this->quantity - (int) $this->stopped;
    }

    /** Pieces that money or new pieces are given for. */
    public function counts(): int
    {
        return $this->quantity - (int) $this->missing;
    }
}
