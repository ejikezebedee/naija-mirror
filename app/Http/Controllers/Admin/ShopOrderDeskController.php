<?php

namespace App\Http\Controllers\Admin;

use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopOrderNote;
use App\Services\AuditLogger;
use App\Services\Shop\Customers;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\OrderList;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Csv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Notes, tags, holds and corrections of orders, and small steps for several of them. Nothing here moves money or tells a buyer anything. */
final class ShopOrderDeskController
{
    /** The steps for several orders. Sending, refunds and orders to suppliers are never among them. */
    private const TOGETHER = ['tag', 'untag', 'assign', 'hold', 'release', 'pick'];

    private const MOST = 100;

    public function __construct(private readonly OrderDesk $desk, private readonly AuditLogger $audit) {}

    public function note(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow('shop.customers');
        $note = new ShopOrderNote(['user_id' => $request->user()?->id, 'body' => $request->validate(['note' => ['required', 'string', 'max:2000']], ['note.*' => 'Write a note, in 2,000 letters at most.'])['note']]);
        $note->order_id = $order->id;
        $note->save();

        return $this->done($order, 'shop.order_note');
    }

    public function forgetNote(ShopOrder $order, int $note): RedirectResponse
    {
        $this->allow('shop.customers');
        ShopOrderNote::query()->where('order_id', $order->id)->findOrFail($note)->delete();

        return $this->done($order, 'shop.order_note_deleted');
    }

    public function tag(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->works();
        $this->desk->tag($order, $this->typedTag($request));

        return $this->done($order, 'shop.order_tag');
    }

    public function untag(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->works();
        $this->desk->untag($order, (string) $request->string('tag'));

        return $this->done($order, 'shop.order_tag_deleted');
    }

    public function assign(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->works();
        $this->desk->assign($order, $this->colleague($request));

        return $this->done($order, 'shop.order_assigned');
    }

    public function hold(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow('shop.send');
        if (! $this->desk->hold($order, $this->reason($request), $request->user())) {
            return redirect()->route('admin.shop.order', $order)->withErrors(['hold' => $order->toSend() ? 'It is on hold for this reason already.' : 'This order does not wait for a parcel, so there is nothing to hold.']);
        }

        return $this->done($order, 'shop.order_held');
    }

    public function release(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow('shop.send');
        $this->desk->release($order, $request->user());

        return $this->done($order, 'shop.order_released');
    }

    public function address(Request $request, ShopOrder $order): RedirectResponse
    {
        $this->allow('shop.customers', 'shop.send');
        $rules = array_diff_key(Customers::rules($order->delivery['country'] ?? null), ['country' => 1]);
        $data = $request->validate($order->pickup === null ? $rules : array_intersect_key($rules, ['name' => 1, 'phone' => 1]), [], Customers::NAMES);
        $changed = $this->desk->correctAddress($order, array_map(fn (mixed $line) => trim((string) $line), $data), $request->user());

        return $changed ? $this->done($order, 'shop.order_address', 'Saved. If you printed a paper of this order, print it again.') : redirect()->route('admin.shop.order', $order)->with('message', 'Nothing was different.');
    }

    public function size(Request $request, ShopOrder $order, ShopOrderItem $item): RedirectResponse
    {
        $this->allow('shop.send');
        abort_unless($item->order_id === $order->id, 404);
        $this->desk->swapSize($order, $item->id, $request->validate(['size' => ['required', 'string', 'max:100']], ['size.*' => 'Choose a size.'])['size'], $request->user());

        return $this->done($order, 'shop.order_size', 'The size is changed, and the stock with it. Write to the buyer yourself if they should know.');
    }

    /** One small step for all ticked orders. */
    public function together(Request $request): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['do' => ['required', Rule::in(self::TOGETHER)], 'orders' => ['required', 'array', 'max:'.self::MOST], 'orders.*' => ['integer']], ['orders.*' => 'Tick the orders first, '.self::MOST.' at most.', 'do.*' => 'Choose what to do.']);
        $do = $data['do'];
        $ids = array_values(array_unique(array_map(intval(...), $data['orders'])));
        if ($do === 'pick') {
            return redirect()->route('admin.shop.orders.pick', ['orders' => implode('-', $ids)]);
        }
        $this->works();
        if (in_array($do, ['hold', 'release'], true)) {
            Gate::authorize('shop.send');
        }
        $user = $request->user();
        $step = match ($do) {
            'tag' => (fn (string $tag) => fn (ShopOrder $o) => $this->desk->tag($o, $tag))($this->typedTag($request)),
            'untag' => (fn (string $tag) => fn (ShopOrder $o) => $this->desk->untag($o, $tag))($this->typedTag($request)),
            'assign' => (fn (?int $to) => fn (ShopOrder $o) => $this->desk->assign($o, $to))($this->colleague($request)),
            'hold' => (fn (string $why) => fn (ShopOrder $o) => $this->desk->hold($o, $why, $user))($this->reason($request)),
            default => fn (ShopOrder $o) => $this->desk->release($o, $user),
        };
        $orders = ShopOrder::query()->whereKey($ids)->where('status', '!=', ShopOrder::PENDING)->orderBy('id')->get();
        $changed = $orders->filter($step);
        foreach ($changed as $order) {
            $this->audit->record('shop.order_'.['tag' => 'tag', 'untag' => 'tag_deleted', 'assign' => 'assigned', 'hold' => 'held', 'release' => 'released'][$do], $order, ['together' => true]);
        }

        return redirect()->back(fallback: route('admin.shop.orders'))->with('message', $changed->count().' of '.$orders->count().' orders changed.');
    }

    /** To print: what to take from the shelf for these orders, and what goes to whom. No names, so everybody who packs may have it. */
    public function pick(Request $request): View
    {
        $this->allow();
        $ids = array_slice(array_map(intval(...), explode('-', is_string($typed = $request->query('orders')) ? $typed : '')), 0, self::MOST);
        $orders = ShopOrder::query()->with('items.product.variants')->whereKey($ids)->orderBy('paid_at')->orderBy('id')->get();
        $held = $orders->filter(fn (ShopOrder $o) => OrderDesk::holds($o));
        $lines = $away = [];
        foreach ($orders->diff($held)->filter(fn (ShopOrder $o) => $o->isPaid() && $o->needs_delivery) as $order) {
            $left = Parcels::ready() ? Parcels::left($order) : ($order->toSend() ? $order->items->pluck('quantity', 'id')->all() : []);
            $elsewhere = Supply::away($order);
            foreach ($order->items as $item) {
                if (($gone = min($left[$item->id] ?? 0, $elsewhere[$item->id] ?? 0)) > 0) {
                    $away[] = ['order' => $order, 'item' => $item, 'pieces' => $gone];
                }
                if (($many = ($left[$item->id] ?? 0) - $gone) > 0) {
                    $lines[] = ['order' => $order, 'item' => $item, 'pieces' => $many, 'shelf' => $item->product?->variants->firstWhere('option', (string) $item->option)?->shelf];
                }
            }
        }
        $lines = collect($lines);

        return view('admin.shop.papers.pick', ['lines' => $lines->groupBy(fn (array $l) => $l['order']->id), 'held' => $held, 'away' => $away, 'nothing' => $orders->diff($held)->reject(fn (ShopOrder $o) => $lines->contains(fn (array $l) => $l['order']->id === $o->id) || in_array($o->id, array_map(fn (array $l) => $l['order']->id, $away), true)),
            'shelf' => $lines->groupBy(fn (array $l) => $l['item']->product_id.'|'.$l['item']->name.'|'.$l['item']->option)->map(fn ($same) => ['item' => $same->first()['item'], 'shelf' => $same->first()['shelf'], 'pieces' => $same->sum('pieces')])->sortBy(fn (array $l) => [(string) $l['shelf'], $l['item']->name, (string) $l['item']->option])->values()]);
    }

    public function csv(Request $request): StreamedResponse
    {
        $this->allow();
        $list = new OrderList($request);
        $this->audit->record('shop.orders_exported', null, ['filters' => array_keys($list->query()), 'buyers' => Gate::allows('shop.customers')]);

        return Csv::download('orders-'.now()->format('Y-m-d').'.csv', $list->rows($request->user()));
    }

    private function typedTag(Request $request): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $request->validate(['tag' => ['required', 'string', 'max:40']], ['tag.*' => 'Write a short tag, 40 letters at most.'])['tag']));
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', Rule::in(array_keys(OrderDesk::REASONS))]], ['reason.*' => 'Say why it waits.'])['reason'];
    }

    private function colleague(Request $request): ?int
    {
        $to = $request->validate(['user' => ['nullable', 'integer', Rule::in(OrderDesk::people()->keys()->all())]], ['user.*' => 'Choose somebody who may see orders.'])['user'] ?? null;

        return $to === null ? null : (int) $to;
    }

    private function done(ShopOrder $order, string $event, string $message = 'Saved.'): RedirectResponse
    {
        $this->audit->record($event, $order);

        return redirect()->route('admin.shop.order', $order)->with('message', $message);
    }

    /** Marking an order is for people who do something with orders. Who only reads them changes nothing. */
    private function works(): void
    {
        $this->allow();
        abort_unless(Gate::any(OrderDesk::WORK), 403);
    }

    private function allow(string ...$more): void
    {
        abort_unless(OrderDesk::isOn(), 404);
        foreach (['shop.orders', ...$more] as $right) {
            Gate::authorize($right);
        }
    }
}
