<?php

namespace App\Services\Shop\Finance;

use App\Models\Setting;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Payments\Attempts;
use App\Support\AddressFormat;
use App\Support\ShopSwitch;
use App\Support\Tables;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Papers for the buyer. Without everything an invoice needs, a paper is only a confirmation, without a number. Numbers are given
 * under a lock in the same transaction as the paper, so a number is never missing and never given twice. Paying never waits for this.
 * An order loses its address 13 months after the payment (ShopCheckout::prune): the confirmations go then too, and no new paper is
 * made that would keep the address longer.
 *
 * @phpstan-import-type Content from ShopDocument
 */
final class Documents
{
    /** Months after the payment. So long the order's link alone opens a paper; the order loses its address then as well. */
    public const BY_LINK = 13;

    /** The furthest a row of numbers is moved at once: more is a typing mistake, and it cannot be taken back. */
    private const FURTHEST = 1000;

    public function __construct(private readonly Seller $seller, private readonly AuditLogger $audit) {}

    public static function ready(): bool
    {
        return Tables::ready('shop_documents');
    }

    public static function isOn(): bool
    {
        return self::ready() && ShopSwitch::Documents->isOn();
    }

    /** @return array{made: int, failed: int} */
    public function run(): array
    {
        $done = ['made' => 0, 'failed' => 0];
        if (! self::isOn()) {
            return $done;
        }
        foreach ($this->waiting()->lazyById(100) as $order) {
            try {
                $done['made'] += $this->make($order);
            } catch (Throwable $e) {
                report($e);
                $done['failed']++;
            }
        }

        return $done;
    }

    /**
     * The papers of an order, and makes what is missing. A failure shows only what is there.
     *
     * @return Collection<int, ShopDocument>
     */
    public function of(ShopOrder $order): Collection
    {
        if (! self::ready()) {
            return collect();
        }
        if (self::isOn() && $order->paid_at !== null && $this->waiting()->whereKey($order->id)->exists()) {
            rescue(fn () => $this->make($order));
        }

        return ShopDocument::query()->where('order_id', $order->id)->orderBy('id')->get()->toBase();
    }

    /** Why this order gets no invoice, in plain words; null when it can. */
    public function why(ShopOrder $order): ?string
    {
        $has = $this->seller->details();

        return match (true) {
            ! self::sold($order) => 'Only a sale with real money gets an invoice.',
            $this->seller->missing() !== [] => 'Your details are not complete. Still needed: '.implode(', ', $this->seller->missing()).'.',
            $order->tax_minor > 0 && ! isset($has['tax_number']) => 'This order has tax inside, and your tax number is not typed.',
            ! ($order->tax_minor > 0) && ! isset($has['no_tax_note']) => 'This order was sold without tax, and the words for a sale without tax are not typed.',
            $order->paid_at < self::edge() => 'An invoice needs the buyer’s name and address, and the site deletes them '.self::BY_LINK.' months after the payment.',
            $order->delivery === null && $order->billing === null => 'An invoice needs the buyer’s name and address, and this order has none. An order for a file does not ask for them.',
            ! self::hasBuyer($order) => 'An invoice needs the buyer’s name and address, and this order does not have both.',
            default => null,
        };
    }

    /**
     * Sales that should have an invoice or a credit note, and why they have none.
     *
     * @return list<array{0: ShopOrder, 1: string}> newest first
     */
    public function stuck(): array
    {
        if (! self::isOn()) {
            return [];
        }
        $stuck = [];
        foreach (ShopDocument::query()->with('order')->where('kind', ShopDocument::INVOICE)->whereIn('order_id', $this->waiting()->select('id'))->orderByDesc('id')->limit(50)->get() as $invoice) {
            if ($invoice->read() === null) {
                $stuck[] = [$invoice->order, 'Money went back. A credit note repeats what is on the invoice, and what is on '.$invoice->number.($invoice->isGone() ? ' was deleted when its time was over' : ' cannot be read').'. No credit note was made.'];
            }
        }
        if ($this->seller->missing() === []) {
            foreach (Books::real()->where('amount_minor', '>', 0)->where(fn ($q) => $this->covered($q))->whereNotExists(self::made('invoice'))->orderByDesc('paid_at')->orderByDesc('id')->limit(50)->get() as $order) {
                if (($why = $this->why($order)) !== null) {
                    $stuck[] = [$order, $why];
                }
            }
        }

        return $stuck;
    }

    /** An invoice for an older order, because a person asked for it. */
    public function invoice(ShopOrder $order, User $user): bool
    {
        if (! self::isOn()) {
            throw new DomainException('Receipts and invoices are switched off on the Shop page.');
        }
        if (($why = $this->why($order)) !== null) {
            throw new DomainException($why);
        }

        return $this->make($order, $user) > 0;
    }

    /**
     * What is on a paper goes when its time is over; its number, day and amount stay. A confirmation goes with the address of its
     * order. An invoice, credit note or cancellation goes after the time the owner set, counted from the end of the year.
     */
    public function prune(): void
    {
        if (! self::ready()) {
            return;
        }
        $this->empty(ShopDocument::query()->whereNull('number')->whereIn('order_id', ShopOrder::query()->where('paid_at', '<', self::edge())->select('id')));
        $years = Setting::get('shop.documents.years');
        if (is_int($years) && $years > 0) {
            $this->empty(ShopDocument::query()->whereNotNull('number')->where('issued_on', '<', now()->startOfYear()->subYearsNoOverflow($years)->toDateString()));
        }
    }

    /** @param  Builder<ShopDocument>  $papers */
    private function empty(Builder $papers): void
    {
        $papers->whereNotNull('content')->lazyById(100)->each(fn (ShopDocument $d) => $d->update(['content' => null]));
    }

    /** Orders paid before this lose their address by themselves. */
    private static function edge(): Carbon
    {
        return now()->subMonthsNoOverflow(self::BY_LINK);
    }

    private static function sold(ShopOrder $order): bool
    {
        return $order->provider !== 'practice' && $order->paid_at !== null && $order->amount_minor > 0 && in_array($order->status, [ShopOrder::PAID, ShopOrder::REFUNDED], true);
    }

    /** Nothing of it left. An order that was stopped before has a day in "sent" too (returns, App\Services\Shop\Shipping\Parcels). */
    private static function neverSent(ShopOrder $order): bool
    {
        return $order->shipping_state === 'stopped' || ($order->sent_at === null && $order->shipping_state === null);
    }

    private static function hasBuyer(ShopOrder $order): bool
    {
        $typed = fn (?array $from, string ...$keys): bool => array_filter($keys, fn (string $key) => trim((string) ($from[$key] ?? '')) === '') === [];

        return ($typed($order->delivery, 'name') || $typed($order->billing, 'company')) && $typed($order->billing ?? $order->delivery, 'street', 'city');
    }

    private static function made(string $kinds, string $about = 'shop_orders.id'): \Closure
    {
        return fn ($q) => $q->selectRaw('1')->from('shop_documents')->whereColumn('shop_documents.'.($about === 'shop_orders.id' ? 'order_id' : 'refund_id'), $about)->whereIn('shop_documents.kind', explode(',', $kinds));
    }

    /**
     * Paid while the seller's details were complete.
     *
     * @param  Builder<ShopOrder>  $orders
     */
    private function covered(Builder $orders): void
    {
        $orders->whereRaw('1 = 0');
        foreach ($this->seller->spans() as [$from, $until]) {
            $orders->orWhere(fn ($q) => $q->where('paid_at', '>=', $from)->when($until !== null, fn ($q) => $q->where('paid_at', '<=', $until)));
        }
    }

    /** @return Builder<ShopOrder> orders with a paper missing */
    private function waiting(): Builder
    {
        $back = 'refund_note,credit_note,cancellation';

        return Books::real()->where('amount_minor', '>', 0)->where(fn ($q) => $q->where('paid_at', '>=', self::edge())->orWhereExists(self::made('invoice')))->where(function ($q) use ($back): void {
            $q->whereNotExists(self::made('receipt,invoice'))->orWhere(fn ($q) => $q->where('status', ShopOrder::REFUNDED)->whereNotExists(self::made($back)));
            if ($this->seller->missing() === []) {
                $q->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('delivery')->orWhereNotNull('billing'))->where(fn ($q) => $this->covered($q))->whereNotExists(self::made('invoice')));
            }
            if (Attempts::ready()) {
                $q->orWhereHas('refunds', fn ($r) => $r->where('state', ShopRefund::DONE)->where('extra', false)->whereNotExists(self::made($back, 'shop_refunds.id')));
            }
        });
    }

    /** @return int how many were made */
    private function make(ShopOrder $order, ?User $asked = null): int
    {
        return DB::transaction(function () use ($order, $asked): int {
            // The order first, as everywhere in the shop: two requests at once wait for each other here.
            $order = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! self::sold($order)) {
                return 0;
            }
            $have = ShopDocument::query()->where('order_id', $order->id)->lockForUpdate()->get()->keyBy('event');
            $before = $have->count();
            $invoice = $have->get('invoice:'.$order->id);
            if ($invoice === null && $this->why($order) === null && ($asked !== null || $this->seller->covers($order->paid_at))) {
                $invoice = $this->keep($order, ShopDocument::INVOICE, 'invoice:'.$order->id, $this->sale($order), $asked);
                $have->put($invoice->event, $invoice);
            }
            $late = $order->paid_at < self::edge();
            if ($invoice === null && ! $late && ! $have->has('receipt:'.$order->id)) {
                $have->put('receipt:'.$order->id, $this->keep($order, ShopDocument::RECEIPT, 'receipt:'.$order->id, $this->sale($order)));
            }
            // A confirmation would keep the buyer's email longer than the order does. A credit note needs what is on its invoice.
            foreach (($invoice === null ? $late : $invoice->read() === null) ? [] : $this->back($order) as [$id, $amount, $tax]) {
                $about = $id === null ? 'order-'.$order->id : (string) $id;
                $kind = match (true) {
                    $invoice === null => ShopDocument::REFUND_NOTE,
                    // All of it went back before anything was sent.
                    $amount === $order->amount_minor && $order->needs_delivery && self::neverSent($order) => ShopDocument::CANCELLATION,
                    default => ShopDocument::CREDIT_NOTE,
                };
                $event = ($invoice === null ? 'refund:' : 'credit:').$about;
                if (! $have->has($event)) {
                    $whole = $amount === $order->amount_minor;
                    $have->put($event, $this->keep($order, $kind, $event, ['total' => $amount, 'tax' => $this->tax($order, $amount, $tax)] + ($whole ? $this->sale($order) : ['lines' => [['Part of the money for order '.$order->number(), 1, $amount, $amount]], 'extras' => []]), null, $id, $invoice));
                }
            }

            return $have->count() - $before;
        }, 3);
    }

    /** @return list<array{0: int|null, 1: int, 2: int}> refund, amount, tax: the money that went back, oldest first */
    private function back(ShopOrder $order): array
    {
        $refunds = Attempts::ready() ? $order->refunds()->where('state', ShopRefund::DONE)->where('extra', false)->orderBy('done_at')->get() : collect();
        if ($refunds->isEmpty()) {
            // Refunded before refunds had their own records.
            return $order->status === ShopOrder::REFUNDED ? [[null, $order->amount_minor, (int) $order->tax_minor]] : [];
        }
        $tax = Books::taxBack($order, $refunds);

        return array_values($refunds->sortBy([['done_at', 'asc'], ['id', 'asc']])->map(fn (ShopRefund $r) => [$r->id, $r->amount_minor, $tax[$r->id] ?? 0])->all());
    }

    /** @return array<string, mixed> */
    private function sale(ShopOrder $order): array
    {
        return ['lines' => $order->items()->orderBy('id')->get()->map(fn ($i) => [$i->name.($i->option === null ? '' : ', '.$i->option), $i->quantity, $i->unit_minor, $i->unit_minor * $i->quantity])->values()->all(), 'extras' => $order->between(),
            'total' => $order->amount_minor, 'tax' => $this->tax($order, $order->amount_minor, (int) $order->tax_minor)];
    }

    /** @return array{rate: int, minor: int, net: int}|null only what was worked out when the order was made */
    private function tax(ShopOrder $order, int $amount, int $tax): ?array
    {
        return $order->tax_minor > 0 && $order->tax_rate !== null ? ['rate' => $order->tax_rate, 'minor' => $tax, 'net' => $amount - $tax] : null;
    }

    /** @param  array<string, mixed>  $of */
    private function keep(ShopOrder $order, string $kind, string $event, array $of, ?User $user = null, ?int $refund = null, ?ShopDocument $corrects = null): ShopDocument
    {
        $today = now()->startOfDay();
        $prefix = ShopDocument::NUMBERED[$kind] ?? null;
        $has = $this->seller->details();
        $first = $corrects?->content;
        $paper = ['uuid' => (string) Str::uuid(), 'kind' => $kind, 'number' => $prefix === null ? null : $this->number($kind, $prefix, $today), 'currency' => $order->currency, 'issued_on' => $today->toDateString()];

        return ShopDocument::query()->create($paper + ['event' => $event, 'order_id' => $order->id, 'refund_id' => $refund, 'corrects_id' => $corrects?->id, 'amount_minor' => $of['total'], 'user_id' => $user?->id, 'content' => $paper + $of + [
            'order' => $order->number(), 'paid_on' => (string) $order->paid_at?->toDateString(),
            // A credit note names the same two sides as its invoice, whatever changed since.
            'seller' => $prefix === null ? [] : ($first['seller'] ?? array_diff_key($has, ['no_tax_note' => 1])),
            'buyer' => $first['buyer'] ?? self::buyer($order), 'email' => $order->email,
            'note' => $prefix === null ? null : ($corrects === null ? ($order->tax_minor > 0 ? null : $has['no_tax_note'] ?? null) : $first['note'] ?? null),
            'corrects' => $corrects === null ? null : ['number' => (string) $corrects->number, 'issued_on' => $corrects->issued_on->toDateString()]]]);
    }

    /** @return list<string> */
    private static function buyer(ShopOrder $order): array
    {
        $to = $order->delivery ?? [];
        $address = $order->billing !== null ? explode("\n", $order->billTo()) : AddressFormat::lines($to);

        return array_values(array_filter([$to['name'] ?? '', ...$address], fn (string $line) => trim($line) !== ''));
    }

    /** The next number of its row. Whoever asks at the same time waits; when the paper fails, the number is free again. */
    private function number(string $kind, string $prefix, Carbon $day): string
    {
        $row = ['kind' => $kind, 'year' => $day->year];
        DB::table('shop_document_series')->insertOrIgnore($row + ['last' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $next = (int) DB::table('shop_document_series')->where($row)->lockForUpdate()->value('last') + 1;
        DB::table('shop_document_series')->where($row)->update(['last' => $next, 'updated_at' => now()]);

        return self::written($prefix, $day->year, $next);
    }

    private static function written(string $prefix, int $year, int $number): string
    {
        return $prefix.'-'.$year.'-'.str_pad((string) $number, 5, '0', STR_PAD_LEFT);
    }

    /** @return list<string> the last number given in each row, as it is printed */
    public static function lastNumbers(): array
    {
        return ! Tables::ready('shop_document_series') ? [] : DB::table('shop_document_series')->where('last', '>', 0)->orderBy('year')->orderBy('kind')->get()
            ->map(fn (object $row) => self::written(ShopDocument::NUMBERED[$row->kind] ?? $row->kind, (int) $row->year, (int) $row->last))->values()->all();
    }

    /**
     * After an older copy of the site was put back: buyers have papers with numbers that this copy does not know, and none of them
     * may be given twice. Only ever forward.
     *
     * @param  string  $last  the last number a buyer has, as it is printed: "INV-2026-00057"
     * @return string the number the next paper gets
     *
     * @throws DomainException in words for the office
     */
    public function moveForward(string $last): string
    {
        $kinds = array_flip(ShopDocument::NUMBERED);
        if (! Tables::ready('shop_document_series') || preg_match('/^('.implode('|', array_keys($kinds)).')-(\d{4})-(\d{5,9})$/D', $last, $parts) !== 1) {
            throw new DomainException('"'.$last.'" is not a number of a paper. Write it as it is printed, for example INV-'.now()->year.'-00057.');
        }
        [$prefix, $year, $to] = [$parts[1], (int) $parts[2], (int) $parts[3]];
        if ($year > now()->year) {
            throw new DomainException($last.' is from a year that has not begun.');
        }

        return DB::transaction(function () use ($last, $kinds, $prefix, $year, $to): string {
            $row = ['kind' => $kinds[$prefix], 'year' => $year];
            DB::table('shop_document_series')->insertOrIgnore($row + ['last' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $from = (int) DB::table('shop_document_series')->where($row)->lockForUpdate()->value('last');
            if ($to < $from) {
                throw new DomainException($last.' was given already, and so was '.self::written($prefix, $year, $from).'. Numbers never go back.');
            }
            if ($to - $from > self::FURTHEST) {
                throw new DomainException($last.' is more than '.number_format(self::FURTHEST).' numbers after '.self::written($prefix, $year, $from).'. Look at it again; if it is right, go there in several steps.');
            }
            if ($to > $from) {
                DB::table('shop_document_series')->where($row)->update(['last' => $to, 'updated_at' => now()]);
                $this->audit->record('shop.numbers_moved', null, ['from' => self::written($prefix, $year, $from), 'to' => $last]);
            }

            return self::written($prefix, $year, $to + 1);
        }, 3);
    }
}
