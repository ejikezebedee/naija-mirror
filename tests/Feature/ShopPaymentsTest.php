<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopMoneyAlert;
use App\Mail\ShopReceipt;
use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Services\Shop\ShopCheckout;
use App\Support\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakePaystackShop;
use Tests\TestCase;

/** Commerce milestone 10: every try to pay an order, and what happens when answers come late, twice or not at all. SIMULATION. */
class ShopPaymentsTest extends TestCase
{
    use FakePaystackShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
        Setting::put('shop.notify_email', 'owner@example.org');
    }

    /** @return list<array{int, string}> */
    private function tries(ShopOrder $order): array
    {
        return $order->attempts()->get()->map(fn (PaymentAttempt $a) => [$a->number, $a->state])->all();
    }

    public function test_a_payment_is_kept_with_its_way_fee_and_number(): void
    {
        $order = $this->paidOrder();
        $try = $order->attempts()->sole();
        $this->assertSame([1, PaymentAttempt::PAID, 'nms-'.$order->uuid, 300000, 'NGN', 'card', 14500, (string) (9001 + $order->id * 10)],
            [$try->number, $try->state, $try->reference, $try->amount_minor, $try->currency, $try->channel, $try->fee_minor, $try->provider_id]);
        $this->assertNotNull($try->paid_at);
    }

    public function test_after_a_declined_payment_the_buyer_gets_a_new_one_and_only_then(): void
    {
        $order = $this->buys();
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        foreach (['abandoned', 'ongoing', 'pending', 'something-new'] as $status) {
            $this->atPaystack($order, $status);
            $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        }
        $this->assertSame(1, $this->asked('POST', '/transaction/initialize'));

        $this->atPaystack($order, 'failed');
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid.'-2');
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid.'-2');
        $this->assertSame([[1, 'failed'], [2, 'open']], $this->tries($order));
        $this->assertSame(['placed', 'pay_opened', 'pay_again'], $order->events()->pluck('event')->all());

        $this->atPaystack($order, 'success', [], 2);
        $this->get('/shop/paid/'.$order->uuid)->assertSessionMissing('payment');
        $this->assertSame(['paid', 'nms-'.$order->uuid.'-2'], [$order->refresh()->status, $order->provider_reference]);
        Mail::assertSent(ShopReceipt::class, 1);
    }

    public function test_no_new_payment_while_paystack_does_not_answer_or_the_owner_switched_it_off(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->down = true;
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        $this->down = false;
        $this->atPaystack($order, 'failed');
        Setting::put('shop.switch.retries', false);
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        $this->assertSame(1, $order->attempts()->count());
    }

    public function test_no_new_payment_when_this_question_got_no_answer_although_the_last_one_said_failed(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->get('/shop/paid/'.$order->uuid);
        $this->assertSame([[1, 'failed']], $this->tries($order));
        // The buyer paid on the old page after all, and the question about it gets no answer.
        $this->payments = [];
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        $this->assertSame([[1, 'failed']], $this->tries($order));
        // The same with a second page that never opened in between.
        $this->atPaystack($order, 'failed');
        PaymentAttempt::query()->create(['order_id' => $order->id, 'number' => 2, 'provider' => 'paystack', 'reference' => 'nms-'.$order->uuid.'-2', 'state' => PaymentAttempt::UNOPENED, 'amount_minor' => 300000, 'currency' => 'NGN']);
        $this->payments = [];
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        $this->assertSame(1, $this->asked('POST', '/transaction/initialize'));
    }

    public function test_an_order_paid_while_the_question_was_asked_opens_no_new_payment(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $this->atPaystack($order, 'failed', [], 2);
        $first = $this->atPaystack($order);
        $done = false;
        Event::listen(RequestSending::class, function (RequestSending $event) use (&$done, $first): void {
            if (! $done && str_contains($event->request->url(), 'verify') && str_ends_with($event->request->url(), '-2')) {
                $done = true;
                app(ShopCheckout::class)->charged($first);
            }
        });
        $this->opens($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->assertSame([[1, 'paid'], [2, 'failed']], $this->tries($order));
    }

    public function test_an_order_paid_just_after_its_page_was_asked_about_opens_no_new_payment(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $first = $this->atPaystack($order, 'failed');
        $this->opens($order);
        $second = $this->atPaystack($order, 'failed', [], 2);
        // The second page said "failed" a moment ago; while the first is asked about, the buyer pays on the second.
        $done = false;
        Event::listen(RequestSending::class, function (RequestSending $event) use (&$done, $order, $first, $second): void {
            if (! $done && str_ends_with($event->request->url(), $first)) {
                $done = true;
                $this->atPaystack($order, 'success', [], 2);
                app(ShopCheckout::class)->charged($second);
            }
        });
        $this->opens($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->assertSame([[1, 'failed'], [2, 'paid']], $this->tries($order));
        $this->assertSame(2, $this->asked('POST', '/transaction/initialize'));
    }

    public function test_an_order_paid_on_an_older_page_opens_no_new_payment(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $this->atPaystack($order, 'failed', [], 2);
        $this->atPaystack($order);
        $this->opens($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->assertSame([[1, 'paid'], [2, 'failed']], $this->tries($order));
    }

    public function test_with_new_tries_switched_off_ordering_again_gives_a_new_order(): void
    {
        Setting::put('shop.switch.retries', false);
        $order = $this->buys();
        $this->opens($order);
        $this->assertTrue($this->buys()->is($order), 'an open payment is used again');
        $this->atPaystack($order, 'failed');
        $this->get('/shop/paid/'.$order->uuid);
        $again = $this->buys();
        $this->assertFalse($again->is($order));
        $this->opens($again)->assertRedirect('https://checkout.paystack.com/nms-'.$again->uuid);
    }

    public function test_an_order_paid_while_the_older_release_ran_shows_its_payment_as_paid(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $reference = $this->atPaystack($order);
        ShopOrder::query()->whereKey($order->id)->update(['status' => 'paid', 'provider_reference' => $reference, 'paid_at' => now()]);
        $this->travel(10)->minutes();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame([[1, 'paid']], $this->tries($order));
        $this->assertSame(0, $order->events()->where('event', 'paid_twice')->count());
    }

    public function test_an_auditor_reads_and_presses_nothing(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order);
        $try = $order->attempts()->sole();
        $this->signIn($this->staff(Role::Auditor))->get(route('admin.shop.payments'))->assertOk()->assertDontSee('Ask Paystack now');
        $this->post(route('admin.shop.payments.check', $try))->assertForbidden();
        $this->assertFalse($order->refresh()->isPaid());
        $this->signIn($this->staff(Role::FinanceManager))->get(route('admin.shop.payments'))->assertSee('Ask Paystack now');
    }

    public function test_the_log_names_the_order_and_never_its_secret_address(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $said = [];
        $ask = function () use ($order, &$said): void {
            try {
                app(ShopCheckout::class)->charged('nms-'.$order->uuid);
            } catch (\Throwable $e) {
                for (; $e !== null; $e = $e->getPrevious()) {
                    $said[] = $e->getMessage();
                }
            }
        };
        $this->down = true;
        $ask();
        $this->down = false;
        $this->atPaystack($order, 'success', ['amount' => 5, 'requested_amount' => 5]);
        $ask();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn ($request) => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Timed out for '.$request->url()));
        $ask();
        $this->assertCount(3, $said);
        foreach ($said as $message) {
            $this->assertStringContainsString($order->number(), $message);
            $this->assertStringNotContainsString(substr($order->uuid, 9), $message);
        }
        $order->delete();
        $this->expectExceptionMessage($order->number());
        app(ShopCheckout::class)->charged('nms-'.$order->uuid);
    }

    public function test_somebody_who_paid_already_is_not_sent_to_pay_again(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order);
        $this->opens($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->assertTrue($order->refresh()->isPaid());
        $this->assertSame(1, $this->asked('POST', '/transaction/initialize'));
    }

    public function test_a_page_that_did_not_open_is_tried_under_a_new_number(): void
    {
        $order = $this->buys();
        $this->down = true;
        $this->opens($order)->assertRedirect(route('shop.order', $order->uuid));
        $this->down = false;
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid.'-2');
        $this->assertSame([[1, 'unopened'], [2, 'open']], $this->tries($order));
    }

    public function test_an_early_payment_that_succeeds_late_still_counts_once(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $first = $this->atPaystack($order, 'failed');
        $this->opens($order);
        // The buyer went back to the first page and paid there.
        $this->atPaystack($order);
        $this->notice('charge.success', ['reference' => $first])->assertOk();
        $this->notice('charge.success', ['reference' => $first])->assertOk();
        $this->assertSame(['paid', $first], [$order->refresh()->status, $order->provider_reference]);
        $this->assertSame([[1, 'paid'], [2, 'open']], $this->tries($order));
        Mail::assertSent(ShopReceipt::class, 1);
    }

    public function test_money_that_came_twice_is_shown_and_never_counted_as_a_second_sale(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $second = $this->atPaystack($order, 'success', [], 2);
        $this->notice('charge.success', ['reference' => $second])->assertOk();
        $first = $this->atPaystack($order);
        $this->notice('charge.success', ['reference' => $first])->assertOk();
        $this->notice('charge.success', ['reference' => $first])->assertOk();
        $this->assertSame([[1, 'extra'], [2, 'paid']], $this->tries($order));
        $this->assertSame($second, $order->refresh()->provider_reference);
        $this->assertSame(1, $order->events()->where('event', 'paid_twice')->count());
        Mail::assertSent(ShopReceipt::class, 1);
        Mail::assertSent(ShopMoneyAlert::class, fn ($mail) => $mail->hasTo('owner@example.org') && str_contains($mail->render(), 'paid twice') && ! str_contains($mail->render(), 'ada@example.com'));
        $this->signIn($this->owner())->get(route('admin.shop.payments'))->assertOk()->assertSee('Paid twice');
    }

    public function test_a_second_payment_whose_notice_was_lost_is_found_by_the_hourly_check(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $this->atPaystack($order, 'success', [], 2);
        $this->get('/shop/paid/'.$order->uuid);
        $this->atPaystack($order);
        $this->travel(10)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame([[1, 'extra'], [2, 'paid']], $this->tries($order));
    }

    public function test_another_amount_or_currency_is_refused_and_shown_as_a_problem(): void
    {
        $order = $this->buys();
        $this->opens($order);
        foreach ([['amount' => 299999, 'requested_amount' => 299999], ['currency' => 'USD'], ['amount' => 100]] as $wrong) {
            $this->atPaystack($order, 'success', $wrong);
            $this->get('/shop/paid/'.$order->uuid)->assertSessionHas('payment');
            $this->assertFalse($order->refresh()->isPaid());
        }
        $this->assertSame('amount', $order->attempts()->sole()->problem);
        Mail::assertSent(ShopMoneyAlert::class, 1);
        $this->signIn($this->owner())->get(route('admin.shop.payments'))->assertSee('Another amount');
    }

    public function test_a_practice_payment_never_pays_a_real_order(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'success', ['domain' => 'test']);
        config(['membership.paystack.secret_key' => 'sk_live_example']);
        app()->detectEnvironment(fn () => 'production');
        try {
            app(ShopCheckout::class)->confirm($order);
            $this->fail('A practice payment was taken for real.');
        } catch (\RuntimeException) {
            $this->assertFalse($order->refresh()->isPaid());
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }

    public function test_an_order_from_before_this_release_is_still_paid(): void
    {
        $order = $this->buys();
        $order->update(['checkout_url' => 'https://checkout.paystack.com/old']);
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/old');
        $this->assertSame(0, $this->asked('POST', '/transaction/initialize'));
        $this->atPaystack($order);
        $this->travel(10)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertTrue($order->refresh()->isPaid());
        $this->assertSame([[1, 'paid']], $this->tries($order));
    }

    public function test_unpaid_tries_go_with_their_order_and_paid_ones_stay(): void
    {
        $paid = $this->paidOrder();
        $this->flushSession();
        $unpaid = $this->buys(null, 'eve@example.com');
        $this->opens($unpaid);
        $this->atPaystack($unpaid, 'abandoned');
        $this->travel(31)->days();
        $this->artisan('shop:reconcile --all')->assertSuccessful();
        $this->assertSame([$paid->id], PaymentAttempt::query()->pluck('order_id')->all());
    }

    public function test_a_dispute_is_shown_until_paystack_says_it_is_closed(): void
    {
        $order = $this->paidOrder();
        $try = $order->attempts()->sole();
        $data = ['transaction' => ['reference' => $try->reference], 'transaction_reference' => null];
        $this->disputes[(int) $try->provider_id] = ['id' => 5, 'status' => 'awaiting-merchant-feedback', 'dueAt' => '2027-01-02T18:00:00.000Z'];
        $this->notice('charge.dispute.create', $data)->assertOk();
        $this->notice('charge.dispute.create', $data)->assertOk();
        $this->assertSame('open', $try->refresh()->dispute);
        Mail::assertSent(ShopMoneyAlert::class, 1);
        $this->signIn($this->owner())->get(route('admin.shop.payments'))->assertSee('questions this payment');
        $this->disputes[(int) $try->provider_id]['status'] = 'resolved';
        $this->notice('charge.dispute.resolve', $data)->assertOk();
        // The first message comes once more, too late: Paystack is asked, so it changes nothing.
        $this->notice('charge.dispute.create', $data)->assertOk();
        $this->assertSame('closed', $try->refresh()->dispute);
        $this->assertTrue($order->refresh()->isPaid());
    }

    public function test_the_payments_page_shows_each_role_what_it_may_see(): void
    {
        $order = $this->paidOrder();
        $page = $this->signIn($this->owner())->get(route('admin.shop.payments'))->assertOk()->assertSee($order->number())->assertSee('₦3,000')->assertSee('Bank transfer');
        $this->assertStringContainsString('Closed', $page->getContent());
        foreach ([Role::FinanceManager, Role::Auditor] as $role) {
            // The buyer's own page holds the address: its number is not for people who may not see buyers.
            $this->signIn($this->staff($role))->get(route('admin.shop.payments'))->assertOk()->assertSee($order->number())->assertDontSee($order->uuid);
        }
        foreach ([Role::WarehouseManager, Role::ProductManager, Role::Editor] as $role) {
            $this->signIn($this->staff($role))->get(route('admin.shop.payments'))->assertForbidden();
            $this->signIn($this->staff($role))->post(route('admin.shop.payments.check', $order->attempts()->sole()))->assertForbidden();
        }
    }

    public function test_payments_are_found_by_order_reference_and_buyer(): void
    {
        $ada = $this->paidOrder();
        $this->flushSession();
        $eve = $this->paidOrder('eve@example.com');
        $this->signIn($this->owner());
        foreach ([$eve->number(), $eve->provider_reference, $eve->attempts()->sole()->provider_id, 'eve@example.com'] as $find) {
            $this->post(route('admin.shop.payments.find'), ['find' => $find])->assertOk()->assertSee($eve->number())->assertDontSee($ada->number());
        }
        $this->get(route('admin.shop.payments', ['show' => 'failed']))->assertOk()->assertDontSee($ada->number());
        $this->signIn($this->staff(Role::FinanceManager))->post(route('admin.shop.payments.find'), ['find' => 'eve@example.com'])->assertDontSee($eve->number());
    }

    public function test_staff_can_ask_paystack_about_one_payment_again(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order);
        $this->signIn($this->staff(Role::FinanceManager))->post(route('admin.shop.payments.check', $order->attempts()->sole()))->assertSessionHas('message');
        $this->assertTrue($order->refresh()->isPaid());
        $this->down = true;
        $this->post(route('admin.shop.payments.check', $order->attempts()->sole()))->assertSessionHasErrors('payment');
    }

    public function test_asking_from_the_search_results_leads_to_a_page_that_opens(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'abandoned');
        $this->signIn($this->owner())->from(route('admin.shop.payments.find'))->post(route('admin.shop.payments.check', $order->attempts()->sole()))->assertRedirect(route('admin.shop.payments'));
    }

    public function test_a_practice_order_has_one_try_and_can_be_refunded_without_paystack(): void
    {
        config(['membership.gateway' => 'practice', 'membership.paystack.secret_key' => null]);
        Setting::put('shop.switch.refunds', true);
        $order = $this->buys();
        $this->post((string) app(ShopCheckout::class)->payUrl($order))->assertRedirect(route('shop.order', $order->uuid));
        $this->assertTrue($order->refresh()->isPaid());
        $this->assertSame([[1, 'paid']], $this->tries($order));
        $this->signIn($this->owner())->post(route('admin.shop.refunds.ask', $order), ['reason' => 'Trying it', 'key' => (string) \Illuminate\Support\Str::uuid()])->assertSessionHasNoErrors();
        $this->post(route('admin.shop.refunds.send', $order->refunds()->sole()))->assertSessionHasNoErrors();
        $this->assertSame('refunded', $order->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_the_shop_takes_payments_before_the_new_tables_are_there(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking tables away would end the test database transaction here.');
        }
        (require database_path('migrations/2026_12_26_001001_payment_attempts_and_refunds.php'))->down();
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        $order = $this->buys();
        $this->opens($order)->assertRedirect('https://checkout.paystack.com/nms-'.$order->uuid);
        $reference = $this->atPaystack($order);
        $this->notice('charge.success', ['reference' => $reference])->assertOk();
        $this->notice('refund.processed', ['transaction_reference' => $reference])->assertOk();
        $this->assertTrue($order->refresh()->isPaid());
        $this->signIn($this->owner());
        foreach (['admin.shop', 'admin.shop.orders', 'admin.shop.figures'] as $page) {
            $this->get(route($page))->assertOk();
        }
        $this->get(route('admin.shop.payments'))->assertNotFound();
        $this->get(route('admin.shop.order', $order))->assertOk()->assertSee('Refund this order');
        $this->get(route('shop.order', $order->uuid))->assertOk();
        $this->post(route('admin.shop.order.refunded', $order))->assertSessionHasNoErrors();
        $this->assertSame('refunded', $order->refresh()->status);
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
    }
}
