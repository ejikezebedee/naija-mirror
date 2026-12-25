<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money given back for one payment, whole or in part. ASKED, then a person sends it, then the payment company says how it went.
 *
 * @property int $id
 * @property string $uuid
 * @property int $order_id
 * @property int $attempt_id
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $reason for staff only: never sent to the buyer or the payment company
 * @property string $state
 * @property string|null $problem
 * @property bool $extra of money that was paid twice: the order stays as it is
 * @property bool $by_hand given back in the payment company's own account and only written down here
 * @property bool $put_back
 * @property string|null $provider_id
 * @property int|null $asked_by
 * @property int|null $decided_by
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $done_at
 * @property \Illuminate\Support\Carbon|null $told_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property ShopOrder $order
 * @property PaymentAttempt $attempt
 */
class ShopRefund extends Model
{
    public const ASKED = 'asked';

    public const DECLINED = 'declined';

    /** Somebody pressed the button and the payment company has not confirmed that it knows it. */
    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Those whose money counts as given back or promised. */
    public const COUNTING = [self::ASKED, self::SENDING, self::SENT, self::DONE];

    public const ON_ITS_WAY = [self::SENDING, self::SENT];

    public const STATES = [self::ASKED => 'Waits for a yes', self::DECLINED => 'Said no', self::SENDING => 'Being sent', self::SENT => 'On its way back', self::DONE => 'Given back', self::FAILED => 'Not given back'];

    public const PROBLEMS = [
        'no_answer' => 'Paystack did not answer. The money may be on its way or not. We ask every hour. Do not send it again in another way before you know.',
        'unknown' => 'Paystack’s answer does not show whether it has this refund. The money may have gone. Look in your Paystack account, under Refunds. Then the owner can close it below.',
        'refused' => 'Paystack refused it, so it could not be given back. Often there is not enough money in the Paystack account. No money moved. You can ask again.',
        'not_there' => 'Paystack’s list shows the other refunds of this payment and not this one, so it could not be given back. No money moved. You can ask again.',
        'closed' => 'The owner looked in the Paystack account: nothing could be given back with this refund. You can ask again.',
        'bank' => 'The refund did not go through: it could not be given back on the buyer’s way of paying. Ask again, or pay the buyer another way.',
        'attention' => 'Paystack needs something from you. Open your Paystack account, then Refunds.',
        'amount' => 'Paystack names another amount for this refund. Open your Paystack account and compare.',
    ];

    protected $fillable = ['uuid', 'order_id', 'attempt_id', 'amount_minor', 'currency', 'reason', 'state', 'problem', 'extra', 'by_hand', 'put_back', 'provider_id', 'asked_by', 'decided_by', 'sent_at', 'done_at', 'told_at'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'extra' => 'boolean', 'by_hand' => 'boolean', 'put_back' => 'boolean', 'sent_at' => 'datetime', 'done_at' => 'datetime', 'told_at' => 'datetime'];
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return BelongsTo<PaymentAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(PaymentAttempt::class, 'attempt_id');
    }

    /** @return BelongsTo<User, $this> */
    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function reference(): string
    {
        return 'nmr-'.$this->uuid;
    }

    /** A person may press the button: once. After that it is only asked about, because a second message could pay twice. */
    public function canBeSent(): bool
    {
        return $this->state === self::ASKED;
    }

    /** It waits for something the site cannot find out or do, so the owner may say how it ended. */
    public function isStuck(): bool
    {
        return in_array($this->state, self::ON_ITS_WAY, true) && in_array($this->problem, ['unknown', 'attention', 'amount'], true);
    }

    /** Failed as far as we know; if the payment company says later that it went, that counts. */
    public function canStillTurnOut(): bool
    {
        return $this->state === self::FAILED && in_array($this->problem, ['not_there', 'closed'], true);
    }

    public function amount(): string
    {
        return Money::label($this->amount_minor, $this->currency);
    }

    public function stateLabel(): string
    {
        return self::STATES[$this->state] ?? $this->state;
    }
}
