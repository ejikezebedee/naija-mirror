<?php

namespace App\Services\Shop\Returns;

use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopReturn;
use App\Models\ShopReturnItem;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Refunds;

/**
 * What a return is worth, in minor units of the currency that was paid. The discount and the points that paid a part are shared by
 * all pieces of the order in proportion to their price; counted from the first return to the last, the parts add up to exactly what was paid.
 */
final readonly class Worth
{
    private function __construct(
        /** The order that was paid. For a replacement that comes back, the one it replaced. */
        public ShopOrder $order,
        public ?PaymentAttempt $payment,
        /** The price of the pieces, and what discount and points took off it. */
        public int $value, public int $off,
        /** Delivery and gift wrapping, when nothing of the order is left with the buyer less what of it went back already; otherwise 0. */
        public int $extras,
        /** What can still be given back at all, and what was given back or promised before. */
        public int $left, public int $given,
        /** Of that, what went back for the same pieces before: before they withdrew, or in a request that was refused or taken back since. */
        public int $earlier,
        /** @var array<int, int> how much of it is from which other request, by its id */
        public array $from,
        /** Whether one of these refunds is not finished. */
        public bool $pending,
    ) {}

    public static function of(ShopReturn $return, bool $lock = false): self
    {
        $value = 0;
        $order = $return->order;
        $orders = [$order->id];
        $lines = $from = [];
        foreach ($return->items()->with('line')->get() as $item) {
            /** @var ShopReturnItem $item */
            [$line, $replaced] = self::paidLine($item->line);
            $worth = $line->unit_minor * $item->counts();
            $lines[$item->order_item_id] = $worth;
            foreach ($replaced as $id) {
                $from[$id] = ($from[$id] ?? 0) + $worth;
            }
            $orders[] = $line->order_id;
            $value += $worth;
            $order = $line->order_id === $order->id ? $order : ShopOrder::query()->findOrFail($line->order_id);
        }
        $before = ShopReturn::query()->where('money_order_id', $order->id)->whereNotNull('refund_key')->whereKeyNot($return->id)->when($lock, fn ($q) => $q->lockForUpdate())->get()->reject(fn (ShopReturn $r) => $r->refundFailed());
        $sum = (int) $before->sum('value_minor');
        $off = (int) $order->discount_minor + (int) $order->points_minor;
        $share = fn (int $of): int => $order->items_minor > 0 ? intdiv(min($of, $order->items_minor) * $off, $order->items_minor) : 0;
        $payment = Attempts::ready() ? app(Attempts::class)->of($order)->firstWhere('state', PaymentAttempt::PAID) : null;
        $left = $order->isPaid() ? ($payment === null ? $order->amount_minor : $payment->load('refunds')->left()) : 0;
        // Money that went back before a withdrawal, in this request and in others about the same pieces that do not count any more.
        $first = ShopReturn::query()->with('items')->whereNotNull('earlier_refunds')->where(fn ($q) => $q->whereIn('order_id', $orders)->orWhereIn('id', array_keys($from)))->when($lock, fn ($q) => $q->lockForUpdate())->get()->filter(fn (ShopReturn $r) => $r->earlierRefunds() !== []);
        $others = $first->filter(fn (ShopReturn $r) => ! $r->is($return) && (isset($from[$r->id]) || (in_array($r->status, [ShopReturn::REFUSED, ShopReturn::CANCELLED], true) && $r->items->whereIn('order_item_id', array_keys($lines))->isNotEmpty())));
        $pending = $first->filter(fn (ShopReturn $r) => $r->is($return) || $others->contains($r))->contains(fn (ShopReturn $r) => $r->earlierPending());
        $pieces = $value - ($share($sum + $value) - $share($sum));
        // Each of them counts once: what an earlier refund was made smaller by is used up.
        $open = max(0, $pieces - $return->earlier());
        $less = [];
        foreach ($others->sortBy('id') as $other) {
            $unused = $other->earlier() - (int) $before->sum(fn (ShopReturn $r) => $r->earlier_from[$other->id] ?? 0);
            $same = $from[$other->id] ?? (int) $other->items->sum(fn (ShopReturnItem $i) => $lines[$i->order_item_id] ?? 0);
            if (($take = min($unused, $same, $open)) > 0) {
                $less[$other->id] = $take;
                $open -= $take;
            }
        }
        $extras = $sum + $value >= $order->items_minor ? max(0, $order->delivery_minor + (int) $order->wrap_minor - (int) $before->sum('extras_minor') - (int) $first->sum(fn (ShopReturn $r) => $r->earlierExtras())) : 0;

        return new self($order, $payment, $value, $share($sum + $value) - $share($sum), $extras, $left, max(0, ($payment->amount_minor ?? $order->amount_minor) - $left), $pieces - $open, $less, $pending);
    }

    /** What a finished return with a refund did not give back for its pieces. A cent for a piece is only the discount, shared by all. */
    public static function open(ShopReturn $return): int
    {
        $worth = self::of($return);

        $open = min($worth->left, $worth->pieces() - $worth->earlier - ((int) $return->refund_minor - (int) $return->extras_minor));

        return $open > (int) $return->items()->sum('quantity') ? $open : 0;
    }

    /** For the pieces alone. */
    public function pieces(): int
    {
        return $this->value - $this->off;
    }

    public function suggested(bool $extras): int
    {
        return min($this->left, max(0, $this->pieces() - $this->earlier) + ($extras ? $this->extras : 0));
    }

    /**
     * The line somebody paid for: a replacement cost nothing, so it is worth what it replaced.
     *
     * @return array{0: ShopOrderItem, 1: list<int>} and the returns it was replaced in
     */
    private static function paidLine(ShopOrderItem $line): array
    {
        $returns = [];
        while (($from = ShopReturnItem::query()->with('line')->where('new_item_id', $line->id)->first()) !== null) {
            $line = $from->line;
            $returns[] = $from->return_id;
        }

        return [$line, $returns];
    }
}
