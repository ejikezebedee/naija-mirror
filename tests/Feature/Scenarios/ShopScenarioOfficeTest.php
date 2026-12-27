<?php

namespace Tests\Feature\Scenarios;

use App\Enums\Role;
use App\Mail\ShopCompanyNews;
use App\Mail\ShopReceipt;
use App\Models\CustomerAddress;
use App\Models\PaymentAttempt;
use App\Models\ShopBooking;
use App\Models\ShopCompany;
use App\Models\ShopOrder;
use App\Models\ShopPriceList;
use App\Models\ShopQuote;
use App\Models\ShopRefund;
use App\Models\ShopTicket;
use App\Services\Shop\Finance\Ledger;
use App\Services\Shop\Wholesale\Pieces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlaysShop;
use Tests\Support\PlaysSuppliers;
use Tests\TestCase;

/** Section 41, the office: private data, rights, the books of a day, and companies. SIMULATION: see Tests\Support\PlaysShop. */
class ShopScenarioOfficeTest extends TestCase
{
    use PlaysShop, PlaysSuppliers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensShop();
    }

    public function test_e2e_020_a_buyer_has_the_account_deleted(): void
    {
        $shirt = $this->sellsShirt();
        $this->buyer('ben');
        $other = $this->buysNow($shirt, 'L', 1, ['email' => 'ben@example.com', 'name' => 'Ben Eze']);
        $this->pays($other);
        $this->buyer()->signsIn();
        $order = $this->buysNow($shirt, 'M');
        $this->pays($order);
        $this->post('/reader/addresses', self::HOME)->assertSessionHasNoErrors();
        $this->post('/shop/order/'.$order->uuid.'/question', ['subject' => 'Where is it?', 'message' => 'Example secret words.', 'form' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->puts($shirt, 'L')->assertSessionHasNoErrors();

        // First a copy of everything, then the deletion, which wants a yes.
        $copy = (string) $this->get('/reader/data')->assertOk()->streamedContent();
        foreach ([$order->number(), '1 Example Street', 'Example secret words.'] as $mine) {
            $this->assertStringContainsString($mine, $copy);
        }
        $this->assertStringNotContainsString('Ben Eze', $copy);
        $this->delete('/reader')->assertSessionHasErrorsIn('account', 'sure');
        $this->assertSame(1, CustomerAddress::query()->count());
        $this->delete('/reader', ['sure' => '1'])->assertRedirect(route('home'))->assertSessionMissing('reader_hash');
        $this->assertSame([0, 0, 0], [CustomerAddress::query()->count(), DB::table('reader_profiles')->count(), DB::table('customer_baskets')->count()]);
        $this->assertStringNotContainsString('Example secret words.', (string) json_encode(ShopTicket::query()->with('messages')->get()));
        $this->get('/reader')->assertOk()->assertDontSee($order->number());

        // What was paid stays in the books, and the parcel can still leave.
        $this->office(Role::WarehouseManager)->get(route('admin.shop.order', $order))->assertOk()->assertSee('1 Example Street');
        $this->packs($order, [$order->items()->sole()->id => 1])->assertSessionHasNoErrors();
        $this->hour();
        $this->assertSame(['paid', 'sent', -1800000], [$order->refresh()->status, $order->shipping_state, $this->books()['sales']]);

        // 13 months later the name and the address go by themselves. The money stays.
        $this->travelTo(Carbon::parse('2028-01-09 10:00', 'UTC'));
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertNotNull($order->refresh()->delivery, 'one day before');
        $this->night();
        $this->night();
        $this->assertSame([null, null, 1100000, 'paid'], [$order->refresh()->delivery, $order->billing, $order->amount_minor, $order->status]);
        $this->office()->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('1 Example Street');
        $this->assertSame(-1800000, $this->books()['sales']);
    }

    public function test_e2e_021_people_try_what_their_work_does_not_allow(): void
    {
        $shirt = $this->sellsShirt();
        $maker = $this->supplier('Example Printers');
        $order = $this->buyer()->buysNow($shirt, 'M');
        $this->pays($order);
        $line = $order->items()->sole()->id;
        $this->hour();
        $kept = fn (): array => [$order->refresh()->only(['status', 'shipping_state', 'amount_minor', 'sent_at']), $this->left($shirt), $shirt->refresh()->price_minor, ShopRefund::query()->count(), ShopBooking::query()->count(), DB::table('settings')->orderBy('key')->pluck('value', 'key')->all(), $order->shipments()->count()];
        $before = $kept();

        $tries = [
            'refund' => fn () => $this->post(route('admin.shop.refunds.ask', $order), ['reason' => 'Example', 'key' => (string) Str::uuid()]),
            'write a refund down' => fn () => $this->post(route('admin.shop.order.refunded', $order), ['sure' => '1']),
            'send' => fn () => $this->post(route('admin.shop.parcel.store', $order), ['pieces' => [$line => 1], 'do' => 'send', 'form' => (string) Str::uuid()]),
            'price' => fn () => $this->put(route('admin.shop.update', $shirt), ['name' => 'Example shirt', 'type' => 'clothing', 'prices' => ['NGN' => '1'], 'sizes' => 'M: 5', 'published' => '1']),
            'settings' => fn () => $this->put(route('admin.shop.settings'), ['delivery' => ['home' => ['NGN' => '1']], 'notify' => 'thief@example.org']),
            'switches' => fn () => $this->put(route('admin.shop.switches'), ['switches' => ['orders' => '0']]),
            'close a month' => fn () => $this->post(route('admin.shop.books.close'), ['month' => '2026-11', 'sure' => '1']),
            'seller' => fn () => $this->put(route('admin.shop.seller.save'), ['name' => 'Somebody else'] + self::SELLER),
        ];
        $may = [
            'warehouse_manager' => ['send'], 'customer_support' => [], 'auditor' => [], 'product_manager' => ['price'], 'production_manager' => [],
            'editor' => [], 'finance_manager' => ['refund', 'write a refund down', 'close a month'],
        ];
        foreach ($may as $role => $allowed) {
            foreach (array_diff_key($tries, array_flip($allowed)) as $what => $try) {
                $this->office(Role::from($role));
                $this->assertSame(403, $try()->getStatusCode(), "{$role}: {$what}");
            }
        }
        // The supplier's person and a buyer reach no office page at all.
        $this->maker($maker)->get(route('admin.shop.order', $order))->assertForbidden();
        foreach ($tries as $what => $try) {
            $this->maker($maker);
            $this->assertSame(403, $try()->getStatusCode(), "supplier: {$what}");
            $this->buyer();
            $try()->assertRedirect(route('login'));
        }
        $this->assertSame($before, $kept(), 'nothing of all this happened');
        // Who may not see the buyer does not see the buyer.
        $this->office(Role::ProductionManager)->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('Ada Obi')->assertDontSee('₦11,000');
        $this->office(Role::ProductManager)->get(route('admin.shop.orders'))->assertForbidden();
        $this->office(Role::CustomerSupport)->get(route('admin.shop.books'))->assertForbidden();

        // The one whose work it is does it, and the log says who.
        $this->office(Role::WarehouseManager);
        $tries['send']()->assertSessionHasNoErrors();
        $this->assertSame('sent', $order->refresh()->shipping_state);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.parcel_sent', 'user_id' => $this->person(Role::WarehouseManager)->id]);
    }

    public function test_e2e_030_the_money_of_a_day_is_checked(): void
    {
        $shirt = $this->sellsShirt("M: 9\nL: 9");
        $told = $this->buyer()->buysNow($shirt, 'M');
        $this->pays($told);
        // Ben paid, but Paystack's message never came and he closed the browser. Eve only looked at the payment page.
        $silent = $this->buyer('ben')->buysNow($shirt, 'M', 2, ['email' => 'ben@example.com']);
        $this->opens($silent)->assertRedirectContains('https://checkout.paystack.com/');
        $this->atPaystack($silent, 'success');
        $looked = $this->buyer('eve')->buysNow($shirt, 'L', 1, ['email' => 'eve@example.com']);
        $this->leaves($looked);
        $part = $this->refunds($told, '1000');
        $this->assertSame('pending', $silent->refresh()->status);

        $this->night();
        $this->assertSame(['paid', 'pending', 'done'], [$silent->refresh()->status, $looked->refresh()->status, $part->state]);
        $this->assertMails(1, ShopReceipt::class, 'ben@example.com');
        $day = $this->books();
        // 11,000 and 20,000 came in, 1,000 went back, and Paystack kept 145 twice.
        $this->assertSame([2971000, 29000, 100000, -2700000], [$day['paystack'], $day['fees'], $day['refunds'], $day['sales']]);
        $bookings = ShopBooking::query()->count();
        $this->night();
        $this->assertSame([$day, $bookings], [$this->books(), ShopBooking::query()->count()], 'a second night writes nothing twice');
        $this->assertMails(1, ShopReceipt::class, 'ben@example.com');

        // The finance manager writes down what arrived at the bank, and lays Paystack's list beside the books.
        $this->office(Role::FinanceManager)->post(route('admin.shop.books.costs.store'), ['form' => (string) Str::uuid(), 'kind' => 'payout', 'day' => '2026-12-12', 'currency' => 'NGN', 'amount' => '29710'])->assertSessionHasNoErrors();
        $reference = fn (ShopOrder $o) => PaymentAttempt::query()->where('order_id', $o->id)->sole()->reference;
        $list = "Kind,Day,Reference,Currency,Amount,Fee\npayment,2026-12-10,{$reference($told)},NGN,11000.00,145.00\npayment,2026-12-10,{$reference($silent)},NGN,20000.00,145.00\nrefund,2026-12-10,{$reference($told)},NGN,1000.00,\npayout,2026-12-12,,NGN,29710.00,\n";
        $compare = fn (string $table) => $this->post(route('admin.shop.books.compared'), ['table' => UploadedFile::fake()->createWithContent('list.csv', $table)])->assertOk();
        $compare($list)->assertSee('4 lines are the same here')->assertSee('Everything agrees.');
        $compare(str_replace('20000.00', '19000.00', $list))->assertSee('Here the amount is ₦20,000')->assertDontSee('Everything agrees.');
        $this->hour();
        $this->assertSame([2971000, false], [$this->books()['bank'], isset($this->books()['paystack'])], 'everything of Paystack is at the bank');

        // The month is closed. What comes later stands in the next one.
        $this->travelTo(Carbon::parse('2027-01-03 10:00', 'UTC'));
        $this->office(Role::FinanceManager)->post(route('admin.shop.books.close'), ['month' => '2026-12', 'sure' => '1'])->assertSessionHasNoErrors();
        $month = fn (string $first): array => app(Ledger::class)->sums(Carbon::parse($first), Carbon::parse($first)->endOfMonth())['NGN'];
        $december = $month('2026-12-01');
        $this->refunds($silent, '500');
        $this->night();
        $this->assertSame($december, $month('2026-12-01'), 'a closed month stays as it is');
        $this->assertSame(50000, $month('2027-01-01')['refunds']);
    }

    public function test_e2e_038_a_company_asks_for_an_offer_and_buys(): void
    {
        $shirt = $this->sellsShirt("M: 200\nL: 5");
        $this->office()->put(route('admin.shop.wholesale.words'), ['words' => 'Example words for companies.'])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.price-list.store'), ['name' => 'Example prices'])->assertSessionHasNoErrors();
        $prices = ShopPriceList::query()->sole();
        $this->post(route('admin.shop.price-list.price', $prices), ['product' => $shirt->id, 'currency' => 'NGN', 'from_quantity' => 10, 'price' => '8000'])->assertSessionHasNoErrors();

        $this->buyer()->signsIn();
        $ask = ['company' => 'Example Ltd', 'registration_number' => 'EX-1', 'tax_number' => 'TAX 1', 'words' => 'Example words about uniforms.', 'email' => 'ada@example.com'] + self::HOME;
        $this->post('/wholesale', $ask)->assertSessionHasNoErrors();
        $company = ShopCompany::query()->sole();
        $wish = ['pieces' => [$shirt->id => [Pieces::key('M') => 100]], 'currency' => 'NGN', 'words' => 'With our logo, please.'];
        $this->post('/wholesale/quotes', $wish)->assertNotFound();
        $this->office()->put(route('admin.shop.company.decide', $company), ['do' => 'accept', 'price_list' => $prices->id, 'manager' => $this->person(Role::Owner)->id, 'answer' => 'Welcome.'])->assertSessionHasNoErrors();

        $this->buyer()->post('/wholesale/quotes', $wish)->assertSessionHasNoErrors();
        $quote = ShopQuote::query()->sole();
        $at = '/wholesale/quotes/'.$quote->uuid;
        $this->post($at, self::HOME)->assertSessionHasErrors('quote');
        $line = $quote->lines()->sole()->id;
        $this->office()->get(route('admin.shop.quote', $quote))->assertOk()->assertSee('With our logo, please.');
        $offer = ['do' => 'offer', 'prices' => [$line => '7000'], 'valid_until' => now()->addDays(10)->toDateString(), 'answer' => 'Example offer.'];
        $this->put(route('admin.shop.quote.offer', $quote), $offer)->assertSessionHasNoErrors();
        $this->assertMails(2, ShopCompanyNews::class, 'ada@example.com');

        // Nobody else sees the offer. The company orders it once, at the price of the offer.
        $this->buyer('eve')->signsIn('eve@example.com');
        $this->get($at)->assertNotFound();
        $this->buyer()->get($at)->assertOk()->assertSee('₦7,000')->assertSee('Example offer.');
        foreach ([1, 2] as $press) {
            $this->post($at, self::HOME + ['po_number' => 'PO-78'])->assertSessionHasNoErrors();
        }
        $order = ShopOrder::query()->sole();
        $this->assertSame([70000000, 70200000, 'Example Ltd'], [$order->items_minor, $order->amount_minor, $order->billing['company']]);
        $this->office()->put(route('admin.shop.quote.offer', $quote), ['prices' => [$line => '1']] + $offer)->assertSessionHasErrors('do');
        $this->buyer()->pays($order);
        $this->packs($order, [$order->items()->sole()->id => 100])->assertSessionHasNoErrors();
        $this->hour();
        $this->night();
        $this->assertSame(['paid', 'sent', 100, ['invoice'], ShopQuote::ORDERED], [$order->refresh()->status, $order->shipping_state, $this->left($shirt), $this->papers($order), $quote->refresh()->status]);
        $this->assertSame([-70000000, 70185500], [$this->books()['sales'], $this->books()['paystack']]);
        $this->assertSame(900000, $shirt->refresh()->price_minor, 'the price in the shop stays');
        $this->buyer()->get('/wholesale')->assertOk()->assertSee($order->number())->assertSee('PO-78');
        $this->assertStringContainsString('702000.00', $this->get('/wholesale/statement')->assertOk()->streamedContent());
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
    }
}
