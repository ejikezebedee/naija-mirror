<?php

namespace App\Services\Shop\Care;

use App\Models\BasketReminder;
use App\Models\ProductReview;
use App\Models\ShopCustomerNote;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopRestockWish;
use App\Models\ShopReturn;
use App\Models\ShopTicket;
use App\Services\Shop\BackInStock;
use App\Services\Shop\Loyalty;
use App\Services\Shop\OrderDesk;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Returns\Returns;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * What the shop knows about one buyer, put together from what is there already. A buyer is the hash of their email address,
 * with or without an account. Practice payments and the free orders that replace returned pieces never count.
 */
final class CustomerFile
{
    /** Somebody whose last order is older than this many months has not been back for long. */
    public const LAPSED = 12;

    public const GROUPS = ['all' => 'All', 'new' => 'One order', 'returning' => 'Comes back', 'lapsed' => 'Long gone', 'refunds' => 'Got money back'];

    /** False between the start of a new release and its database change. */
    public static function ready(): bool
    {
        return Tables::ready('shop_customer_notes');
    }

    public static function isOn(): bool
    {
        return ShopSwitch::Customers->isOn() && self::ready();
    }

    /** @return LengthAwarePaginator<int, ShopOrder> the newest order of each buyer, with "orders" (how many) and "last" (the day) */
    public static function list(string $group, ?string $tag): LengthAwarePaginator
    {
        $months = now()->subMonthsNoOverflow(self::LAPSED);
        $buyers = self::orders()->selectRaw('COUNT(*) AS orders, MAX(o.paid_at) AS last, MAX(o.id) AS newest')->groupBy('o.email_hash')
            ->when($group === 'new', fn ($q) => $q->havingRaw('COUNT(*) = 1 AND MAX(o.paid_at) >= ?', [$months]))
            ->when($group === 'returning', fn ($q) => $q->havingRaw('COUNT(*) >= 2 AND MAX(o.paid_at) >= ?', [$months]))
            ->when($group === 'lapsed', fn ($q) => $q->havingRaw('MAX(o.paid_at) < ?', [$months]))
            ->when($group === 'refunds', fn ($q) => $q->whereIn('o.email_hash', self::refunded()))
            ->when($tag !== null, fn ($q) => $q->whereIn('o.email_hash', DB::table('shop_customer_tags')->where('tag', $tag)->select('email_hash')));

        return ShopOrder::query()->joinSub($buyers, 'b', 'b.newest', '=', 'shop_orders.id')->select(['shop_orders.*', 'b.orders', 'b.last'])->orderByDesc('b.last')->orderByDesc('shop_orders.id')->paginate(50)->withQueryString();
    }

    /** @return list<string> the groups this buyer is in */
    public static function groups(string $emailHash): array
    {
        $row = self::orders()->where('o.email_hash', $emailHash)->selectRaw('COUNT(*) AS orders, MAX(o.paid_at) AS last')->first();
        if ($row === null || (int) $row->orders === 0) {
            return [];
        }
        $long = now()->subMonthsNoOverflow(self::LAPSED)->gt($row->last);

        return [...[$long ? 'lapsed' : ((int) $row->orders === 1 ? 'new' : 'returning')], ...(self::refunded()->where('email_hash', $emailHash)->exists() ? ['refunds'] : [])];
    }

    /**
     * What they paid, less what they got back. Each currency for itself.
     *
     * @return array<string, int>
     */
    public static function spent(string $emailHash): array
    {
        $sum = [];
        $orders = ShopOrder::query()->whereIn('id', self::orders()->where('o.email_hash', $emailHash)->select('o.id'))->where('amount_minor', '>', 0)->with(Attempts::ready() ? ['refunds'] : [])->get();
        foreach ($orders as $order) {
            $back = $order->status === ShopOrder::REFUNDED ? $order->amount_minor : (Attempts::ready() ? (int) $order->refunds->where('state', ShopRefund::DONE)->where('extra', false)->sum('amount_minor') : 0);
            $sum[$order->currency] = ($sum[$order->currency] ?? 0) + $order->amount_minor - $back;
        }
        ksort($sum);

        return $sum;
    }

    /**
     * Everything for the page. Null for somebody the shop does not know.
     *
     * @return array<string, mixed>|null
     */
    public static function of(string $emailHash): ?array
    {
        $orders = ShopOrder::query()->with(['items', ...(Attempts::ready() ? ['refunds'] : [])])->where('email_hash', $emailHash)->where('status', '!=', ShopOrder::PENDING)->orderByDesc('id')->limit(200)->get();
        $tickets = Tickets::ready() ? ShopTicket::query()->with('messages')->where('email_hash', $emailHash)->orderByDesc('id')->limit(200)->get() : collect();
        if ($orders->isEmpty() && $tickets->isEmpty()) {
            return null;
        }
        $email = $orders->first()->email ?? $tickets->first()->email;

        return ['hash' => $emailHash, 'email' => $email, 'name' => $orders->first(fn (ShopOrder $o) => $o->delivery !== null)?->delivery['name'] ?? $tickets->first(fn (ShopTicket $t) => $t->name !== null)?->name,
            'account' => DB::table('reader_profiles')->where('email_hash', $emailHash)->value('created_at'), 'orders' => $orders, 'spent' => self::spent($emailHash), 'groups' => self::groups($emailHash), 'bill' => $orders->first(fn (ShopOrder $o) => $o->billing !== null),
            'returns' => Returns::ready() ? ShopReturn::query()->with('items.line')->whereIn('order_id', $orders->modelKeys())->orderByDesc('id')->get() : collect(), 'tickets' => $tickets,
            'reviews' => Tables::ready('product_reviews') ? ProductReview::query()->with('product')->where('email_hash', $emailHash)->orderByDesc('id')->get() : collect(),
            'points' => Loyalty::ready() ? Loyalty::balance($emailHash) : null, 'book' => Loyalty::ready() ? Loyalty::book($emailHash) : collect(), 'consents' => self::consents($emailHash, $email),
            'notes' => ShopCustomerNote::query()->with('user:id,name')->where('email_hash', $emailHash)->orderByDesc('id')->get(), 'tags' => self::tags($emailHash)];
    }

    /** @return list<string> */
    public static function tags(string $emailHash): array
    {
        return array_values(DB::table('shop_customer_tags')->where('email_hash', $emailHash)->orderBy('tag')->pluck('tag')->all());
    }

    /**
     * For the download in their account: how many notes there are and the tags. The words of colleagues are asked for with the
     * privacy form, so that a person looks at them first.
     *
     * @return array{notes: int, tags: list<string>, how_to_ask: string}|null
     */
    public static function exported(string $emailHash): ?array
    {
        $notes = self::ready() ? ShopCustomerNote::query()->where('email_hash', $emailHash)->count() : 0;
        $notes += Tickets::ready() ? DB::table('shop_ticket_messages')->where('kind', 'note')->whereIn('ticket_id', ShopTicket::query()->where('email_hash', $emailHash)->select('id'))->count() : 0;
        $tags = self::ready() ? self::tags($emailHash) : [];

        $desk = OrderDesk::kept($emailHash);
        $notes += $desk['notes'];
        $tags = array_values(array_unique([...$tags, ...$desk['tags']]));

        return $notes === 0 && $tags === [] ? null : ['notes' => $notes, 'tags' => $tags, 'how_to_ask' => 'Ask for the notes with the privacy request form: '.route('contact', ['category' => 'privacy'])];
    }

    public static function forget(string $emailHash): void
    {
        OrderDesk::forget($emailHash);
        if (self::ready()) {
            foreach (['shop_customer_notes', 'shop_customer_tags'] as $table) {
                DB::table($table)->where('email_hash', $emailHash)->delete();
            }
        }
    }

    /** Notes and tags go 13 months after they were written. */
    public static function prune(): void
    {
        OrderDesk::prune();
        if (self::ready()) {
            foreach (['shop_customer_notes', 'shop_customer_tags'] as $table) {
                DB::table($table)->where('created_at', '<', now()->subMonthsNoOverflow(13))->delete();
            }
        }
    }

    /**
     * What they agreed to, and when.
     *
     * @return list<array{what: string, words: string|null, on: string|null, now: string}>
     */
    private static function consents(string $emailHash, string $email): array
    {
        $letter = Tables::ready('newsletter_subscribers') ? DB::table('newsletter_subscribers')->where('email', strtolower($email))->first() : null;
        $reminder = BasketReminder::of($emailHash);

        return array_values(array_filter([
            $letter === null ? null : ['what' => 'Newsletter', 'words' => $letter->consent_text, 'on' => $letter->confirmed_at, 'now' => match ($letter->status) {
                'confirmed' => 'Yes', 'unsubscribed' => 'Stopped', default => 'Not confirmed'
            }],
            $reminder === null ? null : ['what' => 'Reminder of a cart', 'words' => $reminder->consent, 'on' => $reminder->consented_at->toDateTimeString(), 'now' => 'Yes'],
            ...(BackInStock::ready() ? ShopRestockWish::query()->with('product')->where('email_hash', $emailHash)->orderBy('id')->limit(100)->get()->map(fn (ShopRestockWish $w) => ['what' => 'Email when it is back: '.$w->what(), 'words' => $w->consent, 'on' => $w->confirmed_at?->toDateTimeString(), 'now' => $w->confirmed_at === null ? 'Not confirmed' : 'Yes'])->all() : []),
        ]));
    }

    private static function orders(): Builder
    {
        return DB::table('shop_orders as o')->whereIn('o.status', [ShopOrder::PAID, ShopOrder::REFUNDED])->where('o.provider', '!=', 'practice')
            ->when(Returns::ready(), fn ($q) => $q->whereNotIn('o.id', DB::table('shop_returns')->whereNotNull('new_order_id')->select('new_order_id')));
    }

    private static function refunded(): Builder
    {
        $whole = DB::table('shop_orders')->where('provider', '!=', 'practice')->where('status', ShopOrder::REFUNDED)->select('email_hash');

        return ! Attempts::ready() ? $whole : DB::table('shop_orders')->where('provider', '!=', 'practice')->where(fn ($q) => $q->where('status', ShopOrder::REFUNDED)->orWhereIn('id', DB::table('shop_refunds')->where('state', ShopRefund::DONE)->where('extra', false)->select('order_id')))->select('email_hash');
    }
}
