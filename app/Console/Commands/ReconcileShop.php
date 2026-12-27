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
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Asks Paystack about shop payments whose notification never arrived, so nobody pays without getting what they bought. */
class ReconcileShop extends Command
{
    /** Days: as long as an unpaid order is kept (ShopCheckout::prune), so a payment is also found after a long outage. */
    private const FAR = 30;

    protected $signature = 'shop:reconcile {--all : also look at 30 days of orders, and delete old data (daily)}';

    protected $description = 'Check unconfirmed shop payments with the payment company, and send receipts that did not leave';

    private int $failed = 0;

    public function handle(PaystackGateway $paystack, ShopCheckout $shop, ProductFiles $files, Stock $stock, Studio $studio, StockAlerts $alerts): int
    {
        if (! Tables::ready('shop_orders')) {
            return self::SUCCESS;
        }
        $all = (bool) $this->option('all');
        $days = $all ? self::FAR : 2;
        $this->failed = 0;
        // The payments first: a mail server that hangs must not hold them up either.
        $this->part(fn () => $this->failed += $this->payments($paystack, $shop, $days));
        if (Attempts::ready()) {
            $this->part(fn () => $this->failed += $shop->lookForExtra($days));
            $this->part(fn () => $this->failed += app(Refunds::class)->reconcile());
            $this->part(fn () => $this->failed += app(Attempts::class)->resendAlerts());
        }
        $this->part(fn () => $this->failed += $shop->resendReceipts());
        if (Tables::ready('designs')) {
            $this->part(fn () => $shop->remakePrintFiles());
        }
        if (Stock::hasBook()) {
            $this->part(fn () => StockHold::query()->whereKey(StockHold::query()->where('until', '<=', now())->pluck('id')->all())->delete());
        }
        $this->part(fn () => app(Returns::class)->finish());
        $this->part(fn () => app(Tickets::class)->escalate());
        $this->part(fn () => $shop->closeUnopened());
        if ($all) {
            $this->part(fn () => $shop->prune());
            $this->part(fn () => app(Returns::class)->prune());
            $this->part(fn () => app(Tickets::class)->prune());
            $this->part(fn () => app(CareFiles::class)->sweep());
            $this->part(fn () => CustomerFile::prune());
            $this->part(fn () => \App\Services\Shop\Wholesale\Companies::prune());
            $this->part(fn () => $files->prune());
            $this->part(fn () => $stock->check());
            if (Tables::ready('designs')) {
                $this->part(fn () => $studio->prune());
            }
        }
        if (Stock::hasBook()) {
            // The daily run can still be busy when the hourly one comes: one of them tells it.
            $this->part(fn () => Cache::lock('shop:low-stock', 600)->get(fn () => $alerts->send()));
        }
        if ($this->failed > 0) {
            $this->error("{$this->failed} checks failed; they are tried again next time.");
        }

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Each part by itself: one that breaks is reported and counted, and never stops the others. */
    private function part(callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            report($e);
            $this->failed++;
        }
    }

    /** @return int how many got no answer */
    private function payments(PaystackGateway $paystack, ShopCheckout $shop, int $days): int
    {
        if (! $paystack->isActive()) {
            return 0;
        }
        $failed = 0;
        $orders = ShopOrder::query()->where('provider', PaystackGateway::KEY)->where('status', ShopOrder::PENDING)->whereNotNull('checkout_url')
            ->whereBetween('created_at', [now()->subDays($days), now()->subMinutes(5)])->lazyById(100);
        foreach ($orders as $order) {
            try {
                $shop->confirm($order);
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed;
    }
}
