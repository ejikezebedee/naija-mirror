<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopPaper;
use App\Models\Setting;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Finance\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Commerce milestone 15: papers for the buyer. SIMULATION: example seller, no real tax details. */
class ShopDocumentsTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    private const SELLER = ['name' => 'Example Seller Ltd', 'street' => '1 Example Road', 'city' => 'Exampletown 12345', 'country' => 'Exampleland', 'tax_number' => 'EX-TAX-1', 'no_tax_note' => 'Example wording of an adviser.', 'confirmed' => '1'];

    /** @param  array<string, mixed>  $with */
    private function seller(array $with = []): void
    {
        app(Seller::class)->save($with + self::SELLER, $this->staff(Role::Owner));
    }

    private function reader(string $hash): static
    {
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'display_name' => 'Reader', 'epoch' => 1, 'created_at' => now()]);

        return $this->withSession(['reader_hash' => $hash, 'reader_epoch' => 1]);
    }

    /** @return list<string> */
    private function made(ShopOrder $order): array
    {
        return app(Documents::class)->of($order->refresh())->map(fn (ShopDocument $d) => $d->kind.($d->number === null ? '' : ' '.$d->number))->all();
    }

    public function test_without_the_sellers_details_nothing_is_called_an_invoice(): void
    {
        $order = $this->sold(['M' => 2], ['billing' => ['company' => 'Buyer & Co', 'tax_number' => 'B-1', 'street' => 'Road 2', 'city' => 'Lagos', 'region' => '', 'postcode' => '', 'country' => 'NG']]);
        $try = $this->pay($order);
        $this->assertSame(['receipt'], $this->made($order));
        $this->refund($order, $try, 1000);
        $this->assertSame(['receipt', 'refund_note'], $this->made($order));
        $this->assertSame(['receipt', 'refund_note'], $this->made($order), 'each once');
        $this->assertSame(0, DB::table('shop_document_series')->count());
        foreach (ShopDocument::query()->get() as $paper) {
            $page = $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertOk()->assertSee('This is not an invoice.')->assertHeader('Cache-Control', 'no-store, private')->getContent();
            $this->assertStringNotContainsStringIgnoringCase('invoice number', (string) $page);
            $this->assertStringNotContainsString('EX-TAX', (string) $page);
        }
        $this->get(route('shop.order.paper', [$order->uuid, ShopDocument::query()->firstOrFail()->uuid]))->assertSee('Payment confirmation')->assertSee('Buyer &amp; Co', false)->assertSee('B-1')->assertSee('$40')->assertSee('noindex');
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.seller'))->assertOk()->assertSee('No invoice is made yet')->assertSee('your name or the name of your company')->assertSee('your tax number, or the words for a sale without tax');
    }

    public function test_the_owner_types_the_details_and_invoices_begin_with_the_next_sale(): void
    {
        $old = $this->sold(['M' => 1]);
        $this->signIn($this->staff(Role::Owner));
        $this->put(route('admin.shop.seller.save'), array_diff_key(self::SELLER, ['confirmed' => 1]))->assertSessionHasNoErrors();
        $this->assertNull(app(Seller::class)->since());
        $this->put(route('admin.shop.seller.save'), self::SELLER)->assertSessionHasNoErrors();
        $this->assertNotNull(app(Seller::class)->since());
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.seller_changed']);
        $new = $this->sold(['M' => 1], ['paid_at' => now()->addMinute(), 'tax_minor' => 140, 'tax_rate' => 750, 'tax_country' => 'NG']);
        $free = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $this->travel(5)->minutes();
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertSame([['receipt'], ['invoice INV-2026-00001'], ['invoice INV-2026-00002']], [$this->made($old), $this->made($new), $this->made($free)]);
        $paper = ShopDocument::query()->where('number', 'INV-2026-00001')->sole();
        $this->get(route('shop.order.paper', [$new->uuid, $paper->uuid]))->assertSee('Example Seller Ltd')->assertSee('EX-TAX-1')->assertSee('INV-2026-00001')->assertSee('Tax 7.5%')->assertSee('$1.40')->assertSee('$18.60')->assertDontSee('Example wording')->assertDontSee('not an invoice');
        $this->get(route('shop.order.paper', [$free->uuid, ShopDocument::query()->where('number', 'INV-2026-00002')->sole()->uuid]))->assertSee('Example wording of an adviser.')->assertDontSee('Tax 0');
        // An older order: only by a person's click.
        $this->post(route('admin.shop.order.invoice', $old))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.order.invoice', $old));
        $this->assertSame(['receipt', 'invoice INV-2026-00003'], $this->made($old));
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.invoice_made']);
    }

    public function test_a_sale_the_details_do_not_cover_gets_no_invoice(): void
    {
        $this->seller(['no_tax_note' => '']);
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $this->assertSame(['receipt'], $this->made($order));
        $this->assertStringContainsString('without tax', (string) app(Documents::class)->why($order));
        $this->signIn($this->staff(Role::Owner))->from('/admin')->post(route('admin.shop.order.invoice', $order))->assertSessionHasErrors('invoice');
        $this->seller();
        $this->assertSame(['receipt', 'invoice INV-2026-00001'], $this->made($order), 'paid after the details were complete, so it comes by itself');
        app(Seller::class)->save(['name' => ''] + self::SELLER, $this->staff(Role::Owner));
        $this->assertNull(app(Seller::class)->since());
        $this->assertSame(['receipt'], $this->made($this->sold(['M' => 1], ['paid_at' => now()->addMinute()])));
    }

    public function test_money_given_back_makes_a_credit_note_or_cancels_the_invoice(): void
    {
        $this->seller();
        $with = ['paid_at' => now()->addMinute(), 'tax_minor' => 279, 'tax_rate' => 750, 'tax_country' => 'NG', 'needs_delivery' => true];
        $part = $this->sold(['M' => 2], $with + ['sent_at' => now()]);
        $try = $this->pay($part);
        $this->refund($part, $try, 1500);
        $this->refund($part, $try, 2500);
        $this->refund($part, $this->pay($part, 90, 'extra', 2), 4000, ['extra' => true]);
        $this->assertSame(['invoice INV-2026-00001', 'credit_note CN-2026-00001', 'credit_note CN-2026-00002'], $this->made($part));
        $notes = ShopDocument::query()->where('kind', 'credit_note')->orderBy('id')->get();
        $this->assertSame([1500, 2500], $notes->pluck('amount_minor')->all());
        $this->assertSame(279, $notes->sum(fn (ShopDocument $d) => $d->content['tax']['minor']), 'together all of the tax');
        $this->get(route('shop.order.paper', [$part->uuid, $notes[0]->uuid]))->assertSee('Credit note')->assertSee('For invoice')->assertSee('INV-2026-00001')->assertSee('$15');
        $whole = $this->sold(['M' => 2], $with);
        $this->refund($whole, $this->pay($whole), 4000);
        $this->assertSame(['invoice INV-2026-00002', 'cancellation CAN-2026-00001'], $this->made($whole));
        $this->assertSame($whole->id, ShopDocument::query()->where('kind', 'cancellation')->sole()->order_id);
        // Refunded before refunds had their own records.
        $old = $this->sold(['M' => 1], ['paid_at' => now()->addMinute(), 'status' => 'refunded', 'sent_at' => now(), 'refunded_at' => now()]);
        $this->assertSame(['invoice INV-2026-00003', 'credit_note CN-2026-00003'], $this->made($old));
    }

    public function test_numbers_have_no_gaps_when_something_goes_wrong_and_begin_again_each_year(): void
    {
        $this->seller();
        $later = ['paid_at' => now()->addMinute()];
        $this->made($this->sold(['M' => 1], $later));
        $bad = $this->sold(['M' => 1], $later);
        ShopDocument::creating(fn (ShopDocument $d) => $d->order_id === $bad->id ? throw new \RuntimeException('disk full') : null);
        $done = app(Documents::class)->run();
        $this->assertSame(1, $done['failed']);
        $this->made($this->sold(['M' => 1], $later));
        ShopDocument::flushEventListeners();
        ShopDocument::clearBootedModels();
        $this->made($bad);
        $this->assertSame(['INV-2026-00001', 'INV-2026-00002', 'INV-2026-00003'], ShopDocument::query()->orderBy('number')->pluck('number')->all());
        $this->travelTo('2027-01-02 10:00');
        $this->assertSame(['invoice INV-2027-00001'], $this->made($this->sold(['M' => 1], ['paid_at' => now()])));
    }

    public function test_a_paper_never_changes_and_is_not_readable_in_the_database(): void
    {
        $this->seller();
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute(), 'needs_delivery' => true, 'delivery' => ['name' => 'Ada Example', 'street' => 'Secret Street 5', 'city' => 'Lagos', 'region' => '', 'postcode' => '', 'country' => 'NG', 'phone' => '+2340000']]);
        $this->made($order);
        $paper = ShopDocument::query()->sole();
        $this->assertStringNotContainsString('Secret Street', (string) DB::table('shop_documents')->value('content'));
        $this->assertStringNotContainsString('+2340000', json_encode($paper->content, JSON_THROW_ON_ERROR));
        $before = $this->get(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->seller(['name' => 'Another Name']);
        $this->shirt->update(['name' => 'Renamed shirt']);
        $order->update(['delivery' => null]);
        $this->assertSame($before, $this->get(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]))->getContent());
        $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertSee('Secret Street 5')->assertSee('Example Seller Ltd')->assertDontSee('Renamed');
        foreach ([fn () => $paper->update(['amount_minor' => 1]), fn () => $paper->delete()] as $try) {
            try {
                $try();
                $this->fail('a paper was changed');
            } catch (LogicException) {
                $paper->refresh();
            }
        }
        // Swapped in the database itself: noticed.
        $other = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $this->made($other);
        DB::table('shop_documents')->where('id', $paper->id)->update(['content' => DB::table('shop_documents')->where('order_id', $other->id)->value('content')]);
        $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertStatus(409);
    }

    public function test_who_may_open_a_paper(): void
    {
        $order = $this->sold(['M' => 1]);
        $other = $this->sold(['M' => 1]);
        $this->made($order);
        $paper = ShopDocument::query()->where('order_id', $order->id)->sole();
        $this->get(route('shop.order', $order->uuid))->assertOk()->assertSee(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertSee(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]));
        $this->get(route('shop.order.paper', [$other->uuid, $paper->uuid]))->assertNotFound();
        $this->travel(14)->months();
        $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertRedirect(route('reader'));
        $this->reader(str_repeat('b', 64))->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertNotFound();
        $this->reader($order->email_hash)->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertOk();
        foreach ([[Role::Owner, 200], [Role::FinanceManager, 200], [Role::StoreManager, 200], [Role::CustomerSupport, 200], [Role::Auditor, 403], [Role::WarehouseManager, 403], [Role::Editor, 403]] as [$role, $status]) {
            $this->signIn($this->staff($role));
            $this->assertSame($status, $this->get(route('admin.shop.papers'))->status(), $role->value);
            $this->assertSame($status, $this->get(route('admin.shop.papers.show', $paper))->status(), $role->value);
            $this->assertSame($status, $this->get(route('admin.shop.papers.pdf', $paper))->status(), $role->value);
            $this->assertSame(in_array($role, [Role::Owner], true) ? 200 : 403, $this->get(route('admin.shop.seller'))->status(), $role->value);
        }
    }

    public function test_the_office_finds_a_paper_and_sends_its_link_to_the_same_buyer(): void
    {
        Mail::fake();
        $this->seller();
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $this->made($order);
        $this->made($this->sold(['M' => 1]));
        $paper = ShopDocument::query()->where('number', 'INV-2026-00001')->sole();
        $this->signIn($this->staff(Role::Owner));
        foreach (['INV-2026-00001', $order->number()] as $find) {
            $this->get(route('admin.shop.papers', ['find' => $find]))->assertSee('INV-2026-00001')->assertSee('1 paper');
        }
        $this->get(route('admin.shop.papers', ['kind' => 'receipt']))->assertDontSee('INV-2026-00001');
        $this->get(route('admin.shop.order', $order))->assertSee(route('admin.shop.papers.show', $paper));
        $this->post(route('admin.shop.papers.send', $paper))->assertSessionHasNoErrors();
        Mail::assertSent(ShopPaper::class, fn (ShopPaper $m) => $m->hasTo('buyer@example.com') && str_contains($m->render(), route('shop.order', $order->uuid)) && ! str_contains($m->render(), $paper->uuid));
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.paper_sent']);
    }

    public function test_a_paper_is_in_the_currency_of_the_order(): void
    {
        $this->seller();
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute(), 'currency' => 'NGN', 'items_minor' => 850050, 'amount_minor' => 850050]);
        $this->made($order);
        $paper = ShopDocument::query()->sole();
        $this->assertSame(['NGN', 850050], [$paper->currency, $paper->amount_minor]);
        $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertSee('₦8,500.50');
        $this->assertStringStartsWith('%PDF', (string) $this->get(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]))->assertOk()->getContent());
    }

    public function test_letters_our_font_does_not_have_leave_the_print_page(): void
    {
        $order = $this->sold(['M' => 1], ['needs_delivery' => true, 'delivery' => ['name' => '漢字', 'street' => 'Road 1', 'city' => 'Lagos', 'region' => '', 'postcode' => '', 'country' => 'NG', 'phone' => '1']]);
        $this->made($order);
        $paper = ShopDocument::query()->sole();
        $this->get(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]))->assertRedirect(route('shop.order.paper', [$order->uuid, $paper->uuid]));
        $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertSee('漢字')->assertDontSee(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]));
    }

    public function test_papers_are_kept_until_the_owner_sets_a_time_and_numbers_stay(): void
    {
        $this->seller();
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $this->made($order);
        $this->travelTo('2036-01-01 10:00'); // MariaDB before 11.5 knows no moment after January 2038
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertNotNull(ShopDocument::query()->sole()->content);
        $this->signIn($this->staff(Role::Owner))->put(route('admin.shop.seller.keep'), ['years' => '9'])->assertSessionHasNoErrors();
        $this->artisan('shop:papers')->assertSuccessful();
        $paper = ShopDocument::query()->sole();
        $this->assertNull($paper->content);
        $this->assertSame('INV-2026-00001', $paper->number);
        $this->get(route('admin.shop.papers.show', $paper))->assertStatus(410);
        $this->put(route('admin.shop.seller.keep'), ['years' => ''])->assertSessionHasNoErrors();
        $this->assertNull(Setting::get('shop.documents.years'));
        foreach (['0', '-1', '99', 'x'] as $wrong) {
            $this->from('/admin')->put(route('admin.shop.seller.keep'), ['years' => $wrong])->assertSessionHasErrors('years');
        }
    }

    public function test_practice_free_and_unpaid_orders_have_no_paper(): void
    {
        foreach ([['provider' => 'practice'], ['amount_minor' => 0], ['status' => 'pending', 'paid_at' => null]] as $with) {
            $this->assertSame([], $this->made($this->sold(['M' => 1], $with)));
        }
    }

    public function test_the_buyers_page_says_it_and_works_without_the_table_and_when_switched_off(): void
    {
        $order = $this->sold(['M' => 1]);
        $sentence = 'A payment or refund confirmation shows';
        $this->get(route('privacy'))->assertDontSee($sentence);
        $this->made($order);
        $this->get(route('privacy'))->assertSee($sentence);
        $data = $this->reader($order->email_hash)->get(route('reader.data'))->streamedContent();
        $this->assertSame('Payment confirmation', json_decode($data, true, flags: JSON_THROW_ON_ERROR)['orders'][0]['papers'][0]['kind']);
        Setting::put('shop.switch.documents', false);
        $new = $this->sold(['M' => 1]);
        $this->get(route('shop.order', $new->uuid))->assertOk()->assertDontSee('Payment confirmation');
        $this->get(route('shop.order', $order->uuid))->assertSee('Payment confirmation');
        Setting::put('shop.switch.documents', true);
        Schema::drop('shop_documents');
        (new \ReflectionProperty(\App\Support\Tables::class, 'ready'))->setValue(null, []);
        $this->get(route('shop.order', $new->uuid))->assertOk()->assertDontSee('Payment confirmation');
        $this->artisan('shop:papers')->assertSuccessful();
        // The address of a paper answers too, before the table is there.
        $this->get(route('shop.order.paper', [$order->uuid, (string) Str::uuid()]))->assertNotFound();
        $this->get(route('shop.order.paper.pdf', [$order->uuid, (string) Str::uuid()]))->assertNotFound();
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/papers/1')->assertNotFound();
        $this->post('/admin/shop/papers/1/send')->assertNotFound();
    }

    public function test_a_confirmation_loses_what_is_on_it_with_the_address_of_the_order(): void
    {
        $order = $this->sold(['M' => 1], ['paid_at' => now()]);
        $this->refund($order, $this->pay($order), 500);
        $this->assertSame(['receipt', 'refund_note'], $this->made($order));
        $this->seller();
        $billed = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $this->refund($billed, $this->pay($billed), 500);
        $this->assertSame(['invoice INV-2026-00001', 'credit_note CN-2026-00001'], $this->made($billed));
        $words = ['email address', 'We delete all of that 13 months after you pay', 'An invoice, credit note or cancellation shows the same', 'We have not set a time for deleting it yet'];
        $this->get(route('privacy'))->assertSeeInOrder(['A payment or refund confirmation shows', ...$words]);
        Setting::put('shop.documents.years', 1);
        $this->get(route('privacy'))->assertSee('1 year after the end of the year')->assertDontSee('We have not set a time');
        Setting::put('shop.documents.years', 10);
        $this->get(route('privacy'))->assertSee('10 years after the end of the year');
        $this->travel(12)->months();
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertSame(0, ShopDocument::query()->whereNull('content')->count());
        // Also when no new papers are made any more.
        Setting::put('shop.switch.documents', false);
        $this->travel(2)->months();
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertSame(['receipt', 'refund_note'], ShopDocument::query()->whereNull('content')->orderBy('id')->pluck('kind')->all());
        $empty = ShopDocument::query()->where('kind', 'receipt')->sole();
        $this->assertSame([2000, 'USD', '2026-12-20'], [$empty->amount_minor, $empty->currency, $empty->issued_on->toDateString()]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.papers'))->assertOk()->assertSee('Its time is over. Only its day and amount are kept.');
        $this->get(route('admin.shop.order', $order))->assertOk();
        $this->get(route('admin.shop.papers.show', $empty))->assertStatus(410);
        $this->get(route('admin.shop.seller'))->assertSee('confirmations are emptied by themselves 13 months after the payment');
    }

    public function test_no_lasting_paper_is_made_for_an_order_whose_address_is_due_to_go(): void
    {
        $old = $this->sold(['M' => 1], ['paid_at' => now()->subMonths(14)]);
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertSame([], $this->made($old));
        $this->refund($old, $this->pay($old), 500);
        $this->assertSame([], $this->made($old));
        $this->seller();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.order', $old))->assertSee('13 months after the payment')->assertDontSee('Make an invoice for this order');
        $this->from('/admin')->post(route('admin.shop.order.invoice', $old))->assertSessionHasErrors('invoice');
        // An invoice that exists still gets its credit note, with the buyer who stands on it.
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $try = $this->pay($order);
        $this->made($order);
        $this->travel(14)->months();
        $order->update(['delivery' => null]);
        $this->refund($order, $try, 500);
        $this->assertSame(['invoice INV-2026-00001', 'credit_note CN-2028-00001'], $this->made($order));
        $this->assertContains('Ada Example', ShopDocument::query()->where('kind', 'credit_note')->sole()->content['buyer']);
    }

    public function test_an_invoice_needs_the_name_and_address_of_the_buyer(): void
    {
        $this->seller();
        $paid = ['paid_at' => now()->addMinute()];
        $bill = ['company' => '', 'tax_number' => '', 'street' => 'Road 2', 'city' => 'Lagos', 'region' => '', 'postcode' => '', 'country' => 'NG'];
        $file = $this->sold(['M' => 1], $paid + ['needs_delivery' => false, 'delivery' => null]);
        $try = $this->pay($file);
        $nameless = $this->sold(['M' => 1], $paid + ['needs_delivery' => false, 'delivery' => null, 'billing' => $bill]);
        $collect = $this->sold(['M' => 1], $paid + ['delivery' => ['name' => 'Ada Example', 'phone' => '1']]);
        foreach ([$file, $nameless, $collect] as $order) {
            $this->assertSame(['receipt'], $this->made($order));
        }
        $company = $this->sold(['M' => 1], $paid + ['needs_delivery' => false, 'delivery' => null, 'billing' => ['company' => 'Buyer & Co'] + $bill]);
        $this->assertSame(['invoice INV-2026-00001'], $this->made($company));
        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.order', $file))->assertSee('An order for a file does not ask for them')->assertDontSee('Make an invoice for this order');
        $this->from('/admin')->post(route('admin.shop.order.invoice', $file))->assertSessionHasErrors('invoice');
        $this->get(route('admin.shop.books.missing'))->assertSee('Papers that could not be made')->assertSee('Order '.$file->number())->assertSee('Order '.$collect->number())->assertDontSee('Order '.$company->number().'</a>, paid', false);
        $this->refund($file, $try, 500);
        $this->assertSame(['receipt', 'refund_note'], $this->made($file), 'no credit note without an invoice');
        $this->signIn($this->staff(Role::Auditor))->get(route('admin.shop.books.missing'))->assertOk()->assertDontSee('Papers that could not be made');
    }

    public function test_sales_paid_while_the_details_were_complete_keep_their_right_to_an_invoice(): void
    {
        $this->seller();
        $first = $this->sold(['M' => 1], ['paid_at' => now()->addHour()]);
        $this->travel(2)->hours();
        $this->seller(['confirmed' => null]);
        $between = $this->sold(['M' => 1], ['paid_at' => now()->addHour()]);
        $this->travel(2)->hours();
        $this->assertSame([['receipt'], ['receipt']], [$this->made($first), $this->made($between)]);
        $this->seller();
        $this->seller(['name' => 'Another Name']);
        $second = $this->sold(['M' => 1], ['paid_at' => now()->addHour()]);
        $this->travel(2)->hours();
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertSame([['receipt', 'invoice INV-2026-00001'], ['receipt'], ['invoice INV-2026-00002']], [$this->made($first), $this->made($between), $this->made($second)]);
        $this->assertSame('2026-12-20 14:00', app(Seller::class)->since()?->format('Y-m-d H:i'));
    }

    public function test_one_paper_that_cannot_be_read_breaks_no_page(): void
    {
        $this->seller();
        $order = $this->sold(['M' => 1], ['paid_at' => now()->addMinute()]);
        $try = $this->pay($order);
        $this->made($order);
        $paper = ShopDocument::query()->sole();
        DB::table('shop_documents')->update(['content' => 'eyJpdiI6IngifQ==']);
        $this->refund($order, $try, 500);
        $this->get(route('shop.order', $order->uuid))->assertOk()->assertSee('INV-2026-00001')->assertSee('cannot be opened now')->assertDontSee(route('shop.order.paper', [$order->uuid, $paper->uuid]));
        $this->get(route('shop.order.paper', [$order->uuid, $paper->uuid]))->assertStatus(409);
        $this->get(route('shop.order.paper.pdf', [$order->uuid, $paper->uuid]))->assertStatus(409);
        $papers = json_decode($this->reader($order->email_hash)->get(route('reader.data'))->assertOk()->streamedContent(), true, flags: JSON_THROW_ON_ERROR)['orders'][0]['papers'];
        $this->assertSame([['INV-2026-00001', null]], array_map(fn (array $p) => [$p['number'], $p['content']], $papers));
        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.order', $order))->assertOk()->assertSee('INV-2026-00001');
        $this->get(route('admin.shop.papers'))->assertOk()->assertSee('INV-2026-00001');
        $this->get(route('admin.shop.papers.show', $paper))->assertStatus(409);
        $this->post(route('admin.shop.papers.send', $paper))->assertStatus(409);
        // No credit note without what stands on the invoice, and no number for it.
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertSame(1, ShopDocument::query()->count());
        $this->assertSame(0, DB::table('shop_document_series')->where('kind', 'credit_note')->count());
        $this->get(route('admin.shop.books.missing'))->assertOk()->assertSee('INV-2026-00001')->assertSee('No credit note was made');
        // It can still be emptied when its time is over.
        Setting::put('shop.documents.years', 1);
        $this->travel(3)->years();
        $this->artisan('shop:papers')->assertSuccessful();
        $this->assertNull(DB::table('shop_documents')->where('id', $paper->id)->value('content'));
    }
}
