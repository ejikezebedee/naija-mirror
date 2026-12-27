<?php

namespace App\Services\Shop\Rules;

use App\Models\Product;
use App\Models\ProductionJob;
use App\Models\ShopCompany;
use App\Models\ShopOrder;
use App\Models\ShopQuote;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\ShopRule;
use App\Models\ShopTicket;
use App\Models\SupplierOrder;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Finance\Margins;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\ShopFigures;
use App\Services\Shop\Stock;
use App\Services\Shop\StockAlerts;
use App\Services\Shop\Suppliers\Supply;
use App\Services\Shop\Wholesale\Companies;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Looks for what a rule waits for. It only reads: a problem here can never stop an order or a payment. */
final class Watch
{
    /** The figures come at this hour (UTC). */
    private const HOUR = 7;

    public function __construct(private readonly ShopFigures $figures, private readonly StockAlerts $alerts, private readonly Margins $margins) {}

    /** @return list<Found>|null null when it is not looked at this time */
    public function find(ShopRule $rule, Carbon $since, bool $trial = false): ?array
    {
        return match ($rule->event) {
            RuleEvent::Paid => $this->paid($rule, $since),
            RuleEvent::NotSent => $this->notSent(max(1, (int) ($rule->options['days'] ?? 1)), $since),
            RuleEvent::Refunded => $this->refunded($since),
            RuleEvent::ReturnAsked => $this->returns($since),
            RuleEvent::MessageWaits => $this->messages(max(1, (int) ($rule->options['hours'] ?? 1)), $since),
            RuleEvent::Low => $this->low(),
            RuleEvent::SoldOut => $this->soldOut(),
            // It adds up a year of sales, so once an hour is enough.
            RuleEvent::Margin => $trial || Cache::add('shop-rules:margin:'.$rule->id, 1, 3500) ? $this->margins() : null,
            RuleEvent::SupplierLate => $this->suppliers(),
            RuleEvent::CompanyAsks => $this->companies($since),
            RuleEvent::WorkLate => $this->work(),
            RuleEvent::Daily, RuleEvent::Weekly, RuleEvent::Monthly => $this->figures($rule->event, $since),
        };
    }

    /**
     * Paid, not refunded, and no new pieces for a return: nobody ordered those.
     *
     * @param  callable(Builder<ShopOrder>): mixed  $which
     * @return Collection<int, ShopOrder>
     */
    private function orders(callable $which): Collection
    {
        $orders = ShopOrder::query()->where('provider', '!=', 'practice')->where('status', ShopOrder::PAID)->orderByDesc('id')->limit(1000);
        if (Returns::ready()) {
            $orders->whereNotIn('id', DB::table('shop_returns')->whereNotNull('new_order_id')->select('new_order_id'));
        }
        $which($orders);

        return $orders->get();
    }

    /** @return list<Found> */
    private function paid(ShopRule $rule, Carbon $since): array
    {
        $want = $rule->options;
        $orders = $this->orders(function (Builder $q) use ($want, $since): void {
            $q->where('paid_at', '>=', $since);
            if (isset($want['currency'], $want['least'])) {
                $q->where('currency', $want['currency'])->where('amount_minor', '>=', $want['least']);
            }
            if (isset($want['product'])) {
                $q->whereHas('items', fn ($i) => $i->where('product_id', $want['product']));
            }
            if ($want['first'] ?? false) {
                $q->whereNotExists(fn ($e) => $e->from('shop_orders as e')->whereColumn('e.email_hash', 'shop_orders.email_hash')->whereColumn('e.id', '<', 'shop_orders.id')->where('e.status', '!=', ShopOrder::PENDING));
            }
        });

        return $this->list($orders, fn (ShopOrder $o) => new Found('order:'.$o->id, 'Order '.$o->number().' is paid', route('admin.shop.order', $o), $o->id));
    }

    /** @return list<Found> */
    private function notSent(int $days, Carbon $since): array
    {
        $orders = $this->orders(fn (Builder $q) => $q->where('needs_delivery', true)->whereNull('sent_at')->when(OrderDesk::isOn(), fn (Builder $q) => $q->whereNull('held_at'))->where('paid_at', '<', now()->subDays($days))->where('paid_at', '>=', $since->copy()->subDays($days)));

        return $this->list($orders, fn (ShopOrder $o) => new Found('order:'.$o->id, 'Order '.$o->number().' was paid on '.$o->paid_at?->format('j F Y').' and is not sent', route('admin.shop.order', $o), $o->id));
    }

    /** @return list<Found> */
    private function refunded(Carbon $since): array
    {
        $refunds = Attempts::ready() ? ShopRefund::query()->with('order')->where('state', ShopRefund::DONE)->where('done_at', '>=', $since)->whereHas('order', fn ($q) => $q->where('provider', '!=', 'practice'))->orderByDesc('id')->limit(1000)->get() : [];

        return $this->list($refunds, fn (ShopRefund $r) => new Found('refund:'.$r->id, Money::label($r->amount_minor, $r->currency).' was given back for order '.$r->order->number(), route('admin.shop.order', $r->order), $r->order_id));
    }

    /** @return list<Found> */
    private function returns(Carbon $since): array
    {
        $returns = Returns::ready() ? ShopReturn::query()->with('order')->where('created_at', '>=', $since)->orderByDesc('id')->limit(1000)->get() : [];

        return $this->list($returns, fn (ShopReturn $r) => new Found('return:'.$r->id, $r->title().' for order '.$r->order->number().' waits for you', route('admin.shop.returns.show', $r), $r->order_id));
    }

    /** @return list<Found> */
    private function messages(int $hours, Carbon $since): array
    {
        $tickets = Tickets::ready() ? ShopTicket::query()->whereIn('status', [ShopTicket::NEW, ShopTicket::OPEN])->where('last_message_at', '<', now()->subHours($hours))->where('last_message_at', '>=', $since->copy()->subHours($hours))->orderByDesc('id')->limit(1000)->get() : [];

        // Each new message of the buyer waits anew.
        return $this->list($tickets, fn (ShopTicket $t) => new Found('message:'.$t->id.':'.$t->last_message_at->getTimestamp(), 'Message '.$t->number.' waits for an answer since '.$t->last_message_at->format('j F Y, H:i').' UTC', route('admin.shop.tickets.show', $t)));
    }

    /** @return list<Found> */
    private function low(): array
    {
        return $this->list(Stock::hasBook() ? $this->alerts->low() : [], fn (array $l) => new Found('low:'.$l['product']->id.':'.$l['option'], self::piece($l['product'], $l['option']).': '.($l['left'] === 0 ? 'none left' : $l['left'].' left'), route('admin.shop.stock.product', $l['product'])));
    }

    /** @return list<Found> */
    private function soldOut(): array
    {
        $out = [];
        $products = Product::query()->where('published', true)->whereNull('buy_url')->orderBy('id')->get();
        Stock::knowOwed($products);
        foreach ($products as $product) {
            foreach (array_keys($product->options ?: ['' => 0]) as $size) {
                if ($product->leftOf((string) $size) === 0) {
                    $out[] = new Found('out:'.$product->id.':'.$size, self::piece($product, (string) $size).' is sold out', route('admin.shop.edit', $product));
                }
            }
        }

        return $out;
    }

    private static function piece(Product $product, string $size): string
    {
        return $product->name.($size === '' ? '' : ', '.$size);
    }

    /** @return list<Found> */
    private function margins(): array
    {
        $found = [];
        foreach ($this->margins->warnings() as $id => $warning) {
            $found[] = new Found('margin:'.$id, $warning['name'].' earns too little', route('admin.shop.edit', $id));
        }

        return $found;
    }

    /** @return list<Found> */
    private function suppliers(): array
    {
        if (! Supply::isOn()) {
            return [];
        }

        return [...$this->list(SupplierOrder::query()->late()->with('supplier')->get(), fn (SupplierOrder $o) => new Found('supply:'.$o->id, $o->number().' from '.$o->supplier->name.' is late. It was expected on '.$o->expected_on?->format('j F Y'), route('admin.shop.supplier-orders.show', $o))),
            ...$this->list(ProductionJob::query()->late()->get(), fn (ProductionJob $j) => new Found('job:'.$j->id, $j->number().', '.$j->label().', is late. It had to be ready on '.$j->due_on?->format('j F Y'), route('admin.shop.production.show', $j)))];
    }

    /** @return list<Found> */
    private function companies(Carbon $since): array
    {
        if (! Companies::ready()) {
            return [];
        }

        return [...$this->list(ShopCompany::query()->where('status', ShopCompany::ASKED)->where('created_at', '>=', $since)->orderByDesc('id')->limit(1000)->get(), fn (ShopCompany $c) => new Found('company:'.$c->id, $c->name.' asks to buy as a company', route('admin.shop.company', $c))),
            ...$this->list(ShopQuote::query()->with('company')->where('status', ShopQuote::ASKED)->where('created_at', '>=', $since)->orderByDesc('id')->limit(1000)->get(), fn (ShopQuote $q) => new Found('quote:'.$q->id, $q->company->name.' asks for a price: '.$q->number(), route('admin.shop.quote', $q)))];
    }

    /** @return list<Found> */
    private function work(): array
    {
        // The rules are looked at right now, so they run.
        return $this->list(array_filter(Tasks::all(), fn (array $t) => $t['still'] && $t['command'] !== 'shop:rules'), fn (array $t) => new Found('work:'.$t['command'], 'Regular work stands still: '.$t['label'], route('admin.shop.work')));
    }

    /** @return list<Found> the last day, week or month that is over, once its hour has come */
    private function figures(RuleEvent $event, Carbon $since): array
    {
        $now = now('UTC')->subHours(self::HOUR);
        $end = match ($event) {
            RuleEvent::Weekly => $now->copy()->startOfWeek(Carbon::MONDAY), RuleEvent::Monthly => $now->copy()->startOfMonth(), default => $now->copy()->startOfDay()
        };
        if ($end->copy()->addHours(self::HOUR)->lt($since)) {
            return [];
        }
        $start = match ($event) {
            RuleEvent::Weekly => $end->copy()->subWeek(), RuleEvent::Monthly => $end->copy()->subMonthNoOverflow(), default => $end->copy()->subDay()
        };
        $before = match ($event) {
            RuleEvent::Weekly => $start->copy()->subWeek(), RuleEvent::Monthly => $start->copy()->subMonthNoOverflow(), default => $start->copy()->subDay()
        };
        $last = $end->copy()->subDay();
        $title = $event === RuleEvent::Daily ? 'Shop figures of '.$last->format('j F Y') : 'Shop figures from '.$start->format('j F').' to '.$last->format('j F Y');

        return [new Found($event->value.':'.$start->toDateString(), $title, route('admin.shop.figures'), null, $this->report($start, $last, $before))];
    }

    private function report(Carbon $from, Carbon $to, Carbon $before): string
    {
        $now = $this->figures->totals($from, $to);
        $then = $this->figures->totals($before, $from->copy()->subDay());
        $todo = $this->figures->todo();
        $money = fn (array $sums): string => $sums === [] ? '0' : implode(' + ', array_map(fn (int $minor, string $code) => ($minor < 0 ? '-' : '').Money::label(abs($minor), $code), $sums, array_keys($sums)));

        return implode("\n", ['Orders: '.$now['orders'].' (the time before: '.$then['orders'].')',
            'Sales: '.$money($now['sales']).' (the time before: '.$money($then['sales']).')',
            'Refunds: '.$money($now['refunds']).' (the time before: '.$money($then['refunds']).')',
            'Sales minus refunds: '.$money($now['net']),
            '', 'Now:', 'Parcels to send: '.$todo['toSend'].($todo['late'] ? ', '.$todo['late'].' of them waiting longer than '.ShopFigures::LATE_DAYS.' days' : ''),
            'Running low: '.count($todo['low'])]);
    }

    /**
     * @template T
     *
     * @param  iterable<array-key, T>  $things
     * @param  callable(T): Found  $as
     * @return list<Found>
     */
    private function list(iterable $things, callable $as): array
    {
        $list = [];
        foreach ($things as $thing) {
            $list[] = $as($thing);
        }

        return $list;
    }
}
