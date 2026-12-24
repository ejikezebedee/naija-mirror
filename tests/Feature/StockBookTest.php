<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\LowStockAlert;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\StockPlace;
use App\Models\Stocktake;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use App\Support\ShopSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Commerce milestone 08: places, changes with a reason, counting, suppliers, purchases, and what the stock cost. */
class StockBookTest extends TestCase
{
    use RefreshDatabase;

    private Product $shirt;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->shirt = Product::query()->create(['name' => 'Example shirt', 'slug' => 'example-shirt', 'sku' => 'TNM-001', 'type' => 'clothing', 'price_minor' => 850000, 'currency' => 'NGN', 'options' => ['M' => 10, 'L' => 4, 'XL' => null], 'published' => true]);
        app(Stock::class)->record($this->shirt, 'owner');
        $this->owner = $this->staff(Role::Owner);
        $this->signIn($this->owner);
    }

    private function change(string $kind, int $quantity, array $with = []): TestResponse
    {
        return $this->post(route('admin.shop.stock.change', $this->shirt), $with + ['option' => 'M', 'kind' => $kind, 'quantity' => $quantity, 'place' => '', 'form' => (string) Str::uuid()]);
    }

    private function left(string $size = 'M'): ?int
    {
        return $this->shirt->refresh()->options[$size];
    }

    private function place(string $name = 'Lagos'): StockPlace
    {
        $this->post(route('admin.shop.places.store'), ['name' => $name])->assertSessionHasNoErrors();

        return StockPlace::query()->where('name', $name)->sole();
    }

    private function at(StockPlace $place, string $size = 'M'): int
    {
        return (int) StockLevel::query()->where(['place_id' => $place->id, 'product_id' => $this->shirt->id, 'option' => $size])->value('quantity');
    }

    /** The number of a size's own row: size names may hold any character, so no form uses them as a key. */
    private function row(string $size): int
    {
        return ProductVariant::query()->where(['product_id' => $this->shirt->id, 'option' => $size])->sole()->id;
    }

    private function damaged(string $size = 'M'): int
    {
        return ProductVariant::query()->where(['product_id' => $this->shirt->id, 'option' => $size])->sole()->damaged;
    }

    /** A paid order that waits to be sent. */
    private function sold(string $size, int $quantity, int $owed = 0, int $days = 0): ShopOrder
    {
        $order = ShopOrder::query()->create(['uuid' => (string) Str::uuid(), 'fingerprint' => Str::random(64), 'status' => 'paid', 'currency' => 'NGN', 'items_minor' => 100, 'amount_minor' => 100, 'email' => 'ada@example.com', 'email_hash' => str_repeat('a', 64), 'needs_delivery' => true, 'provider' => 'paystack', 'paid_at' => now()->subDays($days)]);
        $order->items()->create(['product_id' => $this->shirt->id, 'name' => 'Example shirt', 'option' => $size, 'quantity' => $quantity, 'unit_minor' => 100, 'owed' => $owed]);

        return $order;
    }

    private function purchase(array $lines, string $currency = 'USD', bool $ordered = true): Purchase
    {
        $supplier = Supplier::query()->firstOrCreate(['name' => 'Example Supplier']);
        $this->post(route('admin.shop.purchases.store'), ['supplier' => $supplier->id, 'currency' => $currency])->assertSessionHasNoErrors();
        $purchase = Purchase::query()->latest('id')->firstOrFail();
        foreach ($lines as [$size, $quantity, $price]) {
            $this->post(route('admin.shop.purchases.line', $purchase), ['item' => $this->shirt->id.'|'.$size, 'quantity' => $quantity, 'unit' => $price])->assertSessionHasNoErrors();
        }
        if ($ordered) {
            $this->post(route('admin.shop.purchases.ordered', $purchase), [])->assertSessionHasNoErrors();
        }

        return $purchase->refresh();
    }

    private function receive(Purchase $purchase, array $good, array $with = []): TestResponse
    {
        return $this->post(route('admin.shop.purchases.receive', $purchase), $with + ['good' => $good, 'place' => '', 'form' => (string) Str::uuid()]);
    }

    public function test_every_change_has_a_reason_a_person_and_a_note(): void
    {
        $this->change('lost', 2, ['note' => 'Not in the box'])->assertSessionHasNoErrors();
        $this->assertSame(8, $this->left());
        $last = StockMovement::query()->latest('id')->first();
        $this->assertSame(['lost', 10, 8, 'Not in the box', $this->owner->id], [$last->reason, $last->before, $last->after, $last->note, $last->user_id]);
        $this->change('found', 1);
        $this->change('used', 3);
        $this->assertSame(6, $this->left());
        $this->get(route('admin.shop.stock.product', $this->shirt))->assertOk()->assertSee('Not in the box')->assertSee($this->owner->name)->assertSee('10 → 8');
        app(Stock::class)->check();
        $this->assertSame(0, StockMovement::query()->where('reason', 'correction')->count(), 'the book and the product agree');
    }

    public function test_pressing_twice_counts_once_and_nothing_goes_below_zero(): void
    {
        $form = (string) Str::uuid();
        $this->change('found', 5, ['form' => $form]);
        $this->change('found', 5, ['form' => $form]);
        $this->assertSame(15, $this->left());
        $this->change('lost', 16)->assertSessionHasErrors('quantity');
        $this->change('found', 0)->assertSessionHasErrors('quantity');
        $this->change('eaten', 1)->assertSessionHasErrors('kind');
        $this->change('found', 1, ['option' => 'XS'])->assertSessionHasErrors('option');
        $this->change('found', 1, ['option' => 'XL'])->assertSessionHasErrors('option');
        $this->assertSame(15, $this->left());
    }

    public function test_damaged_and_returned_pieces(): void
    {
        $this->change('damaged', 2);
        $this->assertSame([8, 2], [$this->left(), $this->damaged()]);
        $this->change('returned', 1);
        $this->change('returned_damaged', 1);
        $this->assertSame([9, 3], [$this->left(), $this->damaged()]);
        $this->change('scrapped', 4)->assertSessionHasErrors('quantity');
        $this->change('scrapped', 3)->assertSessionHasNoErrors();
        $this->assertSame([9, 0], [$this->left(), $this->damaged()]);
        $this->assertSame(['scrapped', 9, 9, 3], array_values(StockMovement::query()->latest('id')->first()->only(['reason', 'before', 'after', 'quantity'])));
    }

    public function test_pieces_move_between_places_and_the_total_stays(): void
    {
        $lagos = $this->place();
        $this->change('moved', 4, ['to_place' => $lagos->id])->assertSessionHasNoErrors();
        $this->assertSame([10, 4], [$this->left(), $this->at($lagos)]);
        $this->change('moved', 7, ['to_place' => $lagos->id])->assertSessionHasErrors('quantity');
        $this->change('moved', 1, ['place' => $lagos->id, 'to_place' => $lagos->id])->assertSessionHasErrors('to_place');
        $this->change('moved', 1, ['place' => $lagos->id, 'to_place' => ''])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->at($lagos));
        $this->change('lost', 4, ['place' => $lagos->id])->assertSessionHasErrors('quantity');
        $this->change('lost', 1, ['place' => $lagos->id]);
        $this->change('found', 2, ['place' => $lagos->id]);
        $this->assertSame([11, 4], [$this->left(), $this->at($lagos)]);
        $this->get(route('admin.shop.stock.product', $this->shirt))->assertSee('Lagos');

        $this->delete(route('admin.shop.places.destroy', $lagos))->assertSessionHasErrors('place');
        $this->change('moved', 4, ['place' => $lagos->id, 'to_place' => '']);
        $this->delete(route('admin.shop.places.destroy', $lagos))->assertSessionHasNoErrors();
        $this->assertSame([0, 11], [StockPlace::query()->used()->count(), $this->left()]);
        $this->change('moved', 1, ['to_place' => $lagos->id])->assertSessionHasErrors('to_place');
        $this->get(route('admin.shop.stock.product', $this->shirt))->assertSee('Main place → Lagos');
        $this->assertSame($lagos->id, $this->place()->id, 'the same name is the same place again');
    }

    public function test_a_sale_beyond_the_main_place_comes_out_of_the_others(): void
    {
        $lagos = $this->place();
        $this->change('moved', 8, ['to_place' => $lagos->id]);
        $this->shirt->refresh()->update(['options' => ['M' => 5, 'L' => 4, 'XL' => null]]);
        app(Stock::class)->record($this->shirt, 'sale');
        $this->assertSame(5, $this->at($lagos));
    }

    public function test_the_owner_sets_shelves_barcodes_and_when_to_warn(): void
    {
        [$m, $l] = [$this->row('M'), $this->row('L')];
        $save = fn (array $with) => $this->put(route('admin.shop.stock.settings', $this->shirt), $with + ['low_at' => '4', 'shelf' => [$m => 'A 3'], 'barcode' => [$m => '4006381333931'], 'later_kind' => '', 'later_note' => '', 'later_most' => '']);
        $save([])->assertSessionHasNoErrors();
        $variant = ProductVariant::query()->where('option', 'M')->sole();
        $this->assertSame(['A 3', '4006381333931', 4], [$variant->shelf, $variant->barcode, $this->shirt->refresh()->low_at]);
        $save(['barcode' => [$m => '4006381333932']])->assertSessionHasErrors('barcode.'.$m);
        $save(['barcode' => [$m => '4006381333931', $l => '4006381333931']])->assertSessionHasErrors('barcode.'.$l);
        $this->get(route('admin.shop.stock', ['find' => '4006381333931']))->assertRedirect(route('admin.shop.stock.product', [$this->shirt, 'size' => 'M']));
        $this->get(route('admin.shop.stock', ['find' => 'TNM-001-M']))->assertRedirect(route('admin.shop.stock.product', [$this->shirt, 'size' => 'M']));
        $this->get(route('admin.shop.stock', ['find' => 'nothing like it']))->assertOk()->assertSee('Nothing found');
        $save(['later_kind' => 'preorder'])->assertSessionHasErrors(['later_note', 'later_most']);
        $save(['later_kind' => 'preorder', 'later_note' => 'In March.', 'later_most' => '20'])->assertSessionHasNoErrors();
        $this->assertSame(['kind' => 'preorder', 'note' => 'In March.', 'most' => 20], $this->shirt->refresh()->later);
        $save([]);
        $this->assertNull($this->shirt->refresh()->later);
    }

    public function test_the_owner_is_told_once_when_a_size_runs_low(): void
    {
        Setting::put('shop.notify_email', 'owner@example.com');
        $this->artisan('shop:reconcile')->run();
        Mail::assertNothingSent();
        $this->shirt->update(['low_at' => 4]);
        $this->artisan('shop:reconcile')->run();
        $this->artisan('shop:reconcile')->run();
        Mail::assertSent(LowStockAlert::class, 1);
        Mail::assertSent(LowStockAlert::class, fn (LowStockAlert $mail) => count($mail->lines) === 1 && $mail->lines[0]['option'] === 'L' && str_contains($mail->render(), 'Example shirt, L: 4 left'));
        $this->change('found', 5, ['option' => 'L']);
        $this->artisan('shop:reconcile')->run();
        $this->change('lost', 8, ['option' => 'L']);
        $this->artisan('shop:reconcile')->run();
        Mail::assertSent(LowStockAlert::class, 2);
        Setting::put(ShopSwitch::LowAlerts->key(), false);
        $this->change('lost', 9);
        $this->artisan('shop:reconcile')->run();
        Mail::assertSent(LowStockAlert::class, 2);
    }

    public function test_a_count_changes_only_what_was_counted_and_keeps_sales_made_meanwhile(): void
    {
        $this->post(route('admin.shop.counts.store'), ['place' => ''])->assertSessionHasNoErrors();
        $count = Stocktake::query()->sole();
        [$m, $l] = [$this->row('M'), $this->row('L')];
        $this->get(route('admin.shop.counts.show', $count))->assertOk()->assertSee('Example shirt, M');
        $this->put(route('admin.shop.counts.save', $count), ['counted' => [$m => '8', $l => '']])->assertSessionHasNoErrors();
        // One is sold after it was counted, and the page is saved again as it was.
        $this->shirt->refresh()->update(['options' => ['M' => 9, 'L' => 4, 'XL' => null]]);
        app(Stock::class)->record($this->shirt, 'sale');
        $this->put(route('admin.shop.counts.save', $count), ['counted' => [$m => '8', $l => '']]);
        $this->get(route('admin.shop.counts.show', $count))->assertSee('2 missing');
        $this->post(route('admin.shop.counts.close', $count))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.counts.close', $count));
        $this->assertSame([7, 4], [$this->left(), $this->left('L')]);
        $last = StockMovement::query()->latest('id')->first();
        $this->assertSame(['counted', 9, 7], [$last->reason, $last->before, $last->after]);
        $this->put(route('admin.shop.counts.save', $count), ['counted' => [$m => '1']])->assertStatus(409);
    }

    public function test_a_count_at_another_place(): void
    {
        $lagos = $this->place();
        $this->change('moved', 4, ['to_place' => $lagos->id]);
        $this->post(route('admin.shop.counts.store'), ['place' => $lagos->id]);
        $count = Stocktake::query()->sole();
        $this->put(route('admin.shop.counts.save', $count), ['counted' => [$this->row('M') => '6', $this->row('L') => '1']]);
        $this->post(route('admin.shop.counts.close', $count));
        $this->assertSame([12, 5, 6, 1], [$this->left(), $this->left('L'), $this->at($lagos), $this->at($lagos, 'L')]);
    }

    public function test_a_purchase_arrives_in_parts(): void
    {
        $purchase = $this->purchase([['M', 10, '6.50'], ['L', 5, '']]);
        [$m, $l] = $purchase->lines()->orderBy('id')->get()->all();
        $this->assertSame([650, null, 'ordered'], [$m->unit_minor, $l->unit_minor, $purchase->status]);
        $this->assertSame(['M' => 10, 'L' => 5], app(StockBook::class)->incoming($this->shirt->id));
        $this->assertSame(10, $this->left(), 'nothing is counted before it arrives');

        $form = (string) Str::uuid();
        $with = ['damaged' => [$m->id => 1], 'lot' => 'B-77', 'note' => 'First box', 'form' => $form];
        $this->receive($purchase, [$m->id => 6], $with)->assertSessionHasNoErrors();
        $this->receive($purchase, [$m->id => 6], $with);
        $this->assertSame([16, 1, 'part'], [$this->left(), $this->damaged(), $purchase->refresh()->status]);
        $this->assertSame([6, 1], [$m->refresh()->received, $m->damaged]);
        $this->assertSame(['M' => 3, 'L' => 5], app(StockBook::class)->incoming($this->shirt->id));
        $moved = StockMovement::query()->where('reason', 'received')->sole();
        $this->assertSame(['B-77', 'First box', $m->id, 10, 16], [$moved->lot, $moved->note, $moved->purchase_line_id, $moved->before, $moved->after]);

        $this->receive($purchase, [$m->id => 4])->assertSessionHasErrors('good.'.$m->id);
        $this->receive($purchase, [])->assertSessionHasErrors('good');
        $lagos = $this->place();
        $this->receive($purchase, [$m->id => 3, $l->id => 5], ['place' => $lagos->id])->assertSessionHasNoErrors();
        $this->assertSame([19, 9, 3, 5, 'received'], [$this->left(), $this->left('L'), $this->at($lagos), $this->at($lagos, 'L'), $purchase->refresh()->status]);
        $this->receive($purchase, [$m->id => 1])->assertStatus(409);
        $this->get(route('admin.shop.stock', ['find' => 'B-77']))->assertOk()->assertSee('B-77')->assertSee('Example shirt, M');
    }

    public function test_the_site_orders_nothing_by_itself(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $purchase = $this->purchase([['M', 10, '6.50']], ordered: false);
        $this->receive($purchase, [$purchase->lines()->sole()->id => 1])->assertStatus(409);
        $this->get(route('admin.shop.purchases.show', $purchase))->assertOk()->assertSee('sends nothing to the supplier');
        $this->post(route('admin.shop.purchases.ordered', $purchase), []);
        Mail::assertNothingOutgoing();
        $this->post(route('admin.shop.purchases.line', $purchase), ['item' => $this->shirt->id.'|M', 'quantity' => 1])->assertStatus(409);
        $empty = $this->purchase([], ordered: false);
        $this->post(route('admin.shop.purchases.ordered', $empty), [])->assertSessionHasErrors('lines');
        $this->delete(route('admin.shop.purchases.destroy', $empty))->assertSessionHasNoErrors();
        $this->delete(route('admin.shop.purchases.destroy', $purchase))->assertStatus(409);
        $this->post(route('admin.shop.purchases.close', $purchase))->assertSessionHasNoErrors();
        $this->assertSame(['closed', []], [$purchase->refresh()->status, app(StockBook::class)->incoming($this->shirt->id)]);
    }

    public function test_the_value_of_the_stock_uses_only_costs_the_owner_typed(): void
    {
        $old = $this->purchase([['M', 4, '5.00']]);
        $this->receive($old, [$old->lines()->sole()->id => 4]);
        $this->travel(1)->minutes();
        $new = $this->purchase([['M', 6, '7.00']]);
        $this->receive($new, [$new->lines()->sole()->id => 6]);
        $euro = $this->purchase([['L', 1, '3.00']], 'EUR');
        $this->receive($euro, [$euro->lines()->sole()->id => 1]);
        // M: 20 left, 6 at 7 and 4 at 5, ten were there before; L: 5 left, 1 at 3.
        $value = app(StockBook::class)->value();
        $this->assertSame(['USD' => 6200, 'EUR' => 300], $value['sums']);
        $this->assertSame(14, $value['unknown']);
        $this->change('lost', 15);
        $this->assertSame(3500, app(StockBook::class)->value()['sums']['USD'], 'the newest are still here');
        $this->get(route('admin.shop.stock'))->assertSee('$35')->assertSee('€3');
    }

    public function test_a_suggestion_comes_from_real_sales(): void
    {
        $this->shirt->update(['low_at' => 5]);
        $this->assertSame([['L', 4, 0, 0, 2]], $this->suggested(), 'no sales: just above the owner\'s number');
        $this->sold('L', 6, days: 3);
        $this->sold('L', 40, days: 45);
        $this->assertSame([['L', 4, 0, 6, 8]], $this->suggested());
        $supplier = Supplier::query()->firstOrCreate(['name' => 'Example Supplier'], ['lead_days' => 15]);
        $this->purchase([['L', 2, '']]);
        $this->assertSame([['L', 4, 2, 6, 9]], $this->suggested(), 'enough for the 15 days it takes, and 30 more');
        $this->get(route('admin.shop.stock'))->assertOk()->assertSee('6 sold in 30 days');
        $this->assertNotNull($supplier);
    }

    /** @return list<array{string, int, int, int, int}> */
    private function suggested(): array
    {
        return array_map(fn (array $s) => [$s['option'], $s['left'], $s['incoming'], $s['sold'], $s['order']], app(StockBook::class)->suggestions());
    }

    public function test_the_stock_page_shows_what_is_promised(): void
    {
        $order = $this->sold('M', 3, owed: 2);
        DB::table('stock_holds')->insert(['order_id' => $order->id, 'product_id' => $this->shirt->id, 'option' => 'M', 'quantity' => 1, 'until' => now()->addMinutes(10)]);
        $row = collect(app(StockBook::class)->rows([$this->shirt->id]))->firstWhere('option', 'M');
        $this->assertSame([10, 1, 2, 7], [$row['left'], $row['held'], $row['owed'], $row['free']]);
        $this->get(route('admin.shop.stock'))->assertOk()->assertSeeInOrder(['Example shirt', 'TNM-001-M', '10', '3', '7']);
    }

    public function test_a_suppliers_own_stock_is_only_what_somebody_wrote_down(): void
    {
        $this->post(route('admin.shop.suppliers.store'), ['name' => 'Print House', 'email' => 'sales@example.com', 'lead_days' => '7'])->assertSessionHasNoErrors();
        $supplier = Supplier::query()->sole();
        $this->assertSame('sales@example.com', $supplier->email);
        $this->assertStringNotContainsString('example.com', (string) DB::table('suppliers')->value('email'), 'kept encrypted');
        $this->post(route('admin.shop.suppliers.product', $supplier), ['item' => $this->shirt->id.'|M', 'code' => 'PH-1', 'available' => '120'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.suppliers.edit', $supplier))->assertOk()->assertSee('PH-1')->assertSee('120');
        $this->post(route('admin.shop.suppliers.store'), ['name' => 'Print House'])->assertSessionHasErrors('name');
        $this->put(route('admin.shop.suppliers.update', $supplier), ['name' => 'Print House', 'archived' => '1'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.purchases.store'), ['supplier' => $supplier->id, 'currency' => 'USD'])->assertSessionHasErrors('supplier');
    }

    public function test_everybody_sees_only_their_part(): void
    {
        $purchase = $this->purchase([['M', 10, '6.50']]);
        $supplier = Supplier::query()->sole();
        $supplier->update(['phone' => '+44 1']);
        $pages = fn () => [$this->get(route('admin.shop.stock'))->status(), $this->get(route('admin.shop.stock.product', $this->shirt))->status(), $this->get(route('admin.shop.purchases'))->status(), $this->get(route('admin.shop.suppliers'))->status()];

        $this->signIn($this->staff(Role::WarehouseManager));
        $this->assertSame([200, 200, 200, 403], $pages());
        $this->get(route('admin.shop.purchases.show', $purchase))->assertOk()->assertDontSee('6.50')->assertDontSee('$')->assertDontSee('+44 1');
        $this->get(route('admin.shop.stock'))->assertDontSee('What it cost');
        $this->receive($purchase, [$purchase->lines()->sole()->id => 2])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.purchases.store'), ['supplier' => $supplier->id, 'currency' => 'USD'])->assertForbidden();
        $this->put(route('admin.shop.stock.settings', $this->shirt), [])->assertForbidden();
        $this->change('found', 1)->assertSessionHasNoErrors();

        $this->signIn($this->staff(Role::FinanceManager));
        $this->assertSame([200, 200, 200, 200], $pages());
        $this->change('found', 1)->assertForbidden();
        $this->get(route('admin.shop.purchases.show', $purchase))->assertSee('$6.50');

        foreach ([Role::CustomerSupport, Role::Author, Role::Auditor] as $role) {
            $this->signIn($this->staff($role));
            $this->assertSame([403, 403, 403, 403], $pages(), $role->value);
        }
    }

    public function test_a_table_of_the_stock_and_of_its_history(): void
    {
        $this->change('lost', 1, ['note' => '=cmd()']);
        $stock = $this->get(route('admin.shop.stock.csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString('TNM-001-M', $stock);
        $history = $this->get(route('admin.shop.stock.history'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Missing', $history);
        $this->assertStringNotContainsString(',=cmd()', $history);
    }

    public function test_a_right_count_makes_no_pieces_while_parcels_wait(): void
    {
        // 10 were there, 2 are sold and lie in the shelf until their parcel leaves: the site says 8, and 10 are counted.
        $this->shirt->update(['options' => ['M' => 8, 'L' => 4, 'XL' => null]]);
        app(Stock::class)->record($this->shirt, 'sale');
        $order = $this->sold('M', 3, owed: 1);
        $this->post(route('admin.shop.counts.store'), ['place' => '']);
        $count = Stocktake::query()->sole();
        $this->get(route('admin.shop.counts.show', $count))->assertSeeInOrder(['also what is sold but not sent yet', '2 sold, still to be sent']);
        $this->put(route('admin.shop.counts.save', $count), ['counted' => [$this->row('M') => '10']])->assertSessionHasNoErrors();
        $order->update(['sent_at' => now()]);
        $this->post(route('admin.shop.counts.close', $count));
        $this->assertSame(8, $this->left());
        $this->get(route('admin.shop.stock'))->assertOk();
    }

    public function test_sizes_with_unusual_names_are_saved_too(): void
    {
        $this->shirt->update(['options' => ['M [slim]' => 5, '2.5' => 3, 'a|b' => 1]]);
        app(Stock::class)->record($this->shirt, 'owner');
        $this->post(route('admin.shop.counts.store'), ['place' => '']);
        $count = Stocktake::query()->sole();
        $this->put(route('admin.shop.counts.save', $count), ['counted' => [$this->row('M [slim]') => '4', $this->row('2.5') => '3', $this->row('a|b') => '2']])->assertSessionHasNoErrors();
        $this->assertSame(['2.5' => 3, 'M [slim]' => 4, 'a|b' => 2], $count->lines()->pluck('counted', 'option')->sortKeys()->all());
        $this->put(route('admin.shop.stock.settings', $this->shirt), ['shelf' => [$this->row('M [slim]') => 'B 1'], 'barcode' => [$this->row('2.5') => '4006381333931']])->assertSessionHasNoErrors();
        $this->assertSame('B 1', ProductVariant::query()->where('option', 'M [slim]')->sole()->shelf);
        $this->assertSame('4006381333931', ProductVariant::query()->where('option', '2.5')->sole()->barcode);
        $this->get(route('admin.shop.stock.product', $this->shirt))->assertOk()->assertSee('name="shelf['.$this->row('M [slim]').']"', false);
    }

    public function test_a_long_count_comes_in_pages(): void
    {
        foreach (range(1, 40) as $n) {
            $more = Product::query()->create(['name' => sprintf('Shirt %02d', $n), 'slug' => 'shirt-'.$n, 'type' => 'clothing', 'price_minor' => 100, 'currency' => 'NGN', 'options' => array_fill_keys(['XS', 'S', 'M', 'L', 'XL', '2XL'], 1), 'published' => true]);
            app(Stock::class)->record($more, 'owner');
        }
        $this->post(route('admin.shop.counts.store'), ['place' => '']);
        $count = Stocktake::query()->sole();
        $first = $this->get(route('admin.shop.counts.show', $count))->assertOk()->getContent();
        $second = $this->get(route('admin.shop.counts.show', [$count, 'page' => 2]))->assertOk()->getContent();
        $boxes = fn (string $html): array => preg_match_all('/name="counted\[(\d+)\]"/', $html, $found) ? $found[1] : [];
        $this->assertCount(200, $boxes($first));
        $this->assertCount(42, $boxes($second));
        $this->assertSame([], array_intersect($boxes($first), $boxes($second)));
        $this->put(route('admin.shop.counts.save', [$count, 'page' => 2]), ['counted' => array_fill_keys($boxes($second), '1')])->assertRedirect(route('admin.shop.counts.show', [$count, 'page' => 2]));
        $this->assertSame(42, $count->lines()->count());
    }

    public function test_a_suggestion_adds_what_buyers_already_paid_for(): void
    {
        $this->shirt->update(['low_at' => 4, 'options' => ['M' => 10, 'L' => 0, 'XL' => null]]);
        $this->sold('L', 20, owed: 20);
        // 4 + 1, 20 for the next 30 days, and the 20 that go to waiting buyers at once.
        $this->assertSame([['L', 0, 0, 20, 45]], $this->suggested());
        $this->get(route('admin.shop.stock'))->assertSee('20 of them go to buyers who paid already');
    }

    public function test_small_and_capital_letters_are_two_sizes(): void
    {
        $this->shirt->update(['options' => ['M' => 5, 'm' => 5]]);
        app(Stock::class)->record($this->shirt, 'owner');
        $this->sold('M', 2, owed: 2);
        $this->sold('m', 1, owed: 1);
        $this->assertSame(['M' => 2, 'm' => 1], collect(Stock::owed($this->shirt->id))->sortKeys()->all());
        $this->assertSame([3, 4], [$this->shirt->fresh()->leftOf('M'), $this->shirt->fresh()->leftOf('m')]);
    }

    public function test_payments_are_checked_even_when_the_warning_email_fails(): void
    {
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example']);
        Setting::put('shop.notify_email', 'owner@example.com');
        $this->shirt->update(['low_at' => 4]);
        $order = $this->sold('M', 1);
        $order->update(['status' => 'pending', 'paid_at' => null, 'checkout_url' => 'https://checkout.paystack.com/abc']);
        DB::table('shop_orders')->update(['created_at' => now()->subHour()]);
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['status' => false], 404)]);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Mail is down'));
        $this->artisan('shop:reconcile')->run();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_a_purchase_keeps_its_currency_once_costs_are_written_down(): void
    {
        $purchase = $this->purchase([['M', 10, '8500']], 'NGN', ordered: false);
        $save = fn (string $currency) => $this->put(route('admin.shop.purchases.update', $purchase), ['supplier' => $purchase->supplier_id, 'currency' => $currency]);
        $save('USD')->assertSessionHasErrors('currency');
        $this->assertSame('NGN', $purchase->refresh()->currency);
        $save('NGN')->assertSessionHasNoErrors();
        $purchase->lines()->update(['unit_minor' => null]);
        $save('USD')->assertSessionHasNoErrors();
        $this->assertSame('USD', $purchase->refresh()->currency);
    }

    public function test_a_place_stays_while_it_is_being_counted(): void
    {
        $lagos = $this->place();
        $this->post(route('admin.shop.counts.store'), ['place' => $lagos->id]);
        $this->delete(route('admin.shop.places.destroy', $lagos))->assertSessionHasErrors('place');
        $this->delete(route('admin.shop.counts.destroy', Stocktake::query()->sole()));
        $this->delete(route('admin.shop.places.destroy', $lagos))->assertSessionHasNoErrors();
    }

    public function test_rights_hold_for_refunds_and_the_history_table(): void
    {
        $order = $this->sold('M', 2);
        $this->signIn($this->staff(Role::FinanceManager));
        $this->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('put_back');
        $this->post(route('admin.shop.order.refunded', $order), ['put_back' => '1']);
        $this->assertSame(['refunded', 10], [$order->refresh()->status, $this->left()]);
        $this->signIn($this->owner);
        app(Stock::class)->write($this->shirt, 'M', 'sale', 11, 10, $order);
        $csv = fn () => $this->get(route('admin.shop.stock.history'))->streamedContent();
        $this->assertStringContainsString($order->number(), $csv());
        $this->signIn($this->staff(Role::ProductManager));
        $this->assertStringNotContainsString($order->number(), $csv());
    }
}
