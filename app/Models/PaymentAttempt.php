<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One try to pay an order. An order can have several, and at most one of them is PAID. Holds no card and no address.
 *
 * @property int $id
 * @property int $order_id
 * @property int $number 1 for the first try of its order
 * @property string $provider
 * @property string $reference what the payment company calls it back by; it holds the order's secret address
 * @property string $state
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $page
 * @property string|null $provider_id
 * @property string|null $channel
 * @property int|null $fee_minor
 * @property string|null $problem
 * @property string|null $dispute
 * @property \Illuminate\Support\Carbon|null $looked_at
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property ShopOrder $order
 */
class PaymentAttempt extends Model
{
    /** The payment page did not open, so the buyer never saw this one. */
    public const UNOPENED = 'unopened';

    public const OPEN = 'open';

    /** Declined for now. The buyer can still pay it on the old page, so it is asked about as long as an open one. */
    public const FAILED = 'failed';

    public const PAID = 'paid';

    /** Paid as well, after the order was paid already: this money has to go back. */
    public const EXTRA = 'extra';

    public const STATES = [self::UNOPENED => 'Page did not open', self::OPEN => 'Not finished', self::FAILED => 'Declined', self::PAID => 'Paid', self::EXTRA => 'Paid twice'];

    public const PROBLEMS = [
        'amount' => 'Another amount or currency was paid than the order asks for. The order is not counted as paid. Open this payment in your Paystack account.',
        'no_answer' => 'Paystack did not answer when we asked about it. We ask again every hour.',
        'refunded_there' => 'Paystack says money was given back, and it is not written down here. Open the order and write it down there, for the right payment.',
    ];

    protected $fillable = ['order_id', 'number', 'provider', 'reference', 'state', 'amount_minor', 'currency', 'page', 'provider_id', 'channel', 'fee_minor', 'problem', 'dispute', 'looked_at', 'paid_at'];

    protected $hidden = ['reference', 'page'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'amount_minor' => 'integer', 'fee_minor' => 'integer', 'looked_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return HasMany<ShopRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(ShopRefund::class, 'attempt_id')->orderBy('id');
    }

    /** Whether the money of this try is here. */
    public function hasMoney(): bool
    {
        return $this->state === self::PAID || $this->state === self::EXTRA;
    }

    /** What can still be given back: refunds that are asked for or on their way count as given. */
    public function left(): int
    {
        return $this->hasMoney() ? max(0, $this->amount_minor - (int) $this->refunds->whereIn('state', ShopRefund::COUNTING)->sum('amount_minor')) : 0;
    }

    public function amount(): string
    {
        return Money::label($this->amount_minor, $this->currency);
    }

    public function stateLabel(): string
    {
        return self::STATES[$this->state] ?? $this->state;
    }

    /** "Card", "Bank transfer": the payment company's own word, made readable. */
    public function way(): string
    {
        return $this->channel === null ? '' : ucfirst(str_replace('_', ' ', $this->channel));
    }
}
