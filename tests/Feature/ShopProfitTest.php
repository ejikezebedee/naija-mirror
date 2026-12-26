<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Figures;
use App\Services\Shop\Finance\Margins;
use App\Services\Shop\Finance\Missing;
use App\Services\Shop\Finance\Profit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Commerce milestone 15: what is left of the sales, and which numbers are not known. SIMULATION: no real money. */
class ShopProfitTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    /** @return array<string, mixed> */
    private function figures(string $currency = 'USD', string $from = '2026-12-01', string $to = '2026-12-31'): array
    {
        app(Books::class)->run(true);

        return app(Figures::class)->between(Carbon::parse($from), Carbon::parse($to))[$currency] ?? [];
    }

    public function test_the_way_from_sales_to_what_is_left(): void
    {
        $this->bought(10, 500);
        $order = $this->sold(['M' => 2], ['discount_minor' => 400, 'delivery_minor' => 500, 'amount_minor' => 4100, 'tax_minor' => 655, 'tax_rate' => 1900, 'tax_country' => 'DE', 'sent_at' => now()]);
        $this->pay($order, 90);
        $this->note('delivery', 320, ['order_id' => $order->id]);
        $this->note('advertising', 700);
        $now = $this->figures();
        $this->assertSame([4500, 400, 655, 0, 3445], [$now['revenue'], $now['discounts'], $now['tax'], $now['refunds'], $now['net']]);
        $this->assertSame([1000, 2445, true], [$now['goods'], $now['gross'], $now['grossKnown']]);
        $this->assertSame([410, 2035, true], [$now['selling'], $now['contribution'], $now['contributionKnown']]);
        $this->assertSame([700, 1335, true], [$now['running'], $now['profit'], $now['profitKnown']]);
        $this->assertSame([], $this->figures('NGN'));
        $this->assertSame([], $this->figures('USD', '2027-01-01', '2027-01-31'));
    }

    public function test_what_is_not_known_is_said_and_never_counted_as_nothing(): void
    {
        $order = $this->sold(['M' => 2], ['sent_at' => now()]);
        $this->pay($order, null);
        $now = $this->figures();
        $this->assertSame(['pieces' => 2, 'fee' => 1, 'delivery' => 1, 'purchase' => 0, 'lost' => 0, 'dispute' => 0], $now['unknown']);
        $this->assertSame([false, false, false], [$now['grossKnown'], $now['contributionKnown'], $now['profitKnown']]);
        $missing = app(Missing::class)->of(\App\Models\ShopOrder::query()->whereKey($order->id)->get())[$order->id];
        $this->assertSame([2, true, true], [$missing['pieces'][0]['quantity'], $missing['fee'], $missing['delivery']]);
        // A known 0 is not unknown.
        $order->attempts()->update(['fee_minor' => 0]);
        $this->note('delivery', 0, ['order_id' => $order->id]);
        $this->note('pieces', 0, ['order_id' => $order->id, 'item_id' => $order->items()->sole()->id, 'product_id' => $this->shirt->id, 'quantity' => 2]);
        $now = $this->figures();
        $this->assertSame([['pieces' => 0, 'fee' => 0, 'delivery' => 0, 'purchase' => 0, 'lost' => 0, 'dispute' => 0], true, 4000], [$now['unknown'], $now['profitKnown'], $now['profit']]);
        $this->assertSame([], app(Missing::class)->of(\App\Models\ShopOrder::query()->whereKey($order->id)->get()));
    }

    public function test_a_cost_in_another_currency_is_never_added(): void
    {
        $this->bought(5, 300000, ['currency' => 'NGN']);
        $order = $this->sold(['M' => 1]);
        $this->pay($order, 50);
        $this->assertSame([2000, 0, 1950], [($d = $this->figures())['net'], $d['goods'], $d['contribution']]);
        $this->assertSame([0, 300000, -300000], [($n = $this->figures('NGN'))['net'], $n['goods'], $n['gross']]);
        $row = app(Profit::class)->orders(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))[0];
        $this->assertSame(['NGN', 'USD'], array_keys($row['by']));
        $this->assertNull($row['margin'], 'two currencies give no percentage');
    }

    public function test_what_is_open_and_where_the_money_is(): void
    {
        $this->bought(4, 500);
        $order = $this->sold(['M' => 1]);
        $this->pay($order, 100);
        $this->note('payout', 1000);
        $this->figures();
        $open = app(Figures::class)->open(Carbon::parse('2026-12-31'))['USD'];
        $this->assertSame(['receive' => 900, 'suppliers' => 2000, 'partners' => 0, 'buyers' => 0, 'tax' => 0, 'stock' => 1500], $open);
        $this->assertSame(['paystack' => ['in' => 2000, 'out' => 1100], 'bank' => ['in' => 1000, 'out' => 0]], app(Figures::class)->cash(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))['USD']);
    }

    public function test_profit_of_an_order_and_of_its_products(): void
    {
        $this->bought(10, 500);
        $this->bought(10, 900, [], 'L');
        // 2 × M and 1 × L for $20 each, $6 off, $5 delivery, of which $0.90 fees.
        $order = $this->sold(['M' => 2, 'L' => 1], ['discount_minor' => 600, 'delivery_minor' => 500, 'amount_minor' => 5900, 'needs_delivery' => true]);
        $this->pay($order, 90);
        $this->note('advertising', 250, ['product_id' => $this->shirt->id]);
        $this->figures();
        $profit = app(Profit::class);
        $row = $profit->orders(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))[0];
        $this->assertSame(['net' => 5900, 'goods' => 1900, 'selling' => 90, 'left' => 3910], $row['by']['USD']);
        $this->assertSame(intdiv(3910 * 10000, 5900), $row['margin']);
        $product = $profit->products(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))[$this->shirt->id];
        // Without the delivery: 6000 − 600, its part of the fee (5400 of 5900), and the advertising for this product.
        $this->assertSame(['pieces' => 3, 'net' => 5400, 'goods' => 1900, 'selling' => 82, 'advertising' => 250, 'left' => 3168], $product['by']['USD']);
        $this->assertSame(intdiv(3168 * 10000, 5400), $product['margin']);
        $this->assertSame(0, $product['unknown']);
    }

    public function test_a_product_under_the_lowest_margin_is_named_and_no_price_is_suggested(): void
    {
        $this->bought(10, 1700);
        $order = $this->sold(['M' => 1]);
        $this->pay($order, 90);
        app(Books::class)->run(true);
        $margins = app(Margins::class);
        $this->assertSame([], $margins->warnings(), 'the owner typed no lowest margin, and it earns something');
        Setting::put('shop.margin.lowest', 2000);
        $warning = $margins->warnings()[$this->shirt->id];
        $this->assertSame([1050, 2000], [$warning['margin'], $warning['lowest']]);
        $this->assertSame(['USD' => ['price' => 2000, 'cost' => 1700, 'margin' => 1500]], $margins->today($this->shirt));
        // Another one for this product alone.
        Setting::put('shop.margin.products', [$this->shirt->id => 1000]);
        $this->assertSame([], $margins->warnings());
        // A loss is always named, also without a lowest margin.
        Setting::put('shop.margin.products', []);
        Setting::put('shop.margin.lowest', null);
        $this->note('advertising', 500, ['product_id' => $this->shirt->id]);
        app(Books::class)->run(true);
        $this->assertSame(-1450, $margins->warnings()[$this->shirt->id]['margin']);
        Setting::put('shop.switch.margins', false);
        $this->assertSame([], $margins->warnings());
    }

    public function test_a_product_with_an_unknown_cost_has_no_margin_but_its_price_of_today_is_compared(): void
    {
        $this->pay($this->sold(['M' => 1]), 90);
        $this->figures();
        $this->assertNull(app(Profit::class)->products(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))[$this->shirt->id]['margin']);
        $this->assertSame([], app(Margins::class)->today($this->shirt));
        $this->assertSame([], app(Margins::class)->warnings());
        $this->bought(10, 2100);
        $warning = app(Margins::class)->warnings()[$this->shirt->id];
        $this->assertSame([null, ['USD' => ['price' => 2000, 'cost' => 2100, 'margin' => -500]]], [$warning['margin'], $warning['today']]);
    }
}
