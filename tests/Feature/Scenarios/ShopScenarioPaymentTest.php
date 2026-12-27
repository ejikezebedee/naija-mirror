<?php

namespace Tests\Feature\Scenarios;

use App\Enums\Role;
use App\Mail\ShopMoneyAlert;
use App\Mail\ShopReceipt;
use App\Mail\ShopRefunded;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\StockHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\PlaysShop;
use Tests\TestCase;

/** Section 41, paying: what goes wrong between the shop, the buyer and the payment company. SIMULATION: see Tests\Support\PlaysShop. */
class ShopScenarioPaymentTest extends TestCase
{
    use PlaysShop, RefreshDatabase;

    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->opensShop();
        $this->shirt = $this->sellsShirt();
    }

    public function test_e2e_004_a_buyer_pays_the_same_order_twice(): void
    {
        $this->buyer();
        $order = $this->buysNow($this->shirt, 'M');
        // Twice on the button of the cart, twice on the button to pay: one order and one payment.
        $this->orders()->assertRedirect('/shop/order/'.$order->uuid);
        $first = $this->opens($order)->headers->get('Location');
        $this->assertSame($first, $this->opens($order)->headers->get('Location'));
        $this->assertSame([1, 1], [ShopOrder::query()->count(), $this->asked('POST', '/transaction/initialize')]);

        // The card is declined, a second page opens, and then the buyer pays on both.
        $this->atPaystack($order, 'failed');
        $this->opens($order)->assertRedirect($first.'-2');
        foreach ([$this->atPaystack($order, 'success', [], 2), $this->atPaystack($order)] as $reference) {
            $this->notice('charge.success', ['reference' => $reference])->assertOk();
        }
        $this->assertSame(['paid', 4], [$order->refresh()->status, $this->left($this->shirt)]);
        $this->assertMails(1, ShopReceipt::class);
        $this->assertMails(1, ShopMoneyAlert::class, 'office@example.org');
        $this->hour();
        $this->assertSame([-1100000, 2171000], [$this->books()['buyers_due'], $this->books()['paystack']], 'the second payment is owed to the buyer, it is not a sale');

        // The office gives the second payment back. The order stays paid, and nothing goes back into the stock.
        $extra = $order->attempts()->where('state', 'extra')->sole();
        $this->office()->get(route('admin.shop.payments'))->assertOk()->assertSee('Paid twice');
        $refund = $this->refunds($order, null, ['payment' => $extra->id]);
        $this->hour();
        $this->night();
        $this->assertSame([1100000, true, 'done'], [$refund->amount_minor, $refund->extra, $refund->state]);
        $this->assertSame(['paid', 4, ['invoice']], [$order->refresh()->status, $this->left($this->shirt), $this->papers($order)]);
        $this->assertArrayNotHasKey('buyers_due', $this->books());
        $this->assertSame([-900000, 1071000], [$this->books()['sales'], $this->books()['paystack']], 'one sale; Paystack keeps both fees');
        $this->assertMails(1, ShopRefunded::class, 'ada@example.com');
    }

    public function test_e2e_005_two_buyers_want_the_last_one(): void
    {
        $last = $this->sellsShirt('M: 1', ['name' => 'Last shirt']);
        $ada = $this->buyer()->buysNow($last, 'M');
        $ben = $this->buyer('ben')->buysNow($last, 'M', 1, ['email' => 'ben@example.com']);
        $this->buyer()->leaves($ada);
        $this->buyer('ben')->opens($ben)->assertRedirect('/shop/order/'.$ben->uuid)->assertSessionHas('payment', fn (string $said) => str_contains($said, 'Someone else is paying for the last one now'));
        $this->assertSame(0, $ben->attempts()->count(), 'Paystack was never asked, so nothing can be charged');

        // Ada stays away, so half an hour later it is for Ben.
        $this->travel(31)->minutes();
        $this->pays($ben);
        $this->assertSame(['paid', false, 0], [$ben->status, $ben->oversold, $this->left($last)]);

        // Ada pays after all, on the page she still had open. Her money is not lost, and nobody gets the same shirt twice.
        $this->notice('charge.success', ['reference' => $this->atPaystack($ada)])->assertOk();
        $this->assertSame(['paid', true, 0], [$ada->refresh()->status, $ada->oversold, $this->left($last)]);
        $this->office(Role::StoreManager)->get(route('admin.shop.order', $ada))->assertOk()->assertSee('You sold more than you had left');
        $this->hour();
        $this->refunds($ada, null, ['put_back' => '1']);
        $this->hour();
        $this->assertSame(['refunded', 'paid', 0], [$ada->refresh()->status, $ben->refresh()->status, $this->left($last)], 'the one that never was there does not come back');
        $this->assertSame([['invoice', 'cancellation'], ['invoice']], [$this->papers($ada), $this->papers($ben)]);
        $this->assertSame([-1800000, 1100000], [$this->books()['sales'], $this->books()['refunds']]);
        $this->assertMails(1, ShopRefunded::class, 'ada@example.com');
        $this->assertMails(0, ShopRefunded::class, 'ben@example.com');
    }

    public function test_e2e_006_a_payment_fails_and_the_buyer_tries_again(): void
    {
        $this->buyer();
        $order = $this->buysNow($this->shirt, 'M', 2);
        $this->opens($order)->assertRedirectContains('checkout.paystack.com');
        $this->atPaystack($order, 'failed', ['fees' => null]);
        $this->get('/shop/paid/'.$order->uuid)->assertRedirect('/shop/order/'.$order->uuid)->assertSessionHas('payment');
        $this->get('/shop/order/'.$order->uuid)->assertOk()->assertSee(route('shop.pay', $order->uuid))->assertDontSee('Thank you');
        $this->hour();
        $this->assertSame(['pending', 5, [], []], [$order->refresh()->status, $this->left($this->shirt), $this->papers($order), $this->books()]);
        $this->assertMails(0, ShopReceipt::class);
        $this->office()->get(route('admin.shop.orders'))->assertOk()->assertDontSee($order->number());

        // The same order, with a new payment. The declined one is never counted.
        $this->buyer();
        $this->pays($order, 2);
        $this->hour();
        $this->assertSame([['failed', 'paid'], 'paid', 3, 1985500], [$order->attempts()->orderBy('number')->pluck('state')->all(), $order->status, $this->left($this->shirt), $this->books()['paystack']]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
    }

    public function test_e2e_007_the_buyer_pays_and_closes_the_browser(): void
    {
        $this->buyer();
        $order = $this->buysNow($this->shirt, 'M');
        $this->opens($order);
        $reference = $this->atPaystack($order);
        // Nobody comes back to the shop. Paystack's message does it all.
        $this->turn('nobody')->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->assertSame(['paid', 4], [$order->refresh()->status, $this->left($this->shirt)]);
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
        $this->assertStringContainsString('/shop/order/'.$order->uuid, \Illuminate\Support\Facades\Mail::sent(ShopReceipt::class)->sole()->render(), 'the email leads back to the order');

        // The next one: Paystack's message gets lost as well. The hourly check asks and finds the money.
        $lost = $this->buyer('ben')->buysNow($this->shirt, 'L', 1, ['email' => 'ben@example.com']);
        $this->opens($lost);
        $this->atPaystack($lost);
        $this->hour();
        $this->assertSame(['paid', 4], [$lost->refresh()->status, $this->left($this->shirt, 'L')]);
        $this->assertMails(1, ShopReceipt::class, 'ben@example.com');
        $this->hour();
        $this->assertMails(2, ShopReceipt::class);
        $this->assertSame([2171000, ['invoice'], ['invoice']], [$this->books()['paystack'], $this->papers($order), $this->papers($lost)]);
        $this->buyer()->get('/cart')->assertSee('Your cart is empty');
    }

    public function test_e2e_008_the_message_about_a_payment_comes_twice(): void
    {
        $this->buyer();
        $order = $this->buysNow($this->shirt, 'M', 2);
        $this->opens($order);
        $reference = $this->atPaystack($order);
        $forged = (string) json_encode(['event' => 'charge.success', 'data' => ['reference' => $reference]]);
        $this->call('POST', '/notices/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => 'nonsense', 'CONTENT_TYPE' => 'application/json'], $forged)->assertUnauthorized();
        $this->assertSame('pending', $order->refresh()->status);

        foreach (range(1, 3) as $time) {
            $this->notice('charge.success', ['reference' => $reference])->assertOk();
        }
        $this->hour();
        $this->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->hour();
        $this->assertSame(['paid', 3, 1], [$order->refresh()->status, $this->left($this->shirt), $order->attempts()->count()]);
        $this->assertSame(['placed', 'pay_opened', 'paid', 'receipt'], $order->events()->pluck('event')->all());
        $this->assertSame([['invoice'], -1800000, 1985500], [$this->papers($order), $this->books()['sales'], $this->books()['paystack']]);
        $this->assertMails(1, ShopReceipt::class);
        $this->assertMails(0, ShopMoneyAlert::class);
    }

    public function test_e2e_009_the_message_about_a_payment_comes_a_day_later(): void
    {
        $this->buyer();
        $order = $this->buysNow($this->shirt, 'M');
        $this->opens($order);
        // A bank transfer takes its time.
        $reference = $this->atPaystack($order, 'pending', ['fees' => null]);
        $this->get('/shop/paid/'.$order->uuid)->assertSessionHas('payment', fn (string $said) => str_contains($said, 'If you paid, do not pay again'));
        $this->hour();
        $this->night();
        $this->assertSame(['pending', 5, []], [$order->refresh()->status, $this->left($this->shirt), StockHold::query()->where('until', '>', now())->pluck('id')->all()]);
        $this->assertSame([], $this->books());
        $this->assertMails(0, ShopReceipt::class);

        $this->atPaystack($order);
        $this->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->hour();
        $this->assertSame(['paid', 4, ['invoice'], 1085500], [$order->refresh()->status, $this->left($this->shirt), $this->papers($order), $this->books()['paystack']]);
        $this->buyer()->get('/shop/order/'.$order->uuid)->assertOk()->assertSee('Thank you');
        $this->assertMails(1, ShopReceipt::class, 'ada@example.com');
    }

    public function test_e2e_018_a_code_ends_while_the_buyer_is_at_the_checkout(): void
    {
        $this->office()->post(route('admin.shop.discounts.store'), ['name' => 'Example week', 'code' => 'WEEK10', 'kind' => 'percent', 'percent' => 10, 'scope' => 'all', 'ends_at' => '2026-12-10 10:30', 'active' => '1'])->assertSessionHasNoErrors();
        // Both order in time. Ada opens the payment page in time too, Ben makes a coffee first.
        $ada = $this->buyer()->buysNow($this->shirt, 'M', 2, ['code' => 'WEEK10']);
        $ben = $this->buyer('ben')->buysNow($this->shirt, 'L', 2, ['email' => 'ben@example.com', 'code' => 'week10']);
        $this->assertSame([180000, 1820000, 1820000], [$ada->discount_minor, $ada->amount_minor, $ben->amount_minor]);
        $this->travel(20)->minutes();
        $this->buyer()->opens($ada)->assertRedirectContains('checkout.paystack.com');
        $this->travel(15)->minutes();

        $this->paysThere($ada);
        $this->assertSame(['paid', 1820000], [$ada->status, $ada->amount_minor], 'she was shown this price on the payment page');
        $this->buyer('ben')->opens($ben)->assertRedirect('/shop/order/'.$ben->uuid)->assertSessionHas('payment', fn (string $said) => str_contains($said, 'is no longer valid. Nothing was charged.'));
        $this->assertSame(0, $ben->attempts()->count());

        // His cart is still there. With the old code he is told, without it he pays the usual price.
        $this->get('/cart')->assertOk()->assertSee('Example shirt');
        $this->orders(['email' => 'ben@example.com', 'code' => 'WEEK10'])->assertSessionHasErrors('code');
        $this->orders(['email' => 'ben@example.com', 'code' => ''])->assertSessionHasNoErrors();
        $again = ShopOrder::query()->latest('id')->firstOrFail();
        $this->pays($again);
        $this->hour();
        $this->assertSame([2000000, 0, 3], [$again->amount_minor, $again->discount_minor, $this->left($this->shirt, 'L')]);
        $this->assertSame(['pending', []], [$ben->refresh()->status, $this->papers($ben)]);
        $this->assertSame([180000, -3600000, 3791000], [$this->books()['discounts'], $this->books()['sales'], $this->books()['paystack']]);
        $this->office()->get(route('admin.shop.order', $ada))->assertOk()->assertSee('WEEK10')->assertSee('₦1,800');
    }

    public function test_e2e_028_the_bank_of_a_buyer_takes_the_money_back(): void
    {
        $order = $this->buyer()->buysNow($this->shirt, 'M');
        $this->pays($order);
        $this->hour();
        $try = $order->attempts()->sole();
        $this->disputes[(int) $try->provider_id] = ['id' => 5, 'status' => 'awaiting-merchant-feedback', 'dueAt' => now()->addDays(7)->toIso8601ZuluString()];
        foreach ([1, 2] as $time) {
            $this->notice('charge.dispute.create', ['transaction' => ['reference' => $try->reference]])->assertOk();
        }
        $this->assertMails(1, ShopMoneyAlert::class, 'office@example.org');
        $this->office(Role::FinanceManager)->get(route('admin.shop.payments'))->assertOk()->assertSee('questions this payment');
        $this->get(route('admin.shop.books.missing'))->assertOk()->assertSee('still open');

        $this->disputes[(int) $try->provider_id]['status'] = 'resolved';
        $this->notice('charge.dispute.resolve', ['transaction' => ['reference' => $try->reference]])->assertOk();
        $this->hour();
        $this->assertSame(1085500, $this->books()['paystack'], 'the site does not guess how it ended');
        // The office reads at Paystack that the bank took the money, and writes it down. Two clicks are one booking.
        $form = (string) Str::uuid();
        foreach ([1, 2] as $time) {
            $this->office(Role::FinanceManager)->post(route('admin.shop.books.costs.store'), ['form' => $form, 'kind' => 'chargeback', 'day' => now()->toDateString(), 'currency' => 'NGN', 'amount' => '11000', 'order' => $order->number()])->assertSessionHasNoErrors();
        }
        $this->hour();
        $this->night();
        $this->assertSame([1100000, -14500], [$this->books()['chargebacks'], $this->books()['paystack']]);
        $this->get(route('admin.shop.books.missing'))->assertOk()->assertDontSee('questions this payment')->assertDontSee('The bank took nothing');
        $this->assertSame(['paid', 4, ['invoice']], [$order->refresh()->status, $this->left($this->shirt), $this->papers($order)]);
        $this->assertSame([1, 1], [$order->events()->where('event', 'disputed')->count(), $order->events()->where('event', 'dispute_closed')->count()]);
        $this->assertMails(0, ShopRefunded::class);
    }

    public function test_e2e_039_the_office_changes_a_price_while_a_buyer_is_at_the_checkout(): void
    {
        $this->buyer('ben')->puts($this->shirt, 'M')->assertSessionHasNoErrors();
        $this->get('/cart')->assertSee('₦9,000');
        $ada = $this->buyer()->buysNow($this->shirt, 'M');
        $this->opens($ada)->assertRedirectContains('checkout.paystack.com');

        $this->office()->put(route('admin.shop.update', $this->shirt), ['name' => 'Example shirt', 'type' => 'clothing', 'prices' => ['NGN' => '12000'], 'sizes' => "M: 5\nL: 5", 'sizes_were' => "M: 5\nL: 5", 'published' => '1'])->assertSessionHasNoErrors();

        // Ada ordered at the old price and pays exactly that. Ben only had it in his cart: he sees the new one before he orders.
        $this->buyer()->paysThere($ada);
        $this->assertSame(['paid', 1100000, 900000], [$ada->status, $ada->amount_minor, $ada->items()->sole()->unit_minor]);
        $this->buyer('ben')->get('/cart')->assertOk()->assertSee('₦12,000')->assertSee('₦14,000')->assertDontSee('₦11,000');
        // A price that the browser sends is never read.
        $this->orders(['email' => 'ben@example.com', 'price' => '1', 'unit_minor' => '1', 'amount_minor' => '1'])->assertSessionHasNoErrors();
        $ben = ShopOrder::query()->latest('id')->firstOrFail();
        $this->pays($ben);
        $this->assertSame(['paid', 1400000], [$ben->status, $ben->amount_minor]);

        // The same amount for the old price would not pay the new order.
        $eve = $this->buyer('eve')->buysNow($this->shirt, 'L', 1, ['email' => 'eve@example.com']);
        $this->opens($eve);
        $this->atPaystack($eve, 'success', ['amount' => 1100000, 'requested_amount' => 1100000]);
        $this->get('/shop/paid/'.$eve->uuid)->assertSessionHas('payment');
        $this->assertSame(['pending', 5, 3], [$eve->refresh()->status, $this->left($this->shirt, 'L'), $this->left($this->shirt)]);
        $this->assertMails(1, ShopMoneyAlert::class);
        $this->artisan('shop:books')->assertSuccessful();
        $this->assertSame([-2100000, 2471000], [$this->books()['sales'], $this->books()['paystack']]);
    }
}
