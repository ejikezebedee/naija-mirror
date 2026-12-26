<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\ShopReturnItem;
use App\Models\User;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Returns\Worth;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Stock;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/**
 * One or two buyers, their parcels, returns, new pieces and refunds, step by step in any order: usual pieces, a size that is scarce,
 * and pieces with the buyer's own design. A simple count knows where every piece really is. After every step the stock, what is kept,
 * owed and with the buyer, and the damaged ones have to fit; at the end every return is finished, the buyer has what was not
 * paid back, and the money fits. The same numbers give the same steps. More of them: SHOP_RUNS=2000 SHOP_FROM=1000.
 * SIMULATION: no real money.
 */
class ShopReturnsAnyOrderTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    private const STEPS = ['send', 'send', 'send', 'pack', 'leave', 'unpack', 'parcel', 'parcel', 'parcel', 'parcel', 'ask', 'ask', 'ask', 'accept', 'accept', 'look', 'look', 'money', 'money', 'part', 'close', 'withdraw', 'no', 'refuse', 'object', 'replace', 'replace', 'cancel', 'arrive', 'whole', 'sendmoney', 'sendmoney', 'ends', 'ends', 'late'];

    /** For every third life: refunds that wait, go with less or not at all, while parcels get lost and turn up. */
    private const MONEY = ['send', 'send', 'send', 'parcel', 'parcel', 'parcel', 'ask', 'ask', 'ask', 'accept', 'accept', 'accept', 'look', 'look', 'look', 'money', 'money', 'money', 'part', 'sendmoney', 'sendmoney', 'sendmoney', 'ends', 'ends', 'close', 'withdraw', 'late', 'no'];

    private Product $shirt;

    private User $office;

    /** @var array<string, int> by size: here and in order, with those that wait for a buyer */
    private array $good;

    /** @var array<string, int> by size: damaged ones that are here */
    private array $damaged;

    /**
     * By order line. wait: good ones here for this buyer; aside: here, came back, not for sale, may be sent again; owed: not there when
     * the buyer paid; buyer: with the buyer. early: of those, the ones a refund put into the stock already. root: the order that was paid.
     *
     * @var array<int, array{order: int, root: int, size: string, all: int, own: bool, wait: int, aside: int, owed: int, buyer: int, early: int, gone?: true}>
     */
    private array $pieces;

    /** @var array<int, int> by line of a return: how many arrived */
    private array $here;

    /** @var array<int, array{all: int, off: int}> by order that was paid */
    private array $roots;

    /** @var array<int, true> returns that got less than was suggested */
    private array $partial;

    /** @var array<int, int> by order that was paid: money above the calculation, that somebody typed or that had gone although it seemed to have failed */
    private array $late;

    /** @var list<string> */
    private array $log;

    /** @var list<string> */
    private array $wrong;

    public function test_no_piece_and_no_money_is_ever_counted_twice(): void
    {
        Mail::fake();
        Storage::fake('local');
        $this->rules();
        $this->office = $this->staff(Role::Owner);
        $this->shirt = $this->shirt(['options' => ['M' => 100000, 'L' => 0, 'XL' => 100000]]);
        [$from, $runs] = [(int) getenv('SHOP_FROM'), (int) getenv('SHOP_RUNS') ?: 100];
        $found = [];
        $ended = 0;
        foreach (range($from + 1, $from + $runs) as $seed) {
            mt_srand($seed);
            Mail::fake();
            $this->wrong = [];
            $ended += $this->life($seed) ? 1 : 0;
            foreach ($this->wrong as $what) {
                $found[] = "$seed: $what || ".implode('; ', $this->log);
            }
            if ($this->wrong !== []) {
                // The next ones start without what this one left behind.
                ShopOrder::query()->whereIn('id', $this->orders())->update(['status' => ShopOrder::REFUNDED]);
            }
        }
        usort($found, fn (string $a, string $b) => strlen($a) <=> strlen($b));
        $this->assertSame([], array_slice($found, 0, 6), count($found).' are wrong');
        $this->assertSame($runs, $ended);
    }

    private function add(ShopOrder $order, int $root): void
    {
        foreach ($order->refresh()->items()->whereNotNull('option')->get() as $line) {
            $owed = $line->owed;
            $this->pieces[$line->id] = ['order' => $order->id, 'root' => $root, 'size' => $line->option, 'all' => $line->quantity, 'own' => $line->artwork_id !== null, 'wait' => $line->quantity - $owed, 'aside' => 0, 'owed' => $owed, 'buyer' => 0, 'early' => 0];
        }
    }

    private function life(int $seed): bool
    {
        $this->pieces = $this->here = $this->roots = $this->log = $this->partial = $this->late = [];
        Setting::put('shop.switch.refunds', $seed % 3 === 0);
        $this->setStock('L', mt_rand(0, 4));
        $this->good = ['M' => $this->left($this->shirt, 'M'), 'L' => $this->left($this->shirt, 'L'), 'XL' => $this->left($this->shirt, 'XL')];
        $this->damaged = ProductVariant::query()->where('product_id', $this->shirt->id)->pluck('damaged', 'option')->map(fn ($n) => (int) $n)->all();
        foreach (range(1, mt_rand(1, 2)) as $n) {
            $sizes = ['M' => mt_rand(1, 2), 'L' => mt_rand(1, 3)] + (mt_rand(0, 2) === 0 ? ['XL' => mt_rand(1, 2)] : []);
            $all = array_sum($sizes);
            $off = mt_rand(0, 2) * 75;
            $order = $this->bought($this->shirt, $sizes, ['email' => "b$n@example.com", 'items_minor' => 1000 * $all, 'discount_minor' => $off, 'amount_minor' => 1000 * $all + 500 - $off]);
            if (isset($sizes['XL'])) {
                $this->withOwnDesign($order->items()->where('option', 'XL'));
            }
            $this->add($order, $order->id);
            $this->roots[$order->id] = ['all' => $all, 'off' => $off];
            $this->log[] = "order {$order->id}: ".json_encode($sizes)." off $off, L owed ".$order->items()->where('option', 'L')->sum('owed');
        }
        $this->check();
        for ($n = $seed % 3 === 0 ? mt_rand(50, 90) : mt_rand(15, 60); $n > 0 && $this->wrong === []; $n--) {
            $steps = $seed % 3 === 0 ? self::MONEY : self::STEPS;
            $this->one($step = $steps[mt_rand(0, count($steps) - 1)]);
            $this->check();
            if ($step === 'money' && $seed % 3 === 0 && mt_rand(0, 2) > 0) {
                $this->one('sendmoney');
            }
        }
        for ($n = 0; $n < 80 && $this->wrong === []; $n++) {
            $open = ShopReturn::query()->whereIn('order_id', $this->orders())->waiting()->first();
            if ($open === null) {
                // A refund that did not go makes its return wait again.
                if (! $this->ends()) {
                    break;
                }
                $this->check();

                continue;
            }
            $before = $open->status;
            $this->unpackAll($open->order);
            $this->finish($open);
            $this->ends();
            $this->check();
            if ($this->wrong === [] && $n > 70) {
                $this->wrong[] = "stuck: return {$open->id} is {$open->refresh()->status}, order ".$open->order->status;
            }
        }
        if ($this->wrong !== []) {
            return false;
        }
        if (ShopReturn::query()->whereIn('order_id', $this->orders())->waiting()->exists()) {
            $this->wrong[] = 'END a return still waits';

            return false;
        }
        for ($n = mt_rand(0, 1) * 3; $n > 0; $n--) {
            $this->one('late');
            $this->check();
        }
        if ($this->wrong !== []) {
            return false;
        }
        $this->one('arrive');
        foreach (ShopOrder::query()->whereIn('id', $this->orders())->get() as $order) {
            if ($order->isPaid()) {
                $this->unpackAll($order);
                $this->send($order, Parcels::left($order), true);
            }
        }
        $this->check();
        $this->end();

        return $this->wrong === [];
    }

    private function orders(): array
    {
        return array_values(array_unique(array_column($this->pieces, 'order')));
    }

    private function wait(string $size): int
    {
        return array_sum(array_map(fn ($p) => $p['size'] === $size ? $p['wait'] : 0, $this->pieces));
    }

    private function check(): void
    {
        $open = [];
        foreach ($this->orders() as $id) {
            $order = ShopOrder::query()->findOrFail($id);
            $left = Parcels::left($order);
            foreach ($order->shipments()->with('items')->where('status', Shipment::PACKING)->get() as $packed) {
                foreach ($packed->items as $i) {
                    $left[$i->order_item_id] = ($left[$i->order_item_id] ?? 0) + $i->quantity;
                }
            }
            $open = $left + $open;
            foreach ($order->items()->get() as $line) {
                if (! isset($this->pieces[$line->id])) {
                    continue;
                }
                $p = &$this->pieces[$line->id];
                $extra = $line->stopped > 0 && ! isset($p['gone']) ? max(0, $p['wait'] + $p['aside'] + $p['owed'] - ($left[$line->id] ?? 0)) : 0;
                foreach (['aside', 'owed', 'wait'] as $which) {
                    $give = min($extra, $p[$which]);
                    $p[$which] -= $give;
                    $extra -= $give;
                    $this->good[$p['size']] -= $which === 'wait' && $p['own'] ? $give : 0;
                }
                if ($order->isPaid() && $line->owed !== $p['owed']) {
                    $this->wrong[] = "{$p['size']}: owed says {$line->owed}, right is {$p['owed']}";
                }
                if ($p['buyer'] < 0) {
                    $this->wrong[] = "{$p['size']}: more came back than the buyer had";
                }
                $stopped = (int) ShopReturnItem::query()->where('order_item_id', $line->id)->sum('stopped');
                if ($stopped !== $line->stopped) {
                    $this->wrong[] = "line stopped {$line->stopped}, its returns say $stopped";
                }
                $held = Parcels::held($order)[$line->id] ?? 0;
                if ($held !== $p['buyer']) {
                    $this->wrong[] = "held says $held, the buyer has {$p['buyer']}";
                }
                unset($p);
            }
        }
        $waiting = Stock::waiting([$this->shirt->id])[$this->shirt->id] ?? [];
        foreach ($this->good as $size => $good) {
            // What lies here for buyers, as somebody who counts the shelf has to know it.
            $lies = 0;
            foreach ($this->pieces as $line => $p) {
                if ($p['size'] === $size && ($order = ShopOrder::query()->findOrFail($p['order']))->isPaid()) {
                    // Once all of it had left, only what has to go again is for this buyer.
                    $lies += min($p['wait'] + $p['aside'], $order->sent_at === null ? PHP_INT_MAX : $open[$line] ?? 0);
                }
            }
            if (($waiting[$size] ?? 0) !== $lies) {
                $this->wrong[] = "$size: ".($waiting[$size] ?? 0)." are said to wait on the shelf, right is $lies";
            }
            $now = $this->left($this->shirt, $size);
            $right = $good - $this->wait($size) + array_sum(array_map(fn ($p) => $p['size'] === $size ? $p['early'] : 0, $this->pieces));
            if ($now !== $right) {
                $this->wrong[] = "$size: the stock says $now, and $right are here for others";
            }
            $d = (int) ProductVariant::query()->where('product_id', $this->shirt->id)->where('option', $size)->value('damaged');
            if ($d !== ($this->damaged[$size] ?? 0)) {
                $this->wrong[] = "$size: damaged says $d, right is ".($this->damaged[$size] ?? 0);
            }
        }
    }

    private function family(int $line): array
    {
        $all = [$line];
        for ($i = 0; $i < count($all); $i++) {
            foreach (ShopReturnItem::query()->where('order_item_id', $all[$i])->whereNotNull('new_item_id')->pluck('new_item_id') as $n) {
                $all[] = $n;
            }
        }

        return $all;
    }

    private function end(): void
    {
        foreach ($this->pieces as $line => $p) {
            $order = ShopOrder::query()->findOrFail($p['order']);
            if (! $order->isPaid()) {
                continue;
            }
            $has = $p['buyer'] + (Parcels::left($order)[$line] ?? 0);
            $right = $p['all'];
            $kept = 0;
            foreach (ShopReturnItem::query()->where('order_item_id', $line)->get() as $i) {
                $r = ShopReturn::query()->findOrFail($i->return_id);
                if ($r->status !== ShopReturn::DONE) {
                    continue;
                }
                if ($r->refund_key === null && $r->new_order_id === null && $r->earlierRefunds() !== []) {
                    $this->wrong[] = "END r{$r->id} is closed and does not know the refund that paid it";
                }
                $settled = $r->refund_key !== null || $r->new_order_id !== null;
                $here = $this->here[$i->id] ?? 0;
                // When all money of the first order is back, a piece that is not sent any more is not owed either.
                $over = ShopOrder::query()->findOrFail($p['root'])->isPaid() ? 0 : (int) $i->stopped;
                // Paid, looked at, and still with the buyer: only when it turned up after the money went, and then that is written down.
                if ($r->refund_key !== null && ! $r->refundFailed() && $r->inspected_at !== null && ($with = $i->quantity - $i->stopped - $here - $i->missing) !== (int) $i->found) {
                    $this->wrong[] = "END r{$r->id}: $with paid pieces are with the buyer, {$i->found} written down";
                }
                $right -= $settled ? $i->counts() : $here + $over;
                $kept += $settled ? $i->quantity - $i->stopped - $here - $i->missing : 0;
            }
            if ($has !== $right + $kept) {
                $this->wrong[] = "END {$p['size']} order {$p['order']}: the buyer has $has, right is ".($right + $kept);
            }
        }
        foreach ($this->roots as $root => ['all' => $all, 'off' => $off]) {
            $order = ShopOrder::query()->findOrFail($root);
            $family = array_keys(array_filter($this->pieces, fn ($p) => $p['root'] === $root));
            $returns = ShopReturn::query()->with('items')->whereIn('order_id', array_unique(array_map(fn ($l) => $this->pieces[$l]['order'], $family)))->get();
            $given = (int) ShopRefund::query()->where('order_id', $root)->whereIn('state', ShopRefund::COUNTING)->sum('amount_minor');
            if ($given > $order->amount_minor) {
                $this->wrong[] = "END given $given of {$order->amount_minor}";
            }
            if (! $order->isPaid()) {
                continue;
            }
            $paid = $returns->filter(fn ($r) => $r->status === ShopReturn::DONE && $r->refund_key !== null);
            $pieces = (int) $paid->sum(fn ($r) => $r->items->sum(fn ($i) => $i->counts()));
            $extras = (int) $paid->sum('extras_minor') + (int) $returns->sum(fn ($r) => $r->earlierExtras());
            $worth = $pieces * 1000 - intdiv($pieces * $off, $all) + $extras;
            $over = $this->late[$root] ?? 0;
            foreach ($returns as $d) {
                if ($d->earlierRefunds() === [] || $paid->contains($d)) {
                    continue;
                }
                // After new pieces it is about those; another piece of the same line is not one of them.
                $lines = $d->items->flatMap(fn ($i) => $d->new_order_id === null ? $this->family($i->order_item_id) : array_slice($this->family($i->order_item_id), 1))->all();
                $covered = (int) $paid->sum(fn ($r) => $r->items->whereIn('order_item_id', $lines)->sum(fn ($i) => $i->counts()));
                $over += max(0, $d->earlier() - $covered * 970);
            }
            $parts = $paid->contains(fn ($r) => isset($this->partial[$r->id]));
            if ($given > $worth + $over + $pieces) {
                $this->wrong[] = "END MONEY too much: $given for $pieces pieces worth $worth, may be over by $over";
            }
            if (! $parts && $given < $worth - $pieces) {
                $this->wrong[] = "END MONEY too little: $given for $pieces pieces worth $worth";
            }
        }
    }

    private function one(string $step): void
    {
        $ids = $this->orders();
        $order = ShopOrder::query()->findOrFail($ids[mt_rand(0, count($ids) - 1)]);
        $returns = app(Returns::class);
        $open = $order->returns()->with('items')->where(fn ($q) => $q->waiting())->get();
        $return = $open->isEmpty() ? null : $open[mt_rand(0, $open->count() - 1)];
        $form = (string) Str::uuid();
        if ($step === 'arrive') {
            $this->setStock('L', $this->left($this->shirt, 'L') + 20);
            $this->good['L'] += 20;
            $this->log[] = '20 L arrive';
        } elseif (in_array($step, ['send', 'pack'], true)) {
            ! $order->isPaid() ?: $this->send($order, array_map(fn (int $many) => mt_rand(0, $many), Parcels::left($order)), $step === 'send');
        } elseif (in_array($step, ['leave', 'unpack'], true)) {
            $parcel = $order->shipments()->with('items')->where('status', Shipment::PACKING)->first();
            $parcel === null ?: $this->packed($order, $parcel, $step === 'leave');
        } elseif ($step === 'parcel') {
            $this->parcel($order);
        } elseif ($step === 'whole') {
            mt_rand(0, 5) === 0 && $this->whole($order);
        } elseif ($step === 'ask') {
            if ($order->isPaid() && ($some = array_filter(array_map(fn (int $many) => mt_rand(0, $many), Returns::left($order)))) !== []) {
                $why = ['faulty', 'mind', 'missing'][mt_rand(0, 2)];
                $this->try("o{$order->id} ask ".$this->say($some)." $why", fn () => $returns->ask($order, $some, [], ['reason' => $why, 'wish' => 'money'], [], $form)->exists);
            }
        } elseif ($step === 'withdraw') {
            mt_rand(0, 1) && $order->isPaid() && isset($this->roots[$order->id]) && $this->try("o{$order->id} withdraw", fn () => $returns->withdraw($order->number(), $order->email, $form) !== null);
        } elseif ($step === 'no') {
            $this->no();
        } elseif ($step === 'sendmoney') {
            $refund = $this->refund([ShopRefund::ASKED]);
            $refund?->update(['state' => ShopRefund::SENT, 'problem' => 'unknown', 'sent_at' => now()]);
            $refund === null ?: $this->log[] = "refund {$refund->id} is sent, nobody knows how it went";
        } elseif ($step === 'ends') {
            $this->ends();
        } elseif ($step === 'late') {
            $refund = ShopRefund::query()->whereIn('order_id', array_keys($this->roots))->where('state', ShopRefund::FAILED)->first();
            // It did go after all, if the payment has room for it.
            if ($refund !== null && $refund->attempt->load('refunds')->left() >= $refund->amount_minor) {
                (fn () => $this->done($refund))->call(app(Refunds::class));
                // Too much is right only when somebody gave other money for the same return before anybody could know.
                $its = ShopReturn::ofRefund($refund);
                if ($its === null) {
                    $this->wrong[] = "refund {$refund->id} went after all, and no return knows it";
                }
                $other = ($its?->refund_key !== null && $its->refund_key !== $refund->uuid && ! $its->refundFailed()) || collect($its?->earlierRefunds())->contains(fn (array $one) => $one['key'] !== $refund->uuid);
                $this->late[$refund->order_id] = ($this->late[$refund->order_id] ?? 0) + ($other ? $refund->amount_minor : 0);
                $this->log[] = "refund {$refund->id} had gone after all";
            }
        } elseif ($step === 'object') {
            ($refused = $order->returns()->where('status', ShopReturn::REFUSED)->first()) === null ?: $this->try("r{$refused->id} object", fn () => $returns->object($refused, 'Example'));
        } elseif ($return !== null) {
            match ($step) {
                'accept' => $this->accept($return, (bool) mt_rand(0, 1)),
                'look' => $this->look($return),
                'money' => $this->money($return, null),
                'part' => $this->money($return, mt_rand(1, 4) * 150),
                'close' => $this->try("r{$return->id} close", fn () => $returns->close($return, 'Example', $this->office)),
                'cancel' => $this->try("r{$return->id} take back", fn () => $returns->cancel($return)),
                'refuse' => $this->refuse($return),
                'replace' => $this->replace($return),
                default => null,
            };
        }
        $this->travel(1)->minutes();
    }

    private function money(ShopReturn $return, ?int $amount): bool
    {
        $extras = (bool) mt_rand(0, 3) === false;
        $worth = Worth::of($return);
        $ok = $this->try("r{$return->id} money ".($amount ?? 'all').($extras ? ' with extras' : ''), fn () => app(Returns::class)->giveBack($return, $amount, $extras, $amount === null ? null : 'Example', $this->office));
        if ($ok) {
            unset($this->partial[$return->id]);
            // Somebody may type more than the calculation, for example when nothing arrived.
            $root = $this->pieces[$return->items()->firstOrFail()->order_item_id]['root'];
            $this->late[$root] = ($this->late[$root] ?? 0) + max(0, ($amount ?? 0) - $worth->suggested($extras));
            if ($amount !== null && $amount < $worth->suggested($extras)) {
                $this->partial[$return->id] = true;
            }
        }

        return $ok;
    }

    private function free(string $size): int
    {
        return max(0, $this->good[$size] - $this->wait($size));
    }

    private function send(ShopOrder $order, array $some, bool $go): void
    {
        $some = array_filter($some, fn (int $many, int $line) => $many > 0 && $this->can($line, $many), ARRAY_FILTER_USE_BOTH);
        if ($some !== [] && $this->try("o{$order->id} ".($go ? 'send ' : 'pack ').$this->say($some), fn () => app(Parcels::class)->pack($order, $some, [], $this->office, $go, (string) Str::uuid()) !== null) && $go) {
            $this->gone($some);
        }
    }

    private function can(int $line, int $many): bool
    {
        $p = $this->pieces[$line];

        return $many <= $p['wait'] + $p['aside'] + $this->free($p['size']);
    }

    private function gone(array $some): void
    {
        foreach ($some as $line => $many) {
            $p = &$this->pieces[$line];
            $wait = min($many, $p['wait']);
            $aside = min($many - $wait, $p['aside']);
            $p['wait'] -= $wait;
            $p['aside'] -= $aside;
            $this->good[$p['size']] -= $many - $aside;
            $p['owed'] = max(0, $p['owed'] - ($many - $wait - $aside));
            $p['buyer'] += $many;
            unset($p);
        }
    }

    private function packed(ShopOrder $order, Shipment $parcel, bool $go): void
    {
        $some = $parcel->items->pluck('quantity', 'order_item_id')->all();
        foreach ($some as $line => $many) {
            if ($go && ! $this->can($line, $many)) {
                return;
            }
        }
        if ($this->try("o{$order->id} parcel {$parcel->number} ".($go ? 'leaves' : 'unpacked'), fn () => app(Parcels::class)->move($parcel, $go ? Shipment::SENT : Shipment::CANCELLED, null, false, [], $this->office) !== null) && $go) {
            $this->gone($some);
        }
    }

    private function unpackAll(ShopOrder $order): void
    {
        foreach ($order->shipments()->with('items')->where('status', Shipment::PACKING)->get() as $parcel) {
            $this->packed($order, $parcel, false);
        }
    }

    private function whole(ShopOrder $order): void
    {
        $payment = PaymentAttempt::query()->where('order_id', $order->id)->first();
        if ($payment === null || ! $order->isPaid()) {
            return;
        }
        $mine = array_filter($this->pieces, fn ($p) => $p['order'] === $order->id);
        $tick = (bool) mt_rand(0, 1);
        $coming = [];
        foreach ($order->returns()->with('items')->whereIn('status', [ShopReturn::APPROVED, ShopReturn::RECEIVED])->where('send_back', true)->get()->flatMap(fn (ShopReturn $r) => $r->items) as $i) {
            $coming[$i->order_item_id] = ($coming[$i->order_item_id] ?? 0) + $i->comesBack();
        }
        if ($this->try("o{$order->id} WHOLE refund".($tick ? ' and into the stock' : ''), fn () => app(Refunds::class)->byHand($order, $payment, null, $this->office, $tick)) && $tick) {
            foreach ($mine as $line => $p) {
                // Nobody else can buy a piece with somebody's own design.
                $this->good[$p['size']] += $p['own'] ? -$p['wait'] : $p['aside'];
                $this->pieces[$line] = ['wait' => 0, 'aside' => 0, 'owed' => 0, 'early' => $p['own'] ? 0 : max(0, $p['buyer'] - ($coming[$line] ?? 0)), 'gone' => true] + $p;
            }
        }
    }

    private function parcel(ShopOrder $order, ?Shipment $found = null): void
    {
        $parcels = $order->shipments()->with('items')->whereNotIn('status', [Shipment::PACKING, Shipment::CANCELLED, Shipment::RETURNED])->get();
        if ($parcels->isEmpty()) {
            return;
        }
        $parcel = $found ?? $parcels[mt_rand(0, $parcels->count() - 1)];
        $to = $found !== null ? Shipment::DELIVERED : Shipment::NEXT[$parcel->status][mt_rand(0, count(Shipment::NEXT[$parcel->status]) - 1)];
        $sell = (bool) mt_rand(0, 1);
        $there = [Shipment::SENT, Shipment::UNDELIVERABLE, Shipment::DELIVERED];
        [$was, $is] = [in_array($parcel->status, $there, true), in_array($to, $there, true)];
        if (! $this->try("o{$order->id} parcel {$parcel->number} (".$this->say($parcel->items->pluck('quantity', 'order_item_id')->all()).") $to".($to === Shipment::RETURNED && $sell ? ' into the stock' : ''), fn () => app(Parcels::class)->move($parcel, $to, null, $sell, [], $this->office) === true)) {
            return;
        }
        foreach ($parcel->items as $item) {
            $p = &$this->pieces[$item->order_item_id];
            $p['buyer'] += ((int) $is - (int) $was) * $item->quantity;
            $p['early'] -= $was && ! $is ? min($item->quantity, $p['early']) : 0;
            if ($to === Shipment::RETURNED) {
                $sell && ! $p['own'] ? $this->good[$p['size']] += $item->quantity : (isset($p['gone']) ? null : $p['aside'] += $item->quantity);
            }
            unset($p);
        }
    }

    private function accept(ShopReturn $return, bool $back): void
    {
        $say = fn (bool $back): bool => $this->try("r{$return->id} accept, ".($back ? 'send it back' : 'keep it'), fn () => app(Returns::class)->approve($return, $back, null, $this->office));
        if (in_array($return->status, [ShopReturn::ASKED, ShopReturn::OBJECTED], true) && ! ($back && $say(true))) {
            $say(false);
        }
    }

    private function look(ShopReturn $return): void
    {
        app(Returns::class)->received($return, $this->office);
        if ($return->refresh()->status !== ShopReturn::RECEIVED) {
            return;
        }
        if ($return->items()->get()->every(fn ($i) => $i->comesBack() === 0)) {
            $this->wrong[] = 'arrived, but nothing to look at';

            return;
        }
        $seen = $here = [];
        foreach ($return->items()->get() as $item) {
            $p = $this->pieces[$item->order_item_id];
            $many = min($item->comesBack(), $p['buyer']);
            $many = mt_rand(0, 4) === 0 ? mt_rand(0, $many) : $many;
            $bad = mt_rand(0, 2) === 0 || $p['own'] ? $many : 0;
            $neither = mt_rand(0, 3) === 0 ? mt_rand(0, $many) : 0;
            $bad = min($bad, $many - $neither);
            $back = $bad > 0 || $p['own'] ? 0 : $many - $neither;
            $seen[$item->id] = ['back' => $back, 'bad' => $bad, 'missing' => $item->comesBack() - $many, 'condition' => 'new'];
            $here[$item->id] = [$item->order_item_id, $many, $bad, $back];
        }
        if ($this->try("r{$return->id} look ".json_encode(array_map(fn (array $s) => [$s['back'], $s['bad'], $s['missing']], array_values($seen))), fn () => app(Returns::class)->inspect($return, $seen, $this->office))) {
            foreach ($here as $id => [$line, $many, $bad, $back]) {
                $this->pieces[$line]['buyer'] -= $many;
                $this->pieces[$line]['early'] -= min($many, $this->pieces[$line]['early']);
                $this->good[$this->pieces[$line]['size']] += $back;
                $this->damaged[$this->pieces[$line]['size']] = ($this->damaged[$this->pieces[$line]['size']] ?? 0) + $bad;
                $this->here[$id] = $many;
            }
        }
    }

    private function refuse(ShopReturn $return): void
    {
        $items = $return->items;
        $looked = $return->inspected_at !== null;
        if ($this->try("r{$return->id} refuse", fn () => app(Returns::class)->refuse($return, 'other', 'Example', $this->office)) && $looked) {
            foreach ($items as $i) {
                $this->pieces[$i->order_item_id]['buyer'] += $this->here[$i->id] ?? 0;
                $this->damaged[$this->pieces[$i->order_item_id]['size']] -= (int) $i->bad;
                unset($this->here[$i->id]);
            }
        }
    }

    private function replace(ShopReturn $return): bool
    {
        if (! $this->try("r{$return->id} new pieces", fn () => app(Returns::class)->replace($return, [], $this->office))) {
            return false;
        }
        $new = $return->refresh()->newOrder;
        $this->add($new, $this->pieces[$return->items->first()->order_item_id]['root']);
        $this->log[] = "= order {$new->id}";

        return true;
    }

    /** @param  list<string>  $states */
    private function refund(array $states): ?ShopRefund
    {
        return ShopRefund::query()->whereIn('order_id', array_keys($this->roots))->whereIn('state', $states)->first();
    }

    /** Somebody looked how a refund went: it did, with less, or not at all. */
    private function ends(): bool
    {
        if (($refund = $this->refund(ShopRefund::ON_ITS_WAY)) === null) {
            return false;
        }
        // Often a lost parcel turns up while a refund waits.
        $lost = mt_rand(0, 1) ? Shipment::query()->with(['items', 'order'])->whereIn('order_id', $this->orders())->where('status', Shipment::LOST)->first() : null;
        $lost === null ?: $this->parcel($lost->order, $lost);
        $went = mt_rand(0, 2) > 0;
        $amount = $went && mt_rand(0, 1) ? intdiv($refund->amount_minor, 2) : null;
        app(Refunds::class)->closeByHand($refund, $went, $amount, $this->office);
        if ($amount !== null) {
            ShopReturn::query()->where('refund_key', $refund->uuid)->orWhere('earlier_refunds', 'like', '%'.$refund->uuid.'%')->pluck('id')->each(fn (int $id) => $this->partial[$id] = true);
        }
        $this->log[] = "refund {$refund->id} ".($went ? 'went'.($amount === null ? '' : " with $amount") : 'did not go');
        // Somebody leaves it with less than was decided.
        $open = $amount !== null && mt_rand(0, 1) ? ShopReturn::ofRefund($refund) : null;
        $open === null ?: $this->try("r{$open->id} close", fn () => app(Returns::class)->close($open, 'Example', $this->office));

        return true;
    }

    private function no(): bool
    {
        $refund = $this->refund([ShopRefund::ASKED]);
        if ($refund === null) {
            return false;
        }
        app(Refunds::class)->decline($refund, $this->office);
        $this->log[] = "no to a refund of o{$refund->order_id}";

        return true;
    }

    private function finish(ShopReturn $return): void
    {
        $this->accept($return, true);
        $this->look($return->refresh());
        if ($return->refresh()->canBeSettled() && ! $this->money($return, null)
            && ! $this->try("r{$return->id} close", fn () => app(Returns::class)->close($return, 'Example', $this->office))) {
            $this->no();
        }
        $this->travel(1)->minutes();
    }

    private function try(string $what, callable $do): bool
    {
        try {
            $done = $do();
        } catch (ValidationException|DomainException $no) {
            $done = false;
            $what .= ' <'.mb_substr($no->getMessage(), 0, 60).'>';
        }
        $this->log[] = $what.($done ? '' : ' (no)');

        return (bool) $done;
    }

    private function say(array $some): string
    {
        return implode('+', array_map(fn (int $line, int $many) => $many.' '.($this->pieces[$line]['size'] ?? 'file'), array_keys($some), $some));
    }

    private function setStock(string $size, int $many): void
    {
        DB::transaction(function () use ($size, $many): void {
            $shirt = Product::query()->lockForUpdate()->findOrFail($this->shirt->id);
            $shirt->setLeft($size, $many);
            app(Stock::class)->record($shirt, 'received');
        });
    }
}
