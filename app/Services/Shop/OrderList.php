<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\User;
use App\Services\Shop\Shipping\Parcels;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Which orders somebody asked for: the same choice for the page, for the table to download, and for the next page of the list. */
final class OrderList
{
    /** @var array{show: string|null, tag: string|null, user: string|null, product: int|null, from: string|null, to: string|null} */
    public readonly array $chosen;

    public function __construct(Request $request, public readonly string $find = '')
    {
        $one = fn (string $key): ?string => is_string($value = $request->query($key)) && $value !== '' ? mb_substr($value, 0, 60) : null;
        $desk = OrderDesk::ready();
        $user = $one('user');
        $this->chosen = [
            'show' => isset(OrderDesk::SHOWS[(string) $one('show')]) && ($desk || $one('show') !== 'held') ? $one('show') : null,
            'tag' => $desk ? $one('tag') : null,
            'user' => $desk && ($user === 'none' || ctype_digit((string) $user)) ? $user : null,
            'product' => ctype_digit((string) $one('product')) ? (int) $one('product') : null,
            'from' => self::day($one('from')), 'to' => self::day($one('to')),
        ];
    }

    /** @return array<string, string|int> what was chosen, for an address */
    public function query(): array
    {
        return array_filter($this->chosen, fn (mixed $value) => $value !== null);
    }

    /** @return Builder<ShopOrder> the newest first */
    public function orders(bool $buyers): Builder
    {
        $c = $this->chosen;
        // Somebody who did not pay is in the list only when asked for.
        $orders = ShopOrder::query()->when($c['show'] !== 'unpaid', fn ($q) => $q->where('status', '!=', ShopOrder::PENDING));
        if ($c['show'] !== null) {
            self::only($orders, $c['show']);
        }
        $day = $c['show'] === 'unpaid' ? 'created_at' : 'paid_at';

        return $orders->when($this->find !== '', fn ($q) => $q->found($this->find, $buyers))
            ->when($c['from'] !== null, fn ($q) => $q->where($day, '>=', Carbon::parse((string) $c['from'], 'UTC')->startOfDay()))
            ->when($c['to'] !== null, fn ($q) => $q->where($day, '<', Carbon::parse((string) $c['to'], 'UTC')->addDay()->startOfDay()))
            ->when($c['tag'] !== null, fn ($q) => $q->whereIn('id', DB::table('shop_order_tags')->where('tag', $c['tag'])->select('order_id')))
            ->when($c['user'] !== null, fn ($q) => $c['user'] === 'none' ? $q->whereNull('assigned_to') : $q->where('assigned_to', (int) $c['user']))
            ->when($c['product'] !== null, fn ($q) => $q->whereHas('items', fn ($i) => $i->where('product_id', $c['product'])))
            ->latest($day)->latest('id');
    }

    /**
     * The orders in one state, as the office counts them.
     *
     * @param  Builder<ShopOrder>  $orders
     * @return Builder<ShopOrder>
     */
    public static function only(Builder $orders, string $show): Builder
    {
        $paid = fn () => $orders->where('status', ShopOrder::PAID);
        $waits = fn () => $paid()->where('needs_delivery', true)->whereNull('sent_at');
        $desk = OrderDesk::isOn();

        return match ($show) {
            // One on hold cannot be sent, so it is not in the way here.
            'to-send' => $waits()->when($desk, fn ($q) => $q->whereNull('held_at')),
            'held' => $waits()->whereNotNull('held_at'),
            'short' => $waits()->when(Stock::hasBook(), fn ($q) => $q->whereHas('items', fn ($i) => $i->where('owed', '>', 0)), fn ($q) => $q->where('oversold', true)),
            'problems' => Parcels::ready() ? $paid()->where('shipping_state', 'problem') : $paid()->whereRaw('1 = 0'),
            'sent' => $paid()->where('needs_delivery', true)->whereNotNull('sent_at')->when(Parcels::ready(), fn ($q) => $q->where(fn ($s) => $s->whereNull('shipping_state')->orWhereNotIn('shipping_state', ['delivered', 'problem', 'stopped']))),
            'delivered' => Parcels::ready() ? $paid()->where('shipping_state', 'delivered') : $paid()->whereRaw('1 = 0'),
            'refunded' => $orders->where('status', ShopOrder::REFUNDED),
            'unpaid' => $orders->where('status', ShopOrder::PENDING),
            default => $orders,
        };
    }

    public static function count(string $show): int
    {
        return self::only(ShopOrder::query(), $show)->count();
    }

    /**
     * For a spreadsheet: only what this person may see. Practice payments say so.
     *
     * @return iterable<int, array<int, mixed>>
     */
    public function rows(User $user): iterable
    {
        [$buyers, $money] = [$user->canAccess('shop.customers'), $user->canAccess('shop.money')];
        $desk = OrderDesk::isOn();
        $people = $desk ? User::query()->pluck('name', 'id') : collect();
        yield [...['Order', 'Paid (UTC)', 'Status', 'What', 'Pieces', 'Sent (UTC)'], ...($desk ? ['Tags', 'Colleague'] : []),
            ...($money ? ['Currency', 'Products', 'Delivery', 'Paid in all', 'Practice'] : []), ...($buyers ? ['Name', 'Email', 'Street', 'Postcode', 'Town', 'State or region', 'Country', 'Phone', 'Tracking'] : [])];
        foreach ($this->orders($buyers)->with('items')->lazy(200)->chunk(200) as $some) {
            $tags = $desk ? OrderDesk::tags(array_values($some->map(fn (ShopOrder $o) => (int) $o->id)->all())) : collect();
            foreach ($some as $o) {
                $to = $o->delivery ?? [];
                yield [...[$o->number(), $o->paid_at?->format('Y-m-d H:i'), $o->statusLabel().(OrderDesk::holds($o) ? ', on hold' : ''), $o->items->map(fn ($i) => $i->label())->join('; '), (int) $o->items->sum('quantity'), $o->sent_at?->format('Y-m-d H:i')],
                    ...($desk ? [implode(', ', $tags->get($o->id, [])), $people->get($o->assigned_to)] : []),
                    ...($money ? [$o->currency, Csv::money($o->items_minor), Csv::money($o->delivery_minor), Csv::money($o->amount_minor), $o->provider === 'practice' ? 'yes' : ''] : []),
                    ...($buyers ? [$to['name'] ?? '', $o->email, $to['street'] ?? '', $to['postcode'] ?? '', $to['city'] ?? '', $to['region'] ?? '', $to['country'] ?? '', $to['phone'] ?? '', $o->tracking] : [])];
            }
        }
    }

    /** @return \Illuminate\Support\Collection<int, string> products that were ever ordered, to choose from */
    public static function products(): \Illuminate\Support\Collection
    {
        return Product::query()->whereIn('id', DB::table('shop_order_items')->whereNotNull('product_id')->select('product_id'))->orderBy('name')->pluck('name', 'id');
    }

    private static function day(?string $typed): ?string
    {
        try {
            return $typed !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $typed) === 1 ? Carbon::createFromFormat('!Y-m-d', $typed, 'UTC')?->toDateString() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
