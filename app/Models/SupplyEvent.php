<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One thing that happened to a supplier order or a production job. Holds nothing about the buyer.
 *
 * @property string $event
 * @property string|null $note
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 */
class SupplyEvent extends Model
{
    public const UPDATED_AT = null;

    public const LABELS = ['made' => 'Written down', 'changed' => 'Changed', 'approved' => 'Approved', 'reopened' => 'Approval taken back', 'sent' => 'Sent to the supplier', 'confirmed' => 'The supplier said yes', 'dispatched' => 'On its way',
        'arrived' => 'Arrived', 'refused' => 'The supplier said no', 'cancelled' => 'Cancelled', 'invoice' => 'Invoice or payment written down', 'problem' => 'Problem', 'solved' => 'Problem solved',
        'waiting' => 'Back to waiting', 'making' => 'Being made', 'finished' => 'Made', 'failed' => 'Went wrong', 'checked' => 'Checked', 'again' => 'Bad pieces are made again', 'cost' => 'Cost written down'];

    protected $fillable = ['supplier_order_id', 'job_id', 'event', 'note', 'user_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('This history is append-only.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->event] ?? $this->event;
    }
}
