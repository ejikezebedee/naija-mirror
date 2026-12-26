<?php

namespace App\Models;

use App\Support\Money;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One paper for a buyer. What is printed on it is frozen when it is made: it never changes and is never deleted. Only its content
 * goes when its time is over (App\Services\Shop\Finance\Documents::prune).
 *
 * @phpstan-type Content array{uuid: string, kind: string, number: string|null, issued_on: string, order: string, paid_on: string, currency: string, seller: array<string, string>, buyer: list<string>, email: string,
 *     lines: list<array{0: string, 1: int, 2: int, 3: int}>, extras: list<array{0: string, 1: int}>, total: int, tax: array{rate: int, minor: int, net: int}|null, note: string|null, corrects: array{number: string, issued_on: string}|null}
 *
 * @property int $id
 * @property string $uuid
 * @property string $event
 * @property string $kind
 * @property string|null $number
 * @property int $order_id
 * @property int|null $refund_id
 * @property int|null $corrects_id
 * @property string $currency
 * @property int $amount_minor
 * @property \Illuminate\Support\Carbon $issued_on
 * @property Content|null $content
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property ShopOrder $order
 */
class ShopDocument extends Model
{
    public const RECEIPT = 'receipt';

    public const REFUND_NOTE = 'refund_note';

    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    public const CANCELLATION = 'cancellation';

    public const KINDS = [self::RECEIPT => 'Payment confirmation', self::REFUND_NOTE => 'Refund confirmation', self::INVOICE => 'Invoice', self::CREDIT_NOTE => 'Credit note', self::CANCELLATION => 'Cancellation of an invoice'];

    /** Those with a number of their own, and how it begins. The others are only confirmations. */
    public const NUMBERED = [self::INVOICE => 'INV', self::CREDIT_NOTE => 'CN', self::CANCELLATION => 'CAN'];

    protected $fillable = ['uuid', 'event', 'kind', 'number', 'order_id', 'refund_id', 'corrects_id', 'currency', 'amount_minor', 'issued_on', 'content', 'user_id'];

    protected $hidden = ['content'];

    protected static function booted(): void
    {
        static::updating(fn (self $paper) => array_diff(array_keys($paper->getDirty()), ['content', 'updated_at']) === [] && $paper->content === null ?: throw new LogicException('A paper is never changed. A credit note corrects it.'));
        static::deleting(fn () => throw new LogicException('A paper is never deleted.'));
    }

    protected function casts(): array
    {
        return ['content' => 'encrypted:array', 'issued_on' => 'date', 'amount_minor' => 'integer', 'order_id' => 'integer', 'refund_id' => 'integer', 'corrects_id' => 'integer', 'user_id' => 'integer'];
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** Before the table is there, the address of a paper leads nowhere. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return Tables::ready($this->getTable()) ? parent::resolveRouteBinding($value, $field) : null;
    }

    /** Its time was over, so what was on it was deleted. */
    public function isGone(): bool
    {
        return ($this->getAttributes()['content'] ?? null) === null;
    }

    /** What is printed on it; null when it is gone, or when it cannot be read. One bad paper must not break a page. @return Content|null */
    public function read(): ?array
    {
        return rescue(fn () => $this->content);
    }

    /** Whether the content is the one this paper was made with. */
    public function isIntact(): bool
    {
        $c = $this->read();

        return $c !== null && [$c['uuid'], $c['kind'], $c['number'], $c['total'], $c['currency'], $c['issued_on']] === [$this->uuid, $this->kind, $this->number, $this->amount_minor, $this->currency, $this->issued_on->toDateString()];
    }

    public function label(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function amount(): string
    {
        return Money::label($this->amount_minor, $this->currency);
    }

    /** The name of the file, in plain letters. */
    public function fileName(): string
    {
        return strtolower($this->number ?? str_replace(' ', '-', $this->label()).'-'.substr($this->uuid, 0, 8)).'.pdf';
    }
}
