<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One email about a recall to the buyer of one order.
 *
 * @property int $recall_id
 * @property int $order_id
 * @property 'waiting'|'sending'|'sent'|'failed' $status
 * @property \Illuminate\Support\Carbon|null $sent_at
 */
class ProductRecallNotice extends Model
{
    public const STATUSES = ['waiting' => 'Waits to be sent', 'sending' => 'Is being sent', 'sent' => 'Sent', 'failed' => 'Did not go out'];

    protected $fillable = ['recall_id', 'order_id', 'status', 'user_id', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /** @return BelongsTo<ProductRecall, $this> */
    public function recall(): BelongsTo
    {
        return $this->belongsTo(ProductRecall::class, 'recall_id');
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }
}
