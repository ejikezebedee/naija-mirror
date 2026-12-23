<?php

namespace Tests\Feature;

use App\Enums\MembershipPlan;
use App\Mail\MembershipGiftReceived;
use App\Mail\MembershipReceipt;
use App\Mail\ReaderCode;
use App\Models\Membership;
use App\Models\MembershipGift;
use App\Models\MembershipOrder;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Services\Membership\MembershipService;
use App\Services\Membership\PaystackGateway;
use App\Support\Members;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * SIMULATION: Paystack's answers are Http::fake, in the shape of Paystack's own published samples. This proves our side
 * (amounts, signatures, counting once, stopping); it is not proof that a real test payment works.
 */
class PaystackMembershipTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = ['id' => 77, 'customer_code' => 'CUS_ada', 'email' => 'ada@example.com'];

    /** @var array<string, array<string, mixed>> successful or failed payments by reference */
    private array $payments = [];

    /** @var list<array<string, mixed>> */
    private array $subscriptions = [];

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->freezeSecond();
        config(['membership.gateway' => 'paystack', 'membership.paystack.secret_key' => 'sk_test_example', 'membership.paystack.webhook_secret' => null]);
        Setting::put('membership.price_month', 200000);
        Setting::put('membership.price_year', 2000000);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $ok = fn (array $data) => Http::response(['status' => true, 'data' => $data]);

            return match (true) {
                $this->down => Http::response(['status' => false], 500),
                $path === '/plan' => $ok(['plan_code' => 'PLN_'.$request['interval'].$request['amount']]),
                $path === '/transaction/initialize' => $ok(['authorization_url' => 'https://checkout.paystack.com/abc', 'reference' => $request['reference']]),
                str_starts_with($path, '/transaction/verify/') => isset($this->payments[basename($path)]) ? $ok($this->payments[basename($path)]) : Http::response(['status' => false], 404),
                $path === '/transaction' => $ok(array_values($this->payments)),
                $path === '/subscription' => $ok($this->subscriptions),
                $path === '/subscription/disable' => $this->disabled((string) $request['code'], $ok),
                default => Http::response(['status' => false], 404),
            };
        });
    }

    private function disabled(string $code, callable $ok): mixed
    {
        foreach ($this->subscriptions as $i => $s) {
            if ($s['subscription_code'] === $code) {
                $this->subscriptions[$i]['status'] = 'cancelled';
            }
        }

        return $ok([]);
    }

    private function subscribe(string $code, string $plan = 'PLN_monthly200000', string $created = '2026-12-22T10:00:00.000Z', array $customer = self::CUSTOMER): void
    {
        $this->subscriptions[] = ['subscription_code' => $code, 'email_token' => 'tok-'.$code, 'status' => 'active', 'createdAt' => $created, 'plan' => ['plan_code' => $plan], 'customer' => $customer];
    }

    private function pays(string $reference, int $amount, array $with = []): void
    {
        $this->payments[$reference] = $with + ['reference' => $reference, 'status' => 'success', 'amount' => $amount, 'requested_amount' => $amount, 'currency' => 'NGN', 'customer' => self::CUSTOMER, 'plan' => null];
    }

    private function join(string $plan = 'month'): MembershipOrder
    {
        $this->post('/membership/join', ['plan' => $plan, 'email' => 'Ada@example.com'])->assertRedirect();
        $order = MembershipOrder::query()->latest('id')->firstOrFail();
        $this->withSession(['reader_hash' => $order->email_hash]);
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');

        return $order;
    }

    private function notice(string $event, array $data, ?string $signature = null, array $headers = []): TestResponse
    {
        $body = (string) json_encode(['event' => $event, 'data' => $data]);
        $headers = $headers !== [] ? $headers : ['HTTP_X_PAYSTACK_SIGNATURE' => $signature ?? hash_hmac('sha512', $body, 'sk_test_example')];

        return $this->call('POST', '/notices/paystack', [], [], [], $headers + ['CONTENT_TYPE' => 'application/json'], $body);
    }

    private function charge(string $reference, ?string $plan = null): TestResponse
    {
        return $this->notice('charge.success', ['reference' => $reference, 'customer' => self::CUSTOMER, 'plan' => $plan === null ? [] : ['plan_code' => $plan]]);
    }

    private function member(): Membership
    {
        return Membership::query()->firstOrFail();
    }

    private function paidMember(string $plan = 'month'): Membership
    {
        $order = $this->join($plan);
        $this->pays('nm-'.$order->uuid, $order->amount_minor);
        $this->charge('nm-'.$order->uuid)->assertOk();

        return $this->member();
    }

    public function test_joining_goes_to_paystack_with_our_price_and_counts_only_when_paystack_confirms(): void
    {
        $order = $this->join();
        $this->get('/membership/order/'.$order->uuid)->assertSee('Paystack')->assertSee('/membership/pay/'.$order->uuid, false);
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        $sent = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/transaction/initialize'))->values();
        $this->assertCount(1, $sent, 'One order, one Paystack transaction');
        $this->assertSame(['ada@example.com', 200000, 'NGN', 'nm-'.$order->uuid, 'PLN_monthly200000', ['card']],
            array_map(fn ($k) => $sent[0][0][$k], ['email', 'amount', 'currency', 'reference', 'plan', 'channels']));

        // Coming back without paying proves nothing.
        $this->get('/membership/paid/'.$order->uuid.'?reference=nm-'.$order->uuid)->assertRedirect('/membership/order/'.$order->uuid)->assertSessionHas('payment');
        $this->pays('nm-'.$order->uuid, 200000, ['status' => 'abandoned']);
        $this->get('/membership/paid/'.$order->uuid);
        $this->assertSame(0, Membership::query()->count());

        $this->pays('nm-'.$order->uuid, 200000);
        $this->get('/membership/paid/'.$order->uuid)->assertRedirect('/membership/order/'.$order->uuid);
        $this->charge('nm-'.$order->uuid)->assertOk();
        $this->charge('nm-'.$order->uuid)->assertOk();
        $this->assertSame(['CUS_ada', true], [$this->member()->provider_customer, $this->member()->renews]);
        $this->assertTrue($this->member()->ends_at->equalTo(now()->addMonthNoOverflow()));
        Mail::assertSentCount(1);
    }

    public function test_a_payment_of_another_amount_or_currency_does_not_count(): void
    {
        $order = $this->join();
        foreach ([[100, []], [200000, ['currency' => 'USD']], [100, ['requested_amount' => 200000]]] as [$amount, $with]) {
            $this->pays('nm-'.$order->uuid, $amount, $with);
            $this->get('/membership/paid/'.$order->uuid)->assertSessionHas('payment');
            $this->assertSame('pending', $order->refresh()->status);
        }
        // The account may add Paystack's fee on top of our price.
        $this->pays('nm-'.$order->uuid, 203100, ['requested_amount' => 200000]);
        $this->get('/membership/paid/'.$order->uuid);
        $this->assertSame('paid', $order->refresh()->status);
    }

    public function test_a_gift_is_one_payment_without_a_plan(): void
    {
        $this->post('/membership/gift', ['plan' => 'year', 'friends' => 'obi@example.com', 'from' => 'Ada', 'email' => 'ada@example.com'])->assertRedirect();
        $order = MembershipOrder::query()->firstOrFail();
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/transaction/initialize') && ! isset($r['plan']) && $r['amount'] === 2000000);
        $this->pays('nm-'.$order->uuid, 2000000);
        $this->charge('nm-'.$order->uuid)->assertOk();
        $this->assertSame(0, Membership::query()->count());
        Mail::assertSent(MembershipGiftReceived::class, 1);
    }

    public function test_a_renewal_adds_its_time_once_and_other_sales_on_the_account_are_ignored(): void
    {
        $end = $this->paidMember()->ends_at;
        $this->pays('renewal-1', 200000);
        $this->charge('renewal-1', 'PLN_monthly200000')->assertOk();
        $this->charge('renewal-1', 'PLN_monthly200000')->assertOk();
        $this->assertTrue($this->member()->ends_at->equalTo($end->copy()->addMonthNoOverflow()));
        Mail::assertSent(MembershipReceipt::class, fn ($mail) => $mail->build()->subject === 'Your membership was renewed');

        $this->pays('t-shirt', 850000);
        $this->charge('t-shirt')->assertOk();
        $this->charge('t-shirt', 'PLN_not_ours')->assertOk();
        $this->assertSame(2, MembershipOrder::query()->count());
    }

    public function test_only_paystack_can_send_a_notice(): void
    {
        $order = $this->join();
        $this->pays('nm-'.$order->uuid, 200000);
        $data = ['reference' => 'nm-'.$order->uuid];
        $this->notice('charge.success', $data, 'wrong')->assertUnauthorized();
        $this->notice('charge.success', $data, headers: ['HTTP_ACCEPT' => '*/*'])->assertUnauthorized();
        $this->assertSame('pending', $order->refresh()->status);

        // The newer, dated signature with its own secret.
        config(['membership.paystack.webhook_secret' => 'whsec_x']);
        $body = (string) json_encode(['event' => 'charge.success', 'data' => $data]);
        $sign = fn (int $t, string $secret) => ['HTTP_PAYSTACK_SIGNATURE' => "t=$t,v1=k1:".hash_hmac('sha512', "$t.$body", $secret)];
        $this->notice('charge.success', $data, headers: $sign(now()->getTimestamp() - 301, 'whsec_x'))->assertUnauthorized();
        $this->notice('charge.success', $data, headers: $sign(now()->getTimestamp(), 'other'))->assertUnauthorized();
        $this->notice('charge.success', $data, headers: $sign(now()->getTimestamp(), 'whsec_x'))->assertOk();
        $this->assertSame('paid', $order->refresh()->status);
    }

    public function test_a_member_stops_the_renewal_and_is_never_told_so_wrongly(): void
    {
        $member = $this->paidMember();
        $this->subscribe('SUB_ada');
        $this->subscribe('SUB_other', customer: ['id' => 78, 'customer_code' => 'CUS_other']);
        $this->subscribe('SUB_shop', 'PLN_not_ours');
        $this->down = true;
        $this->post('/membership/stop')->assertSessionHasErrors('membership', null, 'membership');
        $this->assertTrue($member->refresh()->renews);
        $this->down = false;
        // Also after a failed renewal, when the membership itself has run out.
        $this->travelTo($member->ends_at->copy()->addDay());
        $this->get('/reader')->assertSee('last renewal was not paid')->assertSee('Stop the renewal');
        $this->post('/membership/stop')->assertSessionHas('membership');
        $this->assertFalse($member->refresh()->renews);
        $this->assertSame(['cancelled', 'active', 'active'], array_column($this->subscriptions, 'status'));

        // A charge already on its way still counts, and does not switch renewing on again.
        $this->pays('late', 200000);
        $this->charge('late', 'PLN_monthly200000')->assertOk();
        $this->assertTrue($member->refresh()->isActive());
        $this->assertFalse($member->renews);
    }

    public function test_moving_to_yearly_leaves_one_subscription_and_a_stop_at_paystack_is_noticed(): void
    {
        $this->paidMember();
        $this->subscribe('SUB_month', created: '2026-12-01T10:00:00.000Z');
        $member = $this->paidMember('year');
        $this->subscribe('SUB_year', 'PLN_annually2000000');
        $data = ['customer' => self::CUSTOMER, 'plan' => ['plan_code' => 'PLN_annually2000000']];
        $this->notice('subscription.create', $data)->assertOk();
        $this->assertSame(['cancelled', 'active'], array_column($this->subscriptions, 'status'));
        $this->notice('subscription.disable', $data)->assertOk();
        $this->assertTrue($member->refresh()->renews, 'The old one stopped, the yearly one still renews');

        $this->subscriptions[1]['status'] = 'non-renewing';
        $this->notice('subscription.not_renew', $data)->assertOk();
        $this->assertFalse($member->refresh()->renews);
    }

    public function test_payments_whose_notice_was_lost_are_found_every_hour(): void
    {
        $order = $this->join();
        $this->pays('nm-'.$order->uuid, 200000);
        $this->travel(10)->minutes();
        $this->artisan('membership:reconcile')->assertSuccessful();
        $this->assertSame('paid', $order->refresh()->status);

        $this->subscribe('SUB_ada');
        $end = $this->member()->ends_at;
        $this->travelTo($end);
        $this->pays('renewal-1', 200000, ['plan' => ['plan_code' => 'PLN_monthly200000']]);
        $this->artisan('membership:reconcile')->assertSuccessful();
        $this->artisan('membership:reconcile')->assertSuccessful();
        $this->assertTrue($this->member()->ends_at->equalTo($end->copy()->addMonthNoOverflow()));

        $this->down = true;
        $this->travelTo($this->member()->ends_at);
        $this->artisan('membership:reconcile')->assertFailed();
    }

    public function test_a_stop_holds_for_a_subscription_that_appears_later_until_they_join_again(): void
    {
        $member = $this->paidMember();
        $this->post('/membership/stop')->assertSessionHas('membership');
        $this->subscribe('SUB_late');
        $data = ['customer' => self::CUSTOMER, 'plan' => ['plan_code' => 'PLN_monthly200000']];
        $this->notice('subscription.create', $data)->assertOk();
        $this->assertSame('cancelled', $this->subscriptions[0]['status']);
        $this->assertFalse($member->refresh()->renews);

        // They join again, and the subscription's notice comes before the payment's.
        $order = $this->join('year');
        $this->pays('nm-'.$order->uuid, 2000000);
        $this->subscribe('SUB_new', 'PLN_annually2000000');
        $this->notice('subscription.create', $data)->assertOk();
        $this->assertSame(['cancelled', 'active'], array_column($this->subscriptions, 'status'));
        $this->assertTrue($member->refresh()->renews);
    }

    public function test_a_gift_to_a_lapsed_member_does_not_hide_a_renewal_that_may_still_charge(): void
    {
        $member = $this->paidMember();
        $this->subscribe('SUB_ada');
        $this->travelTo($member->ends_at->copy()->addDay());
        app(MembershipService::class)->grant('ada@example.com', MembershipPlan::Month);
        $this->assertTrue($member->refresh()->renews);
        // Even when our record is wrong, stopping asks Paystack.
        $member->update(['renews' => false]);
        $this->post('/membership/stop')->assertSessionHas('membership');
        $this->assertSame('cancelled', $this->subscriptions[0]['status']);
    }

    public function test_lost_notices_leave_no_double_charge_and_lose_no_paid_time(): void
    {
        $this->paidMember();
        $this->subscribe('SUB_month', created: '2026-12-01T10:00:00.000Z');
        $member = $this->paidMember('year');
        $this->subscribe('SUB_year', 'PLN_annually2000000');
        $this->artisan('membership:reconcile')->assertSuccessful();
        $this->assertSame(['cancelled', 'active'], array_column($this->subscriptions, 'status'));

        // A renewal long before the end date, missing its plan in Paystack's list.
        $end = $member->refresh()->ends_at;
        $this->travel(30)->days();
        $this->pays('renewal-1', 2000000, ['plan' => [], 'plan_object' => ['plan_code' => 'PLN_annually2000000']]);
        $this->artisan('membership:reconcile --all')->assertSuccessful();
        $this->assertTrue($member->refresh()->ends_at->equalTo($end->copy()->addYearNoOverflow()));
    }

    public function test_a_membership_is_paid_only_from_a_confirmed_address(): void
    {
        $this->post('/membership/join', ['plan' => 'month', 'email' => 'ada@example.com']);
        $order = MembershipOrder::query()->firstOrFail();
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('/reader?change=1');
        $this->get('/reader?change=1')->assertSee('Confirm your email address');
        $this->post('/reader/code', ['address' => 'ada@example.com'])->assertRedirect();
        $code = '';
        Mail::assertSent(ReaderCode::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });
        $this->post('/reader/verify', ['code' => $code])->assertRedirect('/membership/order/'.$order->uuid);
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');

        $this->withSession(['reader_hash' => app(CommentGuard::class)->emailHash('eve@example.com')]);
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('/reader?change=1');
        $this->travel(25)->hours();
        $this->get('/membership/order/'.$order->uuid)->assertSee('Start a new one')->assertDontSee('/membership/pay/', false);
    }

    public function test_a_paid_gift_whose_email_did_not_leave_is_sent_later_once(): void
    {
        $service = app(MembershipService::class);
        $order = $service->order(MembershipPlan::Month, 'ada@example.com', ['to' => ['obi@example.com'], 'from' => 'Ada', 'note' => '']);
        $service->markPaid($order, 'ref-1');
        MembershipGift::query()->update(['sent_at' => null]);
        $this->travel(11)->minutes();
        $this->artisan('membership:reconcile')->assertSuccessful();
        $this->artisan('membership:reconcile')->assertSuccessful();
        Mail::assertSent(MembershipGiftReceived::class, 2);
        $this->assertNotNull(MembershipGift::query()->firstOrFail()->sent_at);
    }

    public function test_live_and_test_keys_work_only_where_they_belong(): void
    {
        $this->assertSame(PaystackGateway::KEY, Members::gateway()?->key());
        config(['membership.paystack.secret_key' => 'sk_live_example']);
        $this->assertNull(Members::gateway());
        $this->charge('x')->assertNotFound();
        app()->detectEnvironment(fn () => 'production');
        $this->assertSame(PaystackGateway::KEY, Members::gateway()?->key());
        config(['membership.paystack.secret_key' => 'sk_test_example']);
        $this->assertNull(Members::gateway());
        app()->detectEnvironment(fn () => 'testing');
    }

    public function test_when_paystack_is_down_the_reader_is_told_nothing_was_charged(): void
    {
        $this->post('/membership/join', ['plan' => 'month', 'email' => 'ada@example.com']);
        $order = MembershipOrder::query()->firstOrFail();
        $this->withSession(['reader_hash' => $order->email_hash]);
        $this->down = true;
        $this->followingRedirects()->get('/membership/pay/'.$order->uuid)->assertOk()->assertSee('Nothing was charged');
        $this->down = false;
        $this->get('/membership/pay/'.$order->uuid)->assertRedirect('https://checkout.paystack.com/abc');
        $this->assertSame('https://checkout.paystack.com/abc', $order->refresh()->checkout_url);
    }
}
