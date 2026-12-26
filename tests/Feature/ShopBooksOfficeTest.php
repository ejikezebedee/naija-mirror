<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Setting;
use App\Models\ShopBookNote;
use App\Models\ShopBooking;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Commerce milestone 15: the office pages about money. SIMULATION: no real money. */
class ShopBooksOfficeTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    private const PAGES = ['admin.shop.books', 'admin.shop.books.entries', 'admin.shop.books.costs', 'admin.shop.books.missing', 'admin.shop.books.profit', 'admin.shop.books.compare'];

    private function owner(): \App\Models\User
    {
        return $this->staff(Role::Owner);
    }

    /** @param  array<string, mixed>  $with */
    private function type(string $kind, string $amount, array $with = []): TestResponse
    {
        return $this->from(route('admin.shop.books.costs'))->post(route('admin.shop.books.costs.store'), $with + ['form' => (string) Str::uuid(), 'kind' => $kind, 'day' => '2026-12-18', 'currency' => 'USD', 'amount' => $amount]);
    }

    public function test_only_people_who_may_see_the_books_reach_them(): void
    {
        foreach ([[Role::Owner, 200, 302], [Role::Administrator, 200, 302], [Role::FinanceManager, 200, 302], [Role::Auditor, 200, 403], [Role::StoreManager, 403, 403], [Role::CustomerSupport, 403, 403], [Role::WarehouseManager, 403, 403], [Role::Editor, 403, 403]] as [$role, $see, $write]) {
            $this->signIn($this->staff($role));
            foreach (self::PAGES as $page) {
                $this->assertSame($see, $this->get(route($page))->status(), $role->value.' '.$page);
            }
            $this->assertSame($see, $this->get(route('admin.shop.books.csv'))->getStatusCode());
            $this->assertSame($see, $this->get(route('admin.shop.books.entries.csv'))->getStatusCode());
            $this->assertSame($write, $this->type('advertising', '5')->status(), $role->value);
            $this->assertSame($write, $this->post(route('admin.shop.books.run'))->status());
            $this->assertSame($write, $this->put(route('admin.shop.books.margins'), ['lowest' => '10'])->status());
        }
    }

    public function test_the_overview_says_what_came_in_and_what_is_not_known(): void
    {
        $this->bought(5, 500);
        $order = $this->sold(['M' => 2]);
        $this->pay($order, 90);
        $this->sold(['L' => 1], ['currency' => 'NGN', 'sent_at' => now()]);
        $this->signIn($this->owner())->post(route('admin.shop.books.run'))->assertSessionHas('message');
        $this->get(route('admin.shop.books'))->assertOk()->assertSee('Money in')->assertSee('US dollars')->assertSee('Naira')->assertSee('$40')->assertSee('$29.10')
            ->assertSee('Not known: the cost of 1 piece')->assertHeader('Cache-Control', 'no-store, private');
        $this->get(route('admin.shop.books.missing'))->assertSee('What did')->assertDontSee('buyer@example.com');
        $csv = $this->get(route('admin.shop.books.csv'))->streamedContent();
        $this->assertStringContainsString('"Net sales",USD,40.00', $csv);
        $this->assertStringContainsString('unknown', $csv);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.books_exported']);
        $this->get(route('admin.shop.figures'))->assertSee(route('admin.shop.books'));
    }

    public function test_a_sale_in_naira_that_cost_dollars_has_no_profit_in_either(): void
    {
        $this->bought(5, 500);
        $this->pay($this->sold(['M' => 1], ['currency' => 'NGN', 'needs_delivery' => false]), 10);
        app(Books::class)->run(true);
        $figures = app(\App\Services\Shop\Finance\Figures::class)->between(now()->subDays(20), now());
        foreach (['NGN' => ['USD'], 'USD' => ['NGN']] as $code => $others) {
            $this->assertSame([$others, true, true, false, false, false], [$figures[$code]['mixed'], $figures[$code]['goodsKnown'], $figures[$code]['sellingKnown'], $figures[$code]['grossKnown'], $figures[$code]['contributionKnown'], $figures[$code]['profitKnown']], $code);
        }
        $this->signIn($this->owner())->get(route('admin.shop.books'))->assertSee('Some of these sales cost you money in another currency (USD)')->assertSee('In two currencies');
        $this->assertStringContainsString('"Gross profit",NGN,"in two currencies"', $this->get(route('admin.shop.books.csv'))->streamedContent());
    }

    public function test_the_owner_types_a_cost_once_and_can_take_it_back(): void
    {
        $this->signIn($this->owner());
        $form = (string) Str::uuid();
        $this->type('advertising', '1,250.50', ['form' => $form, 'about' => '=HYPERLINK("x")'])->assertSessionHasNoErrors();
        $this->type('advertising', '1,250.50', ['form' => $form])->assertSessionHasNoErrors();
        $note = ShopBookNote::query()->sole();
        $this->assertSame([125050, 'USD'], [$note->amount_minor, $note->currency]);
        $this->assertSame(['advertising' => 125050, 'bank' => -125050], app(Ledger::class)->sums(null, null)['USD']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.cost_typed']);
        $this->delete(route('admin.shop.books.costs.withdraw', $note))->assertSessionHasNoErrors();
        $this->delete(route('admin.shop.books.costs.withdraw', $note))->assertSessionHasNoErrors();
        $this->assertSame([], array_filter(app(Ledger::class)->sums(null, null)['USD']));
        $this->assertSame(2, ShopBooking::query()->count());
        $this->get(route('admin.shop.books.costs'))->assertSee('Taken back');
        foreach ([['advertising', '1.234'], ['advertising', '-5'], ['advertising', ''], ['nonsense', '5'], ['pieces', '5']] as [$kind, $amount]) {
            $this->type($kind, $amount)->assertSessionHasErrors();
        }
        $this->type('advertising', '5', ['day' => '2026-12-21'])->assertSessionHasErrors('day');
        $this->type('advertising', '5', ['currency' => 'XXX'])->assertSessionHasErrors('currency');
        $this->type('chargeback', '5')->assertSessionHasErrors('order');
        $this->type('purchase_paid', '5')->assertSessionHasErrors('purchase');
        $order = $this->sold();
        $this->type('chargeback', '5', ['order' => $order->number()])->assertSessionHasNoErrors();
        $this->assertSame($order->id, ShopBookNote::query()->latest('id')->first()?->order_id);
        $this->type('chargeback', '5', ['order' => 'FFFFFFFF'])->assertSessionHasErrors('order');
        $this->assertSame(1, ShopBookNote::query()->whereNull('withdrawn_at')->count());
    }

    public function test_the_cost_of_pieces_is_typed_from_the_list_of_what_is_missing(): void
    {
        $order = $this->sold(['M' => 2]);
        $item = $order->items()->sole();
        $this->signIn($this->owner());
        $this->get(route('admin.shop.books.missing'))->assertOk()->assertSee('Example shirt, M')->assertSee('2 pieces');
        $send = fn (string $amount) => $this->from(route('admin.shop.books.missing'))->post(route('admin.shop.books.pieces', $item), ['currency' => 'USD', 'amount' => $amount]);
        $send('9.00')->assertSessionHasNoErrors();
        $this->assertSame(900, app(Ledger::class)->sums(null, null)['USD']['goods']);
        $send('9.00')->assertSessionHasErrors('amount');
        $this->assertSame(1, ShopBookNote::query()->count());
        $this->get(route('admin.shop.books.missing'))->assertDontSee('Example shirt, M');
        $practice = $this->paidOrder(['M' => 1])->items()->sole();
        $this->post(route('admin.shop.books.pieces', $practice), ['currency' => 'USD', 'amount' => '1'])->assertNotFound();
    }

    public function test_a_month_is_closed_for_good(): void
    {
        $this->signIn($this->owner());
        $this->sold(['M' => 1], ['paid_at' => '2026-11-10 10:00:00']);
        $this->from(route('admin.shop.books.entries'))->post(route('admin.shop.books.close'), ['month' => '2026-11'])->assertSessionHasErrors('sure');
        $this->post(route('admin.shop.books.close'), ['month' => '2026-11', 'sure' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('2026-11', app(Ledger::class)->closedUntil());
        $this->assertSame('2026-11-10', ShopBooking::query()->where('kind', 'sale')->sole()->booked_on->toDateString(), 'everything is written down before the month closes');
        $this->type('other', '5', ['day' => '2026-11-20'])->assertSessionHas('message', fn (string $m) => str_contains($m, 'December 2026'));
        $this->get(route('admin.shop.books.entries'))->assertSee('Closed until the end of November 2026');
        $this->signIn($this->staff(Role::FinanceManager))->post(route('admin.shop.books.close'), ['month' => '2026-10', 'sure' => '1'])->assertSessionHasErrors('month');
    }

    public function test_the_whole_book_as_a_table_without_formulas_and_without_buyers(): void
    {
        $order = $this->sold(['M' => 1]);
        $this->signIn($this->owner());
        app(Books::class)->run(true);
        $csv = $this->get(route('admin.shop.books.entries.csv', ['from' => '2026-12-01', 'to' => '2026-12-31']))->streamedContent();
        $rows = array_map(fn (string $l) => str_getcsv($l, escape: ''), array_filter(explode("\n", substr($csv, 3))));
        $this->assertSame(['Booking', 'Day in the books', 'Day it happened', 'What', 'About', 'Order', 'Takes back booking', 'Currency', 'Account', 'Account in words', 'Debit', 'Credit', 'Pieces'], $rows[0]);
        $this->assertSame(['sale:'.$order->id, $order->number(), 'USD', 'paystack', '20.00', ''], [$rows[1][4], $rows[1][5], $rows[1][7], $rows[1][8], $rows[1][10], $rows[1][11]]);
        $this->assertStringNotContainsString('buyer@example.com', $csv);
        $this->assertStringNotContainsString('Ada', $csv);
    }

    public function test_the_lowest_margin_and_the_warning_on_the_product(): void
    {
        $this->bought(5, 1700);
        $this->signIn($this->owner());
        $this->get(route('admin.shop.edit', $this->shirt))->assertDontSee('earns too little');
        $this->put(route('admin.shop.books.margins'), ['lowest' => '20'])->assertSessionHasNoErrors();
        $this->assertSame(2000, Setting::get('shop.margin.lowest'));
        $page = $this->get(route('admin.shop.edit', $this->shirt))->assertSee('earns too little')->assertSee('15%')->getContent();
        $this->assertStringNotContainsString('should cost', (string) $page);
        $this->get(route('admin.shop.books'))->assertSee('Example shirt');
        $this->put(route('admin.shop.books.margins'), ['lowest' => '20', 'products' => [$this->shirt->id => '12.5']])->assertSessionHasNoErrors();
        $this->assertSame([$this->shirt->id => 1250], Setting::get('shop.margin.products'));
        $this->get(route('admin.shop.edit', $this->shirt))->assertDontSee('earns too little');
        foreach (['101', '-1', 'abc', '1.234'] as $wrong) {
            $this->from('/admin')->put(route('admin.shop.books.margins'), ['lowest' => $wrong])->assertSessionHasErrors('lowest');
        }
        $this->put(route('admin.shop.books.margins'), ['lowest' => ''])->assertSessionHasNoErrors();
        $this->assertNull(Setting::get('shop.margin.lowest'));
        // Somebody who may change products and not see the money reads nothing of it.
        Setting::put('shop.margin.lowest', 9000);
        $this->signIn($this->staff(Role::ProductManager))->get(route('admin.shop.edit', $this->shirt))->assertOk()->assertDontSee('earns too little');
    }

    public function test_a_table_of_the_payment_company_is_compared_and_not_kept(): void
    {
        $order = $this->sold(['M' => 1]);
        $a = $this->pay($order, 90);
        $b = $this->pay($this->sold(['M' => 2]), 100);
        $gone = $this->pay($this->sold(['M' => 1]), 10);
        $this->signIn($this->owner());
        $this->type('payout', '15', ['day' => '2026-12-19'])->assertSessionHasNoErrors();
        $table = "Kind;Day;Reference;Currency;Amount;Fee\npayment;2026-12-17;{$a->reference};USD;20.00;0.90\npayment;2026-12-17;{$b->reference};USD;39,00;1.00\npayment;2026-12-18;unknown-1;USD;7.00;0\npayout;2026-12-20;;USD;15.00;\npayout;2026-12-20;;USD;99.00;\n";
        $page = $this->post(route('admin.shop.books.compared'), ['table' => UploadedFile::fake()->createWithContent('table.csv', $table)])->assertOk();
        $page->assertSee('2 lines are the same here')->assertSee('unknown-1')->assertSee('$39')->assertSee('$99')->assertSee($gone->order->number());
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.books_compared']);
        foreach (["Day,Amount\n2026-12-17,5\n", "Kind,Day,Reference,Currency,Amount,Fee\npayment,17.12.2026,x,USD,5,0\n", "Kind,Day,Reference,Currency,Amount,Fee\nother,2026-12-17,x,USD,5,0\n", "Kind,Day,Reference,Currency,Amount,Fee\npayment,2026-12-17,x,USD,5.123,0\n"] as $wrong) {
            $this->from(route('admin.shop.books.compare'))->post(route('admin.shop.books.compared'), ['table' => UploadedFile::fake()->createWithContent('t.csv', $wrong)])->assertSessionHasErrors('table');
        }
    }

    public function test_the_books_wait_for_the_database_and_can_be_switched_off(): void
    {
        $this->signIn($this->owner());
        Setting::put('shop.switch.books', false);
        foreach (self::PAGES as $page) {
            $this->get(route($page))->assertOk()->assertSee('switched off');
        }
        $this->type('advertising', '5')->assertStatus(409);
        // A release starts before its tables are there.
        $order = $this->sold();
        foreach (['shop_book_lines', 'shop_bookings', 'shop_cost_parts', 'shop_book_notes', 'shop_book_months', 'shop_documents', 'shop_document_series'] as $table) {
            \Illuminate\Support\Facades\Schema::dropIfExists($table);
        }
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        Setting::put('shop.switch.books', true);
        foreach (self::PAGES as $page) {
            $this->get(route($page))->assertNotFound();
        }
        foreach ([route('admin.shop'), route('admin.shop.figures'), route('admin.shop.order', $order), route('admin.shop.edit', $this->shirt), route('shop.order', $order->uuid)] as $page) {
            $this->get($page)->assertOk();
        }
        $this->artisan('shop:books')->assertSuccessful();
    }
}
