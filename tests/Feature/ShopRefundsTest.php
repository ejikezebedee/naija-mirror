<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopMoneyAlert;
use App\Mail\ShopRefunded;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\ShopFigures;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakePaystackShop;
use Tests\TestCase;

/** Commerce milestone 10: giving money back. A person always presses the button; nothing is given back by itself. SIMULATION. */
class ShopRefundsTest extends TestCase
{
    use FakePaystackShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
        Setting::put('shop.notify_email', 'owner@example.org');
        Setting::put('shop.switch.refunds', true);
    }

    /** @param  array<string, mixed>  $with */
    private function asks(User $who, ShopOrder $order, array $with = []): TestResponse
    {
        return $this->signIn($who)->post(route('admin.shop.refunds.ask', $order), $with + ['reason' => 'Arrived too late', 'key' => (string) Str::uuid()]);
    }

    private function sends(User $who, ?ShopRefund $refund = null): TestResponse
    {
        return $this->signIn($who)->post(route('admin.shop.refunds.send', $refund ?? $this->refund()));
    }

    private function refund(): ShopRefund
    {
        return ShopRefund::query()->latest('id')->firstOrFail();
    }

    private function processed(ShopRefund $refund): void
    {
        $this->refunds['nmr-'.$refund->uuid]['status'] = 'processed';
        $this->notice('refund.processed', ['transaction_reference' => $refund->attempt->reference, 'amount' => (string) $refund->amount_minor])->assertOk();
    }

    public function test_the_owner_gives_everything_back_in_two_steps(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        $this->asks($owner, $order)->assertSessionHasNoErrors();
        $refund = $this->refund();
        $this->assertSame([ShopRefund::ASKED, 300000, 'NGN'], [$refund->state, $refund->amount_minor, $refund->currency]);
        $this->assertSame(0, $this->asked('POST', '/refund'), 'asking moves no money');
        $this->get(route('admin.shop.order', $order))->assertSee('Give ₦3,000 back now');

        $this->sends($owner)->assertSessionHasNoErrors();
        $sent = Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/refund'))->sole()[0];
        $this->assertSame([$order->provider_reference, 300000, 'NGN', 'nmr-'.$refund->uuid], [$sent['transaction'], $sent['amount'], $sent['currency'], $sent['reference']]);
        $this->assertStringNotContainsString('Arrived too late', $sent->body(), 'our reason stays here');
        $this->assertSame([ShopRefund::SENT, 'paid'], [$refund->refresh()->state, $order->refresh()->status]);
        $this->get(route('shop.order', $order->uuid))->assertSee('₦3,000 is on its way back');
        Mail::assertNotSent(ShopRefunded::class);

        $this->processed($refund);
        $this->processed($refund);
        $this->assertSame([ShopRefund::DONE, 'refunded'], [$refund->refresh()->state, $order->refresh()->status]);
        Mail::assertSent(ShopRefunded::class, 1);
        Mail::assertSent(ShopRefunded::class, fn ($mail) => $mail->hasTo('ada@example.com') && str_contains($mail->render(), '₦3,000') && ! str_contains($mail->render(), 'Arrived too late'));
        $this->assertSame(['refund_asked', 'refund_sent', 'refunded', 'refund_told'], $order->events()->pluck('event')->slice(-4)->values()->all());
        $this->assertSame($owner->id, $order->events()->where('event', 'refunded')->sole()->user_id);
        $this->get("/shop/download/{$order->uuid}/{$order->items()->sole()->id}")->assertNotFound();
        foreach (['shop.refund_asked', 'shop.refund_sent', 'shop.refund_done'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => $event]);
        }
    }

    public function test_a_part_leaves_the_order_open_and_the_rest_can_follow(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        $this->newRefundIs = 'processed';
        $this->asks($owner, $order, ['amount' => '1,000.50'])->assertSessionHasNoErrors();
        $this->sends($owner);
        $this->assertSame([ShopRefund::DONE, 100050, 'paid'], [$this->refund()->state, $this->refund()->amount_minor, $order->refresh()->status]);
        $this->get(route('shop.order', $order->uuid))->assertSee('₦1,000.50')->assertSee('Download');
        $figures = app(ShopFigures::class)->totals(now(), now());
        $this->assertSame([['NGN' => 300000], ['NGN' => 100050], ['NGN' => 199950]], [$figures['sales'], $figures['refunds'], $figures['net']]);

        $this->asks($owner, $order, ['amount' => '1999.51'])->assertSessionHasErrors('refund');
        $this->asks($owner, $order)->assertSessionHasNoErrors();
        $this->assertSame(199950, $this->refund()->amount_minor);
        $this->sends($owner);
        $this->assertSame('refunded', $order->refresh()->status);
        $this->assertSame(['NGN' => 300000], app(ShopFigures::class)->totals(now(), now())['refunds']);
        $this->asks($owner, $order)->assertSessionHasErrors('refund');
    }

    public function test_never_more_than_was_paid_however_it_is_asked(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        foreach (['3000.01', '0', '-5', 'abc', '10.999'] as $amount) {
            $this->asks($owner, $order, ['amount' => $amount])->assertSessionHasErrors();
        }
        $this->asks($owner, $order, ['reason' => ' '])->assertSessionHasErrors('reason');
        $this->assertSame(0, ShopRefund::query()->count());
        $this->asks($owner, $order, ['amount' => '2000']);
        $this->asks($owner, $order, ['amount' => '2000'])->assertSessionHasErrors('refund');
        $this->assertSame(1, ShopRefund::query()->count());
        // A refund that was said no to no longer counts.
        $this->post(route('admin.shop.refunds.decline', $this->refund()))->assertSessionHasNoErrors();
        $this->asks($owner, $order, ['amount' => '3000'])->assertSessionHasNoErrors();
    }

    public function test_pressing_twice_asks_and_pays_once(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        $key = (string) Str::uuid();
        $this->asks($owner, $order, ['amount' => '1000', 'key' => $key]);
        $this->asks($owner, $order, ['amount' => '1000', 'key' => $key])->assertSessionHasNoErrors();
        $this->assertSame(1, ShopRefund::query()->count());
        $this->sends($owner);
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->assertSame(1, $this->asked('POST', '/refund'));
    }

    public function test_without_a_limit_only_the_owner_lets_money_go(): void
    {
        $order = $this->paidOrder();
        $finance = $this->staff(Role::FinanceManager);
        $this->asks($finance, $order)->assertSessionHasNoErrors();
        Mail::assertSent(ShopMoneyAlert::class, fn ($mail) => str_contains($mail->render(), 'waits for'));
        foreach ([$finance, $this->staff(Role::StoreManager), $this->staff(Role::Administrator)] as $other) {
            $this->sends($other)->assertSessionHasErrors('refund');
        }
        $this->assertSame([0, ShopRefund::ASKED], [$this->asked('POST', '/refund'), $this->refund()->state]);
        $this->sends($this->owner())->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asked('POST', '/refund'));
    }

    public function test_up_to_the_limit_one_person_is_enough_and_above_it_another_must_agree(): void
    {
        Setting::put('shop.refund_limit', ['NGN' => 100000]);
        $order = $this->paidOrder();
        $finance = $this->staff(Role::FinanceManager);
        $this->asks($finance, $order, ['amount' => '600']);
        $this->sends($finance)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asked('POST', '/refund'));

        // Small steps do not walk around the limit: what went before counts too.
        $this->asks($finance, $order, ['amount' => '600']);
        $this->sends($finance)->assertSessionHasErrors('refund');
        $this->sends($this->staff(Role::StoreManager))->assertSessionHasErrors('refund');
        $this->sends($this->staff(Role::Administrator))->assertSessionHasNoErrors();

        // Also the owner does not agree with himself where a limit applies.
        $owner = $this->owner();
        $this->asks($owner, $order, ['amount' => '1800']);
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->get(route('admin.shop.order', $order))->assertSee('Somebody else has to agree');
        $this->assertSame(2, $this->asked('POST', '/refund'));
        // Another currency has no limit, so there the owner decides.
        Setting::put('shop.refund_limit', ['USD' => 100000]);
        $this->sends($this->staff(Role::Administrator))->assertSessionHasErrors('refund');
        $this->sends($owner)->assertSessionHasNoErrors();
    }

    public function test_only_the_owner_sets_the_limit(): void
    {
        $this->paidOrder();
        $this->signIn($this->staff(Role::Administrator))->put(route('admin.shop.payments.limit'), ['limit' => ['NGN' => '999999']])->assertForbidden();
        $owner = $this->owner();
        $this->signIn($owner)->get(route('admin.shop.payments'))->assertSee('You agree to every refund yourself');
        $this->put(route('admin.shop.payments.limit'), ['limit' => ['NGN' => '5,000']])->assertSessionHasNoErrors();
        $this->assertSame(['NGN' => 500000], Setting::get('shop.refund_limit'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.refund_limit_changed']);
        $this->put(route('admin.shop.payments.limit'), ['limit' => ['NGN' => 'much']])->assertSessionHasErrors();
        $this->put(route('admin.shop.payments.limit'), ['limit' => ['NGN' => '']])->assertSessionHasNoErrors();
        $this->assertSame([], Setting::query()->find('shop.refund_limit')->value);
    }

    public function test_people_without_the_right_cannot_ask_send_or_decline(): void
    {
        $order = $this->paidOrder();
        $this->asks($this->owner(), $order);
        foreach ([Role::CustomerSupport, Role::Auditor, Role::WarehouseManager, Role::Editor] as $role) {
            $user = $this->staff($role);
            $this->asks($user, $order)->assertForbidden();
            $this->sends($user)->assertForbidden();
            $this->post(route('admin.shop.refunds.decline', $this->refund()))->assertForbidden();
        }
        $this->assertSame([1, 0], [ShopRefund::query()->count(), $this->asked('POST', '/refund')]);
    }

    public function test_sending_refunds_is_off_until_it_was_tried_and_writing_one_down_works(): void
    {
        Setting::query()->whereKey('shop.switch.refunds')->delete();
        $order = $this->paidOrder();
        $owner = $this->owner();
        $this->asks($owner, $order)->assertSessionHasErrors('refund');
        $this->get(route('admin.shop'))->assertSee('tried with a Paystack test account');
        $this->get(route('admin.shop.order', $order))->assertSee('Refund this order')->assertDontSee('Ask for this refund');
        $this->get('/privacy')->assertDontSee('If we give you money back');
        $this->post(route('admin.shop.order.refunded', $order))->assertSessionHasNoErrors();
        $this->assertSame(['refunded', 0], [$order->refresh()->status, $this->asked('POST', '/refund')]);
    }

    /** One refund of ₦1,000 whose answer got lost on the way, although Paystack took it. */
    private function lost(ShopOrder $order, User $owner): ShopRefund
    {
        $this->asks($owner, $order, ['amount' => '1000']);
        $this->loseRefundAnswer = true;
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->loseRefundAnswer = false;

        return $this->refund();
    }

    public function test_after_a_lost_answer_the_button_only_asks_and_never_sends_again(): void
    {
        $owner = $this->owner();
        $order = $this->paidOrder();
        $refund = $this->lost($order, $owner);
        $this->assertSame(['sending', 'no_answer'], [$refund->state, $refund->problem]);
        $this->get(route('admin.shop.payments'))->assertSee('did not answer');
        $this->get(route('admin.shop.order', $order))->assertSee('Ask Paystack about it')->assertDontSee('back now');
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->post(route('admin.shop.refunds.check', $refund))->assertSessionHasNoErrors();
        $this->assertSame([ShopRefund::SENT, null, 1], [$refund->refresh()->state, $refund->problem, $this->asked('POST', '/refund')]);
    }

    public function test_an_empty_or_unclear_list_means_unknown_and_never_ask_again(): void
    {
        $owner = $this->owner();
        foreach (['empty', 'bare', 'everything'] as $list) {
            $this->refundList = 'works';
            auth()->logout();
            $this->flushSession();
            $order = $this->paidOrder($list.'@example.com');
            $refund = $this->lost($order, $owner);
            $kept = $this->refunds;
            $this->refundList = $list;
            if ($list === 'everything') {
                // It does not know ours, and shows somebody else's: so it did not listen to what was asked.
                $this->refunds = ['other-1' => ['transaction' => 77, 'merchant_note' => null, 'id' => 5, 'amount' => 70000, 'reference' => 'other-1'] + $kept['nmr-'.$refund->uuid]];
            }
            $this->travel(20)->minutes();
            $this->artisan('shop:reconcile')->assertSuccessful();
            $this->artisan('shop:reconcile')->assertSuccessful();
            $this->assertSame(['sending', 'unknown'], [$refund->refresh()->state, $refund->problem], $list);
            $this->signIn($owner)->get(route('admin.shop.order', $order))->assertSee('Look in your Paystack account')->assertSee('nmr-'.$refund->uuid)->assertDontSee('No money moved');
            // What may have gone still counts, so it cannot be given a second time.
            $this->asks($owner, $order, ['amount' => '3000'])->assertSessionHasErrors('refund');
            $this->refunds = $kept;
        }
        $this->assertSame(3, $this->asked('POST', '/refund'));
        Mail::assertSent(ShopMoneyAlert::class, 3);
    }

    public function test_only_a_list_that_shows_the_other_refunds_proves_that_one_is_missing(): void
    {
        $owner = $this->owner();
        $order = $this->paidOrder();
        $this->asks($owner, $order, ['amount' => '500']);
        $this->sends($owner);
        $refund = $this->lost($order, $owner);
        $ours = $this->refunds['nmr-'.$refund->uuid];
        unset($this->refunds['nmr-'.$refund->uuid]);
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame('sending', $refund->refresh()->state, 'it may still be on its way');
        $this->travel(20)->minutes();
        // One of the same amount and time that nobody here knows could be ours under another number.
        $this->refunds['strange'] = ['reference' => null, 'merchant_note' => null, 'id' => 4444] + $ours;
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame(['sending', 'unknown'], [$refund->refresh()->state, $refund->problem]);
        // Neither does one without a day, nor a list so long that some may be left out.
        $this->refunds['strange'] = ['createdAt' => null] + $this->refunds['strange'];
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame('unknown', $refund->refresh()->problem);
        unset($this->refunds['strange']);
        $few = $this->refunds;
        foreach (range(1, 49) as $n) {
            $this->refunds['long-'.$n] = ['id' => 5000 + $n, 'reference' => 'long-'.$n, 'merchant_note' => null, 'amount' => $n] + $ours;
        }
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame('unknown', $refund->refresh()->problem);
        $this->refunds = $few;
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame([ShopRefund::FAILED, 'not_there', 2], [$refund->refresh()->state, $refund->problem, $this->asked('POST', '/refund')]);
        $this->asks($owner, $order, ['amount' => '2500'])->assertSessionHasNoErrors();
    }

    public function test_the_hourly_check_settles_a_lost_answer_but_never_sends_money(): void
    {
        $owner = $this->owner();
        $refund = $this->lost($this->paidOrder(), $owner);
        $this->down = true;
        $this->travel(20)->minutes();
        $this->artisan('shop:reconcile')->assertFailed();
        $this->assertSame(['sending', 'no_answer'], [$refund->refresh()->state, $refund->problem], 'Paystack did not answer, so nothing is known');
        $this->down = false;
        $this->refunds['nmr-'.$refund->uuid]['status'] = 'processed';
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame([ShopRefund::DONE, 1], [$refund->refresh()->state, $this->asked('POST', '/refund')]);
    }

    public function test_the_owner_alone_closes_a_refund_that_is_stuck(): void
    {
        $owner = $this->owner();
        $admin = $this->staff(Role::Administrator);
        $order = $this->paidOrder();
        $close = fn (User $who, array $with) => $this->signIn($who)->post(route('admin.shop.refunds.close', $this->refund()), $with);
        $this->newRefundIs = 'needs-attention';
        $this->asks($owner, $order, ['amount' => '1000']);
        $this->sends($owner);
        $close($admin, ['went' => 'no'])->assertForbidden();
        $this->signIn($admin)->get(route('admin.shop.order', $order))->assertDontSee('Nothing went back');
        $close($owner, ['went' => 'maybe'])->assertSessionHasErrors('went');
        $close($owner, ['went' => 'no'])->assertSessionHasNoErrors();
        $this->assertSame([ShopRefund::FAILED, 'closed'], [$this->refund()->state, $this->refund()->problem]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.refund_closed']);
        $close($owner, ['went' => 'yes'])->assertSessionHasErrors('refund');

        // Paystack names another amount: the owner writes down what really went.
        $this->newRefundIs = 'pending';
        $this->asks($owner, $order, ['amount' => '2000']);
        $this->sends($owner);
        $close($owner, ['went' => 'yes'])->assertSessionHasErrors('refund');
        $this->refunds['nmr-'.$this->refund()->uuid]['amount'] = 150000;
        $this->artisan('shop:reconcile');
        $this->assertSame('amount', $this->refund()->problem);
        $close($owner, ['went' => 'yes', 'amount' => '3000.01'])->assertSessionHasErrors('refund');
        $close($owner, ['went' => 'yes', 'amount' => '1500'])->assertSessionHasNoErrors();
        $this->assertSame([ShopRefund::DONE, 150000, 'paid'], [$this->refund()->state, $this->refund()->amount_minor, $order->refresh()->status]);
        $this->asks($owner, $order)->assertSessionHasNoErrors();
        $this->assertSame(150000, $this->refund()->amount_minor);
    }

    public function test_a_second_payment_given_back_at_paystack_leaves_the_order_alone(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $this->notice('charge.success', ['reference' => $this->atPaystack($order)]);
        $this->notice('charge.success', ['reference' => $two = $this->atPaystack($order, 'success', [], 2)]);
        $this->notice('refund.processed', ['transaction_reference' => $two]);
        [$sale, $extra] = $order->attempts()->get()->all();
        $this->assertSame(['paid', 'extra', 'refunded_there'], [$sale->state, $extra->state, $extra->problem]);
        $owner = $this->owner();
        $this->signIn($owner)->get(route('admin.shop.order', $order))->assertSee('I gave the second payment back');
        // Which payment is not guessed.
        $this->post(route('admin.shop.order.refunded', $order))->assertSessionHasErrors('refund');
        $this->post(route('admin.shop.order.refunded', $order), ['payment' => $extra->id, 'put_back' => 1])->assertSessionHasNoErrors();
        $this->assertSame([$extra->id, true, true, 300000, ShopRefund::DONE], [$this->refund()->attempt_id, $this->refund()->extra, $this->refund()->by_hand, $this->refund()->amount_minor, $this->refund()->state]);
        $this->assertSame(['paid', null], [$order->refresh()->status, $extra->refresh()->problem]);
        $this->assertSame([], app(ShopFigures::class)->totals(now(), now())['refunds']);
        $this->get(route('admin.shop.order', $order))->assertDontSee('Give the second payment back')->assertDontSee('I gave the second payment back');
        $this->get("/shop/download/{$order->uuid}/{$order->items()->sole()->id}")->assertOk();
        $this->post(route('admin.shop.order.refunded', $this->paidOrder('eve@example.com')), ['payment' => $extra->id])->assertNotFound();
    }

    public function test_an_order_paid_while_the_older_release_ran_can_be_refunded_in_part(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $reference = $this->atPaystack($order);
        // What the older release writes when it is paid: it does not know the tries.
        ShopOrder::query()->whereKey($order->id)->update(['status' => 'paid', 'provider_reference' => $reference, 'paid_at' => now()]);
        $owner = $this->owner();
        $this->signIn($owner)->post(route('admin.shop.order.refunded', $order), ['amount' => '10'])->assertSessionHasNoErrors();
        $this->assertSame(['paid', 1000, 'paid'], [$order->refresh()->status, $this->refund()->amount_minor, $order->attempts()->sole()->state]);
        $this->asks($owner, $order)->assertSessionHasNoErrors();
        $this->assertSame(299000, $this->refund()->amount_minor);
    }

    public function test_a_typed_amount_is_never_ignored(): void
    {
        $order = $this->paidOrder();
        // An order without a payment that can be given back in parts.
        $order->attempts()->delete();
        ShopOrder::query()->whereKey($order->id)->update(['provider' => 'free']);
        $this->signIn($this->owner())->post(route('admin.shop.order.refunded', $order), ['amount' => '10'])->assertSessionHasErrors('refund');
        $this->assertSame('paid', $order->refresh()->status);
    }

    public function test_a_second_person_pressing_at_the_same_moment_is_told_to_wait(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        $this->asks($owner, $order);
        Cache::shouldReceive('lock')->andReturn(\Mockery::mock(['block' => null])->shouldReceive('block')->andThrow(new LockTimeoutException)->getMock());
        Cache::makePartial();
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->assertSame([0, ShopRefund::ASKED], [$this->asked('POST', '/refund'), $this->refund()->state]);
    }

    public function test_a_refused_or_failed_refund_changes_nothing_and_can_be_asked_again(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        $this->asks($owner, $order);
        $this->refuseRefunds = 400;
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->assertSame([ShopRefund::FAILED, 'refused', 'paid'], [$this->refund()->state, $this->refund()->problem, $order->refresh()->status]);

        $this->refuseRefunds = null;
        $this->asks($owner, $order)->assertSessionHasNoErrors();
        $this->sends($owner);
        $this->refunds['nmr-'.$this->refund()->uuid]['status'] = 'failed';
        $this->notice('refund.failed', ['transaction_reference' => $order->provider_reference])->assertOk();
        $this->assertSame([ShopRefund::FAILED, 'bank', 'paid'], [$this->refund()->state, $this->refund()->problem, $order->refresh()->status]);
        Mail::assertSent(ShopMoneyAlert::class, fn ($mail) => str_contains($mail->render(), 'did not go through'));
        Mail::assertNotSent(ShopRefunded::class);
        $this->get(route('admin.shop.payments'))->assertSee('could not be given back');
        // A late "processed" message proves nothing: Paystack still says it failed.
        $this->notice('refund.processed', ['transaction_reference' => $order->provider_reference])->assertOk();
        $this->assertSame('paid', $order->refresh()->status);
    }

    public function test_a_refund_that_needs_the_owner_at_paystack_says_so(): void
    {
        $order = $this->paidOrder();
        $this->asks($this->owner(), $order);
        $this->sends($this->owner());
        $this->refunds['nmr-'.$this->refund()->uuid]['status'] = 'needs-attention';
        $this->notice('refund.needs-attention', ['transaction_reference' => $order->provider_reference])->assertOk();
        $this->notice('refund.needs-attention', ['transaction_reference' => $order->provider_reference])->assertOk();
        $this->assertSame([ShopRefund::SENT, 'attention'], [$this->refund()->state, $this->refund()->problem]);
        $this->signIn($this->owner())->get(route('admin.shop.payments'))->assertSee('Open your Paystack account');
        $this->processed($this->refund());
        $this->assertSame([ShopRefund::DONE, null], [$this->refund()->state, $this->refund()->problem]);
    }

    public function test_an_unsigned_notice_or_another_amount_finishes_nothing(): void
    {
        $order = $this->paidOrder();
        $this->asks($this->owner(), $order);
        $this->sends($this->owner());
        $ours = 'nmr-'.$this->refund()->uuid;
        $this->refunds[$ours]['status'] = 'processed';
        $this->call('POST', '/notices/paystack', [], [], [], ['HTTP_X_PAYSTACK_SIGNATURE' => 'wrong', 'CONTENT_TYPE' => 'application/json'], (string) json_encode(['event' => 'refund.processed', 'data' => ['transaction_reference' => $order->provider_reference]]))->assertStatus(401);
        $this->assertSame(ShopRefund::SENT, $this->refund()->state);
        $this->refunds[$ours]['amount'] = 100;
        $this->notice('refund.processed', ['transaction_reference' => $order->provider_reference])->assertOk();
        $this->assertSame([ShopRefund::SENT, 'amount', 'paid'], [$this->refund()->state, $this->refund()->problem, $order->refresh()->status]);
    }

    public function test_money_paid_twice_goes_back_without_touching_the_order(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $this->notice('charge.success', ['reference' => $this->atPaystack($order, 'success', [], 2)]);
        $this->notice('charge.success', ['reference' => $first = $this->atPaystack($order)]);
        $extra = $order->attempts()->where('state', 'extra')->sole();
        $this->newRefundIs = 'processed';
        $owner = $this->owner();
        $this->asks($owner, $order, ['payment' => $extra->id])->assertSessionHasNoErrors();
        $this->sends($owner);
        $this->assertSame([ShopRefund::DONE, $first, 'paid'], [$this->refund()->state, $extra->reference, $order->refresh()->status]);
        $this->assertSame([], app(ShopFigures::class)->totals(now(), now())['refunds'], 'it was never counted as a sale');
        $this->asks($owner, $order, ['payment' => $extra->id])->assertSessionHasErrors('refund');
        $this->asks($owner, $order)->assertSessionHasNoErrors();
        $this->asks($owner, $this->paidOrder(), ['payment' => $extra->id])->assertNotFound();
    }

    public function test_a_refund_made_at_paystack_is_written_down_by_hand(): void
    {
        $order = $this->paidOrder();
        $this->notice('refund.processed', ['transaction_reference' => $order->provider_reference, 'amount' => '100000'])->assertOk();
        $this->assertTrue($order->refresh()->isPaid());
        $owner = $this->owner();
        $this->signIn($owner)->get(route('admin.shop.payments'))->assertSee('not written down here');
        $this->post(route('admin.shop.order.refunded', $order), ['amount' => '1000'])->assertSessionHasNoErrors();
        $this->assertSame(['paid', 100000, true], [$order->refresh()->status, $this->refund()->amount_minor, $this->refund()->by_hand]);
        $this->get(route('admin.shop.payments'))->assertDontSee('not written down here');
        $this->asks($owner, $order, ['amount' => '500']);
        $this->post(route('admin.shop.order.refunded', $order))->assertSessionHasErrors('refund');
        $this->post(route('admin.shop.refunds.decline', $this->refund()));
        $this->post(route('admin.shop.order.refunded', $order))->assertSessionHasNoErrors();
        $this->assertSame('refunded', $order->refresh()->status);
        $this->assertSame(['NGN' => 300000], app(ShopFigures::class)->totals(now(), now())['refunds']);
        $this->assertSame(0, $this->asked('POST', '/refund'));
        Mail::assertNotSent(ShopRefunded::class);
    }

    public function test_the_switch_stops_sending_but_what_is_on_its_way_is_finished(): void
    {
        $order = $this->paidOrder();
        $owner = $this->owner();
        $this->asks($owner, $order, ['amount' => '1000']);
        $this->sends($owner);
        $first = $this->refund();
        $this->asks($owner, $order, ['amount' => '1000']);
        Setting::put('shop.switch.refunds', false);
        $this->sends($owner)->assertSessionHasErrors('refund');
        $this->asks($owner, $order, ['amount' => '100'])->assertSessionHasErrors('refund');
        $this->assertSame(1, $this->asked('POST', '/refund'));
        $this->processed($first);
        $this->assertSame(ShopRefund::DONE, $first->refresh()->state);
    }

    public function test_an_order_that_was_given_back_completely_is_closed_even_after_a_crash(): void
    {
        $order = $this->paidOrder();
        $this->newRefundIs = 'processed';
        $this->asks($this->owner(), $order);
        $this->sends($this->owner());
        // As if the server stopped between the two steps.
        $order->refresh()->update(['status' => ShopOrder::PAID, 'refunded_at' => null]);
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame('refunded', $order->refresh()->status);
    }

    public function test_an_email_that_did_not_leave_is_sent_later_once(): void
    {
        $order = $this->paidOrder();
        $this->newRefundIs = 'processed';
        $this->asks($this->owner(), $order);
        $this->sends($this->owner());
        $this->refund()->update(['told_at' => null]);
        $this->travel(15)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertSent(ShopRefunded::class, 2);
        $this->assertNotNull($this->refund()->told_at);
        $this->assertSame('refunded', $order->refresh()->status);
    }

    public function test_the_buyer_reads_what_is_kept_and_finds_it_in_their_data(): void
    {
        $order = $this->paidOrder();
        $this->newRefundIs = 'processed';
        $this->asks($this->owner(), $order, ['amount' => '1000']);
        $this->sends($this->owner());
        auth()->logout();
        $this->get('/privacy')->assertOk()->assertSee('If we give you money back');
        $data = $this->withReader(app(CommentGuard::class)->emailHash('ada@example.com'))->get(route('reader.data'))->streamedContent();
        $this->assertSame(100000, json_decode($data, true)['orders'][0]['given_back'][0]['amount_in_smallest_unit']);
        $try = json_decode($data, true)['orders'][0]['tries_to_pay'][0];
        $this->assertSame(['Paid', false], [$try['result'], $try['questioned_by_your_bank']]);
        $this->assertSame(['on', 'result', 'amount_in_smallest_unit', 'currency', 'number_at_the_payment_company', 'way', 'fee_in_smallest_unit', 'questioned_by_your_bank'], array_keys($try));
        $this->assertStringNotContainsString('Arrived too late', $data);
    }
}
