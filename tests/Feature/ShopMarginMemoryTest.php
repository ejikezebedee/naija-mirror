<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\PurchaseLine;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Margins;
use App\Services\Shop\Finance\Missing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** The warnings about too little profit are kept for an hour, and never a wrong one after somebody put it right. The clock stands still here. SIMULATION: no real money. */
class ShopMarginMemoryTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    /** @return list<string> what was asked of the database meanwhile */
    private function asked(callable $do): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        DB::disableQueryLog();

        // MariaDB puts ` around the names, SQLite ".
        return array_map(fn (string $sql) => str_replace('`', '"', $sql), array_column(DB::getQueryLog(), 'query'));
    }

    /** What is told now, which must be what a site without any memory tells. */
    private function told(): array
    {
        $kept = app(Margins::class)->warnings();
        $counted = app(Missing::class)->counts(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        Cache::flush();
        // The fresh ones are kept from here on, so the next change has something old to replace.
        $this->assertSame([app(Margins::class)->warnings(), app(Missing::class)->counts(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))], [$kept, $counted]);

        return [$kept, $counted];
    }

    public function test_the_costs_of_all_products_are_asked_at_once(): void
    {
        $this->bought(10, 2100);
        app(Margins::class)->warnings();
        $few = $this->asked(fn () => $this->assertCount(1, app(Margins::class)->warnings()));
        for ($i = 1; $i <= 20; $i++) {
            $shirt = Product::query()->create(['name' => 'Shirt '.$i, 'slug' => 'shirt-'.$i, 'type' => 'clothing', 'price_minor' => 2000, 'currency' => 'USD', 'options' => ['M' => 5], 'published' => true]);
            // Half of them were bought, for the others a supplier says what they cost.
            $i % 2 === 0 ? PurchaseLine::query()->firstOrFail()->replicate()->fill(['product_id' => $shirt->id, 'unit_minor' => 2000 + $i])->save()
                : DB::table('supplier_products')->insert(['supplier_id' => DB::table('suppliers')->value('id'), 'product_id' => $shirt->id, 'option' => 'M', 'cost_minor' => 2000 + $i, 'currency' => 'USD']);
        }
        app(Margins::class)->warnings();
        $many = $this->asked(function (): void {
            $warnings = app(Margins::class)->warnings();
            $this->assertCount(21, $warnings);
            $this->assertEquals(array_merge([2100], range(2001, 2020)), collect($warnings)->sortKeys()->map(fn (array $w) => $w['today']['USD']['cost'])->values()->all());
        });
        $this->assertLessThanOrEqual(count($few) + 1, count($many), implode("\n", $many));
    }

    public function test_the_sales_of_a_year_are_gone_through_once_an_hour(): void
    {
        $this->bought(10, 1900);
        $this->pay($this->sold(['M' => 1]), 90);
        app(Books::class)->run(true);
        Setting::put('shop.margin.lowest', 2000);
        $sales = fn (): int => count(array_filter($this->asked(fn () => $this->assertCount(1, app(Margins::class)->warnings())), fn (string $sql) => str_contains($sql, 'from "shop_order_items" where "shop_order_items"."order_id" in')));
        $this->assertSame([1, 0, 0], [$sales(), $sales(), $sales()]);
        $this->travel(61)->minutes();
        $this->assertSame([1, 0], [$sales(), $sales()]);

        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.books'))->assertOk()->assertSee('Products that earn too little');
        $this->get(route('admin.shop.books.profit'))->assertOk()->assertSee('Products that earn too little');
    }

    public function test_no_wrong_warning_stays_after_somebody_put_it_right(): void
    {
        $purchase = $this->bought(10, 1900);
        $order = $this->sold(['M' => 1]);
        $paid = $this->pay($order, 90);
        app(Books::class)->run(true);
        Setting::put('shop.margin.lowest', 2000);
        $last = $this->told();
        $this->assertSame(50, $last[0][$this->shirt->id]['margin']);

        $second = null;
        $steps = [
            'the price of today' => fn () => $this->shirt->update(['price_minor' => 9000]),
            'a cost that was typed wrong' => fn () => $purchase->lines()->sole()->update(['unit_minor' => 9500]),
            'the cost again, and the books' => function () use ($purchase): void {
                $purchase->lines()->sole()->update(['unit_minor' => 500]);
                app(Books::class)->run(true);
            },
            'the lowest margin' => fn () => Setting::put('shop.margin.lowest', 9000),
            'the lowest margin of this product' => fn () => Setting::put('shop.margin.products', [$this->shirt->id => 9800]),
            'its name' => fn () => $this->shirt->update(['name' => 'Another example']),
            'an advertisement' => function (): void {
                $this->note('advertising', 700, ['product_id' => $this->shirt->id]);
                $this->told(); // written down, and not in the books yet
                app(Books::class)->run(true);
            },
            'a question of the bank' => fn () => $paid->update(['dispute' => 'open']),
            'its answer' => function () use ($paid, $order): void {
                $paid->update(['dispute' => 'won']);
                $this->note('dispute_over', 0, ['order_id' => $order->id]);
            },
            'a fee nobody knows' => fn () => $paid->update(['fee_minor' => null]),
            'the fee, typed' => function () use ($order, &$second): void {
                $second = $this->note('fee', 90, ['order_id' => $order->id]);
            },
            'the fee, taken back' => function () use (&$second): void {
                $second->update(['withdrawn_at' => now()]);
            },
            'the fee, known' => fn () => $paid->update(['fee_minor' => 90]),
            'a second sale without a cost' => function (): void {
                $this->pay($this->sold(['L' => 1]), 90);
                app(Books::class)->run(true);
            },
            'its cost' => fn () => $this->note('pieces', 100, ['order_id' => ShopOrder::query()->max('id'), 'item_id' => DB::table('shop_order_items')->max('id'), 'product_id' => $this->shirt->id, 'quantity' => 1]),
            'an order that left' => fn () => $order->update(['sent_at' => now()]),
            'a parcel whose price is known' => function () use ($order): void {
                DB::table('shipments')->insert(['order_id' => $order->id, 'number' => 1, 'status' => 'sent', 'carrier' => 'other', 'sent_at' => now()]);
                $this->told();
                DB::table('shipments')->update(['cost_minor' => 300, 'cost_currency' => 'USD']);
            },
            'a product that is put away' => fn () => $this->shirt->update(['archived_at' => now()]),
        ];
        foreach ($steps as $what => $step) {
            $step();
            $now = $this->told();
            $this->assertNotSame($last, $now, $what.' changes something, or this step proves nothing');
            $last = $now;
        }
        $this->assertSame([], $last[0]);
    }
}
