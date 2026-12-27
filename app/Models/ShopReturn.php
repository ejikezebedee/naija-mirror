<?php

namespace App\Models;

use App\Services\Shop\History;
use App\Services\Shop\Returns\Claims;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Returns\Worth;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * What a buyer wants to give back, and how it went. App\Services\Shop\Returns\Returns is the only place that writes it.
 *
 * @property int $id
 * @property string $uuid
 * @property string $form
 * @property string $number
 * @property int $order_id
 * @property string $kind
 * @property string $reason
 * @property string $wish
 * @property string $status
 * @property string|null $words
 * @property string|null $answer what the buyer reads
 * @property string|null $objection
 * @property string|null $refusal
 * @property int|null $days
 * @property bool|null $in_time null when nobody can say
 * @property bool|null $send_back
 * @property string|null $pays who pays the way back: buyer or shop, as the owner's rule said
 * @property string|null $carrier_name
 * @property string|null $tracking
 * @property string|null $refund_key the uuid in shop_refunds
 * @property int|null $money_order_id the order whose payment it is; another one when a replacement comes back
 * @property int|null $refund_minor
 * @property int|null $value_minor the price of the pieces before discounts
 * @property int|null $extras_minor the part of the refund that is delivery and gift wrapping
 * @property int|null $new_order_id
 * @property int|null $decided_by
 * @property \Illuminate\Support\Carbon|null $withdrew_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at when our confirmation of the withdrawal last left
 * @property int|null $confirmations how often it left
 * @property list<array{key: string, minor: int, extras: int}>|null $earlier_refunds that went, or may still turn out to have gone
 * @property array<int, int>|null $earlier_from what was taken off the refund for other requests about the same pieces, by their id
 * @property \Illuminate\Support\Carbon|null $objected_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property \Illuminate\Support\Carbon|null $received_at
 * @property \Illuminate\Support\Carbon|null $inspected_at
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read ShopOrder $order
 * @property-read ShopOrder|null $newOrder
 * @property-read ShopRefund|null $refund
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopReturnItem> $items
 * @property-read \Illuminate\Database\Eloquent\Collection<int, ShopCareFile> $photos
 */
class ShopReturn extends Model
{
    public const RETURN = 'return';

    public const WITHDRAWAL = 'withdrawal';

    public const ASKED = 'asked';

    public const APPROVED = 'approved';

    public const RECEIVED = 'received';

    public const INSPECTED = 'inspected';

    public const DONE = 'done';

    public const REFUSED = 'refused';

    public const OBJECTED = 'objected';

    public const CANCELLED = 'cancelled';

    /** What the office reads. */
    public const STATUSES = [self::ASKED => 'New', self::OBJECTED => 'The buyer asks again', self::APPROVED => 'Accepted', self::RECEIVED => 'Arrived', self::INSPECTED => 'Checked', self::DONE => 'Finished', self::REFUSED => 'Refused', self::CANCELLED => 'Taken back by the buyer'];

    /** Somebody still has to do something. */
    public const OPEN = [self::ASKED, self::OBJECTED, self::APPROVED, self::RECEIVED, self::INSPECTED];

    /** The reasons a buyer chooses from. Those in FAULTS are our doing, so no time limit counts for them. */
    public const REASONS = ['faulty' => 'It is broken or does not work', 'damaged' => 'It arrived damaged', 'wrong' => 'It is not what I ordered', 'missing' => 'Something is missing', 'size' => 'The size does not fit', 'mind' => 'I changed my mind', 'other' => 'Something else'];

    /** Why the shop cancelled an order before sending it (kind: withdrawal). The buyer finds the words in their file. */
    public const BY_SHOP = ['shop_none' => 'We do not have it any more', 'shop_asked' => 'The buyer asked us to', 'shop_address' => 'We cannot send it to this address', 'shop_mistake' => 'We made a mistake', 'shop_other' => 'Another reason'];

    public const FAULTS = ['faulty', 'damaged', 'wrong', 'missing'];

    public const WISHES = ['money' => 'My money back', 'size' => 'Another size', 'replace' => 'The same again'];

    /** Why the office says no. The first two never count for a fault. */
    public const REFUSALS = ['late' => 'It came after your days', 'own' => 'It was made to the buyer’s own design', 'file' => 'It is a file', 'used' => 'It was used or washed', 'nothing' => 'We found no fault', 'other' => 'Another reason'];

    public const CONDITIONS = ['new' => 'Like new', 'opened' => 'Opened, not used', 'worn' => 'Worn or washed', 'faulty' => 'Faulty, as the buyer said', 'damaged' => 'Damaged on the way back', 'none' => 'Nothing arrived'];

    private const DECIDING = 'We checked it. We decide now and write to you by email.';

    protected $fillable = ['uuid', 'form', 'number', 'order_id', 'kind', 'reason', 'wish', 'status', 'words', 'answer', 'objection', 'refusal', 'days', 'in_time', 'send_back', 'pays', 'carrier_name', 'tracking', 'refund_key', 'money_order_id',
        'refund_minor', 'value_minor', 'extras_minor', 'new_order_id', 'decided_by', 'withdrew_at', 'confirmed_at', 'confirmations', 'earlier_refunds', 'earlier_from', 'objected_at', 'sent_at', 'approved_at', 'received_at', 'inspected_at', 'closed_at'];

    protected $hidden = ['form', 'words', 'answer', 'objection'];

    protected function casts(): array
    {
        return ['order_id' => 'integer', 'words' => 'encrypted', 'answer' => 'encrypted', 'objection' => 'encrypted', 'days' => 'integer', 'in_time' => 'boolean', 'send_back' => 'boolean', 'refund_minor' => 'integer', 'value_minor' => 'integer', 'extras_minor' => 'integer',
            'earlier_refunds' => 'array', 'earlier_from' => 'array', 'confirmations' => 'integer', 'money_order_id' => 'integer', 'new_order_id' => 'integer', 'withdrew_at' => 'datetime', 'confirmed_at' => 'datetime', 'objected_at' => 'datetime', 'sent_at' => 'datetime', 'approved_at' => 'datetime', 'received_at' => 'datetime', 'inspected_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** "R-7KQ2MD": easy to read out, without letters and numbers that look the same. */
    public static function freeNumber(): string
    {
        do {
            $number = 'R-'.substr(str_shuffle(str_repeat('ACDEFGHJKLMNPQRTUVWXY34679', 3)), 0, 6);
        } while (self::query()->where('number', $number)->exists());

        return $number;
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function newOrder(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'new_order_id');
    }

    /** @return BelongsTo<ShopRefund, $this> */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(ShopRefund::class, 'refund_key', 'uuid');
    }

    /** @return HasMany<ShopReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ShopReturnItem::class, 'return_id')->orderBy('id');
    }

    /** @return HasMany<ShopCareFile, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ShopCareFile::class, 'return_id')->orderBy('id');
    }

    /** @return HasMany<ShopReturnEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShopReturnEvent::class, 'return_id')->orderBy('id');
    }

    public function note(string $event, ?User $user = null): void
    {
        History::write(fn () => $this->events()->create(['event' => $event, 'user_id' => $user?->id]));
    }

    public function isFault(): bool
    {
        return in_array($this->reason, self::FAULTS, true);
    }

    public function isByShop(): bool
    {
        return isset(self::BY_SHOP[$this->reason]);
    }

    /** What it is called in the office. */
    public function title(): string
    {
        return ($this->isByShop() ? 'Cancelled order ' : ($this->kind === self::WITHDRAWAL ? 'Withdrawal ' : 'Return ')).$this->number;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Once after a no; the second answer is the last one here. */
    public function canObject(): bool
    {
        return $this->status === self::REFUSED && $this->objected_at === null;
    }

    public function canBeTakenBack(): bool
    {
        // Pieces that are not sent any more would be neither with the buyer nor paid back.
        return ! $this->hasStopped() && ($this->status === self::ASKED || ($this->status === self::APPROVED && $this->send_back === true && $this->sent_at === null));
    }

    /** Some of its pieces are not with the buyer and are not sent any more. */
    public function hasStopped(): bool
    {
        return $this->items->contains(fn (ShopReturnItem $item) => $item->stopped > 0);
    }

    /** The buyer has to send something, or it arrived, but nothing of it can come any more: then somebody can decide now. */
    public function stopWaiting(): void
    {
        if (($this->status === self::RECEIVED || ($this->status === self::APPROVED && $this->send_back === true)) && $this->items->every(fn (ShopReturnItem $item) => $item->comesBack() === 0)) {
            $this->update(['status' => self::APPROVED, 'send_back' => false, 'received_at' => null]);
        }
    }

    /** They asked for this before, and may still say that they withdraw from the order instead, unless all money for it is back. */
    public function canBecomeWithdrawal(): bool
    {
        return $this->withdrew_at === null && $this->new_order_id === null && ! in_array($this->status, [self::REFUSED, self::CANCELLED], true)
            && ($this->refund_key === null || $this->refundFailed() || Worth::open($this) > 0);
    }

    /**
     * Refunds of this return before the one it has now, that count: not those that did not go. The state is null also when it was
     * written down without a payment record.
     *
     * @return list<array{key: string, minor: int, extras: int, state: string|null}>
     */
    public function earlierRefunds(): array
    {
        $states = $this->earlier_refunds === null ? collect() : ShopRefund::query()->whereIn('uuid', array_column($this->earlier_refunds, 'key'))->pluck('state', 'uuid');

        return array_values(array_filter(array_map(fn (array $one): array => $one + ['state' => $states[$one['key']] ?? null], $this->earlier_refunds ?? []), fn (array $one) => ! in_array($one['state'], [ShopRefund::DECLINED, ShopRefund::FAILED], true)));
    }

    /** What went back for the same pieces before, without delivery and wrapping. */
    public function earlier(): int
    {
        return array_sum(array_map(fn (array $one) => $one['minor'] - $one['extras'], $this->earlierRefunds()));
    }

    public function earlierExtras(): int
    {
        return array_sum(array_column($this->earlierRefunds(), 'extras'));
    }

    /** Whether one of the earlier ones is not finished. */
    public function earlierPending(): bool
    {
        return array_intersect(array_column($this->earlierRefunds(), 'state'), [ShopRefund::ASKED, ...ShopRefund::ON_ITS_WAY]) !== [];
    }

    /**
     * Those somebody still has to do something about: the open ones, and those whose refund did not go. The second part is refundFailed() for a list.
     *
     * @param  Builder<ShopReturn>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->where(fn ($q) => $q->whereIn('status', self::OPEN)->orWhere(fn ($done) => $done->where('status', self::DONE)->whereNotNull('refund_key')->where(fn ($no) => $no
            ->whereHas('refund', fn ($r) => $r->whereIn('state', [ShopRefund::DECLINED, ShopRefund::FAILED]))
            ->orWhere(fn ($lost) => $lost->whereDoesntHave('refund')->where('closed_at', '<', now()->subMinutes(5))->whereIn('money_order_id', ShopOrder::query()->where('status', ShopOrder::PAID)->select('id'))))));
    }

    /** Nothing more is expected from the buyer, so money or new pieces can go. */
    public function canBeSettled(): bool
    {
        return $this->status === self::INSPECTED || ($this->status === self::APPROVED && $this->send_back === false) || ($this->status === self::DONE && $this->refundFailed());
    }

    public function refundFailed(): bool
    {
        if ($this->refund_key === null) {
            return false;
        }
        if ($this->refund !== null) {
            return in_array($this->refund->state, [ShopRefund::DECLINED, ShopRefund::FAILED], true);
        }

        // Decided, but the refund itself was never written down, because the server stopped just then. An older order without a
        // payment record has no refund record either: there the order itself says that the money is back.
        return $this->closed_at?->lt(now()->subMinutes(5)) === true && ShopOrder::query()->whereKey($this->money_order_id)->where('status', ShopOrder::PAID)->exists();
    }

    /**
     * Takes the refund off this return, so somebody can decide again. It is kept as an earlier one when it counts, or when it did not go
     * as far as we know but may still turn out to have gone: its money counts as soon as it does.
     *
     * @return array<string, mixed>
     */
    public function withoutRefund(): array
    {
        $keep = $this->refund_key !== null && (! $this->refundFailed() || $this->refund?->canStillTurnOut() === true);

        // The order whose payment it was stays: ofRefund() finds an earlier refund by it.
        return ['money_order_id' => $keep || $this->earlier_refunds !== null ? $this->money_order_id : null] + Returns::NO_MONEY
            + ($keep ? ['earlier_refunds' => [...$this->earlier_refunds ?? [], ['key' => $this->refund_key, 'minor' => (int) $this->refund_minor, 'extras' => (int) $this->extras_minor]]] : []);
    }

    /**
     * A return that ends without a new refund ended with the last earlier one that counts. It becomes the refund of this return again,
     * so stock, delivery and pages know what paid the pieces. Call it with the order locked.
     */
    public function endWithEarlierRefund(): void
    {
        $last = $this->refund_key === null && $this->new_order_id === null ? collect($this->earlierRefunds())->last() : null;
        if ($last !== null) {
            $worth = Worth::of($this, true);
            $this->update(['refund_key' => $last['key'], 'money_order_id' => $worth->order->id, 'refund_minor' => $last['minor'], 'extras_minor' => $last['extras'], 'value_minor' => $worth->value, 'earlier_from' => $worth->from ?: null,
                'earlier_refunds' => array_values(array_filter($this->earlier_refunds ?? [], fn (array $one) => $one['key'] !== $last['key'])) ?: null]);
        }
    }

    /** The return a refund belongs to, also when it is an earlier one of it. */
    public static function ofRefund(ShopRefund $refund, bool $lock = false): ?self
    {
        // By its order, so only returns of that order are locked.
        return Returns::ready() ? self::query()->where('money_order_id', $refund->order_id)->where(fn ($q) => $q->where('refund_key', $refund->uuid)->orWhere('earlier_refunds', 'like', '%'.$refund->uuid.'%'))->when($lock, fn ($q) => $q->lockForUpdate())->first() : null;
    }

    /**
     * Another amount went back than the one that was asked for. The pieces are paid first, then delivery and wrapping. When it was less,
     * somebody decides about the rest. Call it with the order locked.
     */
    public static function refundWas(ShopRefund $refund, int $amount, ?User $user): void
    {
        if (($return = self::ofRefund($refund, true)) === null) {
            return;
        }
        $key = $refund->uuid;
        $extras = fn (int $before, int $of): int => min($of, max(0, $amount - ($before - $of)));
        if ($return->refund_key === $key) {
            $less = $amount < $return->refund_minor;
            $return->update(['refund_minor' => $amount, 'extras_minor' => $extras((int) $return->refund_minor, (int) $return->extras_minor)]);
            if ($less && $return->status === self::DONE) {
                $return->update($return->withoutRefund() + ['status' => $return->inspected_at === null ? self::APPROVED : self::INSPECTED, 'closed_at' => null]);
                Claims::openAgain($return);
            }
        } else {
            $return->update(['earlier_refunds' => array_map(fn (array $one) => $one['key'] === $key ? ['key' => $key, 'minor' => $amount, 'extras' => $extras($one['minor'], $one['extras'])] : $one, $return->earlier_refunds ?? [])]);
        }
        $return->note('other_amount', $user);
    }

    public function reasonLabel(): string
    {
        return self::BY_SHOP[$this->reason] ?? ($this->kind === self::WITHDRAWAL ? 'Withdrawal from the order' : (self::REASONS[$this->reason] ?? $this->reason));
    }

    public function money(): ?string
    {
        return $this->refund_minor === null ? null : Money::label($this->refund_minor, ShopOrder::query()->whereKey($this->money_order_id)->value('currency') ?? $this->order->currency);
    }

    /**
     * What went back for it before the refund it has now, and both together, when there was such a refund and all of them arrived.
     *
     * @return array{0: string, 1: string}|null
     */
    public function moneyInAll(): ?array
    {
        $before = $this->earlierRefunds();
        if ($before === [] || $this->refund?->state !== ShopRefund::DONE || $this->earlierPending()) {
            return null;
        }
        $currency = ShopOrder::query()->whereKey($this->money_order_id)->value('currency') ?? $this->order->currency;
        $sum = array_sum(array_column($before, 'minor'));

        return [Money::label($sum, $currency), Money::label($sum + (int) $this->refund_minor, $currency)];
    }

    /** Where it stands, for the buyer. */
    public function said(): string
    {
        return match ($this->status) {
            self::ASKED => 'We got your request. We are looking at it and write to you by email.',
            self::OBJECTED => 'We are looking at it once more and write to you by email.',
            self::APPROVED => $this->isByShop() ? 'We give your money back and write to you when we have done it.' : ($this->send_back ? ($this->sent_at === null ? 'We accepted it. Please send it back to us.' : 'It is on its way to us.') : 'We accepted it. You do not have to send anything back.'),
            self::RECEIVED => 'It arrived. We are checking it.',
            self::INSPECTED => self::DECIDING,
            self::REFUSED => 'We cannot accept this.',
            self::CANCELLED => 'You took this request back.',
            // Nobody agreed to the refund yet, or somebody said no: nothing is promised.
            default => $this->new_order_id !== null ? 'Finished. You get new pieces from us.' : ($this->refundFailed() || $this->refund?->state === ShopRefund::ASKED ? self::DECIDING : 'Finished.'),
        };
    }

    public static function newUuid(): string
    {
        return (string) Str::uuid();
    }
}
