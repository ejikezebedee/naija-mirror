<?php

namespace App\Console\Commands;

use App\Models\ShopOrder;
use App\Models\StockHold;
use App\Services\Membership\PaystackGateway;
use App\Services\Shop\Care\CustomerFile;
use App\Services\Shop\Care\CareFiles;
use App\Services\Shop\Care\Tickets;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\ProductFiles;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use App\Services\Shop\StockAlerts;
use App\Services\Studio\Studio;
use App\Support\Tables;
use Illuminate\Console\Command;
use Throwable;

/** Asks Paystack about shop payments whose notification never arrived, so nobody pays without getting what they bought. */
class ReconcileShop extends Command
{
    protected $signature = 'shop:reconcile {--all : also look at two weeks of orders, and delete old data (daily)}';

    protected $description = 'Check unconfirmed shop payments with the payment company, and send receipts that did not leave';

    public function handle(PaystackGateway $paystack, ShopCheckout $shop, ProductFiles $files, Stock $stock, Studio $studio, StockAlerts $alerts): int
    {
        if (! Tables::ready('shop_orders')) {
            return self::SUCCESS;
        }
        $all = (bool) $this->option('all');
        $shop->resendReceipts();
        if (Tables::ready('designs')) {
            $shop->remakePrintFiles();
        }
        if (Stock::hasBook()) {
            StockHold::query()->whereKey(StockHold::query()->where('until', '<=', now())->pluck('id')->all())->delete();
        }
        $failed = 0;
        if ($paystack->isActive()) {
            $orders = ShopOrder::query()->where('provider', PaystackGateway::KEY)->where('status', ShopOrder::PENDING)->whereNotNull('checkout_url')
                ->whereBetween('created_at', [now()->subDays($all ? 14 : 2), now()->subMinutes(5)])->lazyById(100);
            foreach ($orders as $order) {
                try {
                    $shop->confirm($order);
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }
            }
        }
        if (Attempts::ready()) {
            $failed += $shop->lookForExtra($all ? 14 : 2) + app(Refunds::class)->reconcile();
        }
        rescue(fn () => app(Returns::class)->finish());
        rescue(fn () => app(Tickets::class)->escalate());
        rescue(fn () => $shop->closeUnopened());
        if ($all) {
            $shop->prune();
            app(Returns::class)->prune();
            app(Tickets::class)->prune();
            app(CareFiles::class)->sweep();
            CustomerFile::prune();
            \App\Services\Shop\Wholesale\Companies::prune();
            $files->prune();
            $stock->check();
            if (Tables::ready('designs')) {
                $studio->prune();
            }
        }
        if (Stock::hasBook()) {
            // Last, and never in the way of the payments above.
            rescue(fn () => $alerts->send());
        }
        if ($failed > 0) {
            $this->error("{$failed} checks failed; they are tried again next time.");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
