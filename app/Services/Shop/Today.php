<?php

namespace App\Services\Shop;

use App\Http\Controllers\Admin\ShopPaymentController;
use App\Models\Product;
use App\Models\ProductionJob;
use App\Models\ProductReview;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopReturn;
use App\Models\ShopTicket;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Tables;

/**
 * What the shop needs from one person today. Everything is counted now from what is there, and a line that would say 0 is left out.
 * A person gets only the lines of their own work.
 *
 * @phpstan-type Line array{text: string, to: string|null, late: bool}
 */
final class Today
{
    /** @var array<string, list<Line>> */
    private array $lines = ['now' => [], 'waits' => [], 'soon' => []];

    public function __construct(private readonly StockAlerts $alerts) {}

    /** @return array<string, list<Line>> now: somebody waits or something went wrong; waits: has to be decided; soon: comes by itself */
    public function lines(User $user): array
    {
        $this->lines = ['now' => [], 'waits' => [], 'soon' => []];
        $may = fn (string ...$rights): bool => collect($rights)->every(fn (string $right) => $user->canAccess($right));
        if ($may('shop.orders')) {
            $this->orders();
        }
        if ($may('shop.money', 'shop.orders') && Attempts::ready()) {
            $this->add('now', ShopPaymentController::waiting(), 'payment or refund', 'payments or refunds', 'to look at', route('admin.shop.payments'));
        }
        if ($may('shop.orders') && Returns::ready()) {
            $this->add('now', ShopReturn::query()->waiting()->count(), 'return', 'returns', 'not finished', route('admin.shop.returns'));
        }
        if ($may('shop.care', 'shop.customers') && Tickets::ready()) {
            $open = fn () => ShopTicket::query()->whereIn('status', [ShopTicket::NEW, ShopTicket::OPEN]);
            $this->add('now', $open()->count(), 'message waits', 'messages wait', 'for an answer', route('admin.shop.tickets'), $open()->whereNotNull('escalated_at')->count());
        }
        if ($may('shop.marketing') && Tables::ready('product_reviews')) {
            $this->add('waits', ProductReview::query()->where('status', ProductReview::WAITING)->count(), 'review', 'reviews', 'to read', route('admin.shop.reviews'));
        }
        if (Supply::isOn() && $may('shop.purchases')) {
            $at = route('admin.shop.supplier-orders');
            $this->add('waits', SupplierOrder::query()->where('status', 'draft')->count(), 'supplier order waits', 'supplier orders wait', 'for a yes', $at);
            $this->add('waits', SupplierOrder::query()->where('status', 'approved')->count(), 'supplier order is approved', 'supplier orders are approved', 'but not sent', $at);
            $this->add('now', SupplierOrder::query()->late()->count(), 'supplier order is', 'supplier orders are', 'late', $at, late: true);
        }
        if (Supply::isOn() && $may('shop.production')) {
            $at = route('admin.shop.production');
            $this->add('now', ProductionJob::query()->live()->late()->count(), 'production job is', 'production jobs are', 'late', $at, late: true);
            $this->add('waits', ProductionJob::query()->live()->where('status', 'made')->count(), 'production job is made', 'production jobs are made', 'and must be checked', $at);
        }
        if ($may('shop.stock') && Stock::hasBook()) {
            $this->add('waits', count($this->alerts->low()), 'size is', 'sizes are', 'running low or sold out', route('admin.shop.stock'));
        }
        if ($may('shop.manage')) {
            $this->products();
        }

        return $this->lines;
    }

    private function orders(): void
    {
        $at = fn (string $show): string => route('admin.shop.orders', ['show' => $show]);
        $late = OrderList::only(ShopOrder::query(), 'to-send')->where('paid_at', '<', now()->subDays(ShopFigures::LATE_DAYS))->count();
        $toSend = OrderList::count('to-send');
        $this->add('now', $toSend, 'parcel', 'parcels', 'to send', $at('to-send'));
        if ($late > 0) {
            $this->lines['now'][] = ['text' => $late.($toSend === 1 ? ' waits' : ' of them '.($late === 1 ? 'waits' : 'wait')).' longer than '.ShopFigures::LATE_DAYS.' days', 'to' => $at('to-send'), 'late' => true];
        }
        $this->add('now', OrderList::count('short'), 'order was paid', 'orders were paid', 'and pieces are missing', $at('short'), late: true);
        if (Parcels::isOn()) {
            $this->add('now', OrderList::count('problems'), 'order has', 'orders have', 'a problem with a parcel', $at('problems'), late: true);
        }
        if (OrderDesk::isOn()) {
            $this->add('waits', OrderList::count('held'), 'order', 'orders', 'on hold', $at('held'));
        }
        // The site tries for a week; after an hour somebody should know.
        $this->add('now', ShopOrder::query()->where('status', ShopOrder::PAID)->whereNull('receipt_sent_at')->whereBetween('paid_at', [now()->subDays(7), now()->subHour()])->count(), 'receipt', 'receipts', 'could not be emailed yet', null, late: true);
        if (Tables::ready('designs')) {
            $failed = ShopOrderItem::query()->with('artwork')->whereNotNull('artwork_id')->whereIn('order_id', ShopOrder::query()->where('status', ShopOrder::PAID)->whereNull('sent_at')->select('id'))->get()->filter(fn (ShopOrderItem $i) => $i->artwork?->hasFailed());
            foreach ($failed->pluck('order_id')->unique() as $id) {
                $this->lines['now'][] = ['text' => 'The files for the printer could not be made for one order', 'to' => route('admin.shop.order', $id), 'late' => true];
            }
        }
    }

    private function products(): void
    {
        $shown = Product::query()->where('published', true)->get();
        $this->add('waits', $shown->filter(fn (Product $p) => $p->missing() !== [])->count(), 'product on show', 'products on show', 'cannot be bought yet', route('admin.shop'));
        if (Product::hasCatalogue()) {
            foreach (Product::query()->whereNotNull('publish_at')->whereNull('archived_at')->orderBy('publish_at')->limit(10)->get() as $product) {
                $this->lines['soon'][] = ['text' => $product->name.' appears on '.$product->publish_at?->format('j F Y, H:i').' UTC', 'to' => route('admin.shop.edit', $product), 'late' => false];
            }
        }
    }

    private function add(string $group, int $many, string $one, string $more, string $what, ?string $to, int $overdue = 0, bool $late = false): void
    {
        if ($many > 0) {
            $this->lines[$group][] = ['text' => number_format($many).' '.($many === 1 ? $one : $more).' '.$what.($overdue > 0 ? ', '.$overdue.' longer than your time' : ''), 'to' => $to, 'late' => $late || $overdue > 0];
        }
    }
}
