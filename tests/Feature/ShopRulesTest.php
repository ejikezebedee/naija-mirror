<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ShopRuleNotice;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopRule;
use App\Models\ShopRuleRun;
use App\Services\Shop\Rules\Rules;
use App\Services\Shop\Rules\RuleEvent;
use App\Services\Shop\Rules\RuleStep;
use App\Services\Shop\ShopCheckout;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\FakePaystackShop;
use Tests\TestCase;

/** "When this happens, do that": a fixed list of safe events and steps, a history, a trial run and an off switch. SIMULATION: Paystack is pretended. */
class ShopRulesTest extends TestCase
{
    use FakePaystackShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
        Setting::put('shop.notify_email', 'office@example.com');
    }

    /** @param  array<string, mixed>  $with */
    private function rule(string $event, array $with = []): ShopRule
    {
        $rule = ShopRule::query()->create($with + ['name' => 'Example rule', 'event' => $event, 'options' => [], 'steps' => ['email'], 'is_on' => true, 'on_since' => now()]);
        $this->travel(1)->minutes();

        return $rule;
    }

    private function paid(string $email = 'ada@example.com'): ShopOrder
    {
        $order = $this->buys(null, $email);
        app(ShopCheckout::class)->markPaid($order, 'nms-'.$order->uuid);

        return $order->refresh();
    }

    public function test_the_list_of_steps_has_nothing_that_costs_money_changes_a_price_or_writes_to_a_buyer(): void
    {
        $this->assertSame(['email', 'notice', 'tag'], array_column(RuleStep::cases(), 'value'));
        $this->assertSame(['paid', 'not_sent', 'refunded', 'return_asked', 'message_waits', 'low', 'sold_out', 'margin', 'supplier_late', 'company_asks', 'work_late', 'daily', 'weekly', 'monthly'], array_column(RuleEvent::cases(), 'value'));
    }

    public function test_a_rule_does_its_steps_once_for_each_order_paid_after_it_was_turned_on(): void
    {
        $this->paid('old@example.com');
        $this->travel(5)->minutes();
        $rule = $this->rule('paid', ['steps' => ['email', 'notice', 'tag'], 'options' => ['tag' => 'New buyer']]);
        $owner = $this->staff(Role::Owner);
        $order = $this->paid();
        $sent = count($this->messages);
        $this->artisan('shop:rules')->assertSuccessful();
        $this->artisan('shop:rules')->assertSuccessful();
        Mail::assertSent(ShopRuleNotice::class, 1);
        Mail::assertSent(ShopRuleNotice::class, fn (ShopRuleNotice $mail) => $mail->hasTo('office@example.com') && ! $mail->hasTo('ada@example.com') && str_contains($mail->render(), $order->number()) && ! str_contains($mail->render(), 'ada@example.com'));
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $owner->id)->count());
        $this->assertSame([$order->email_hash], DB::table('shop_customer_tags')->where('tag', 'New buyer')->pluck('email_hash')->all());
        $this->assertSame(['done'], ShopRuleRun::query()->where('rule_id', $rule->id)->pluck('state')->all());
        $this->assertCount($sent, $this->messages, 'nothing was asked of the payment company');
    }

    public function test_conditions_choose_which_orders_count(): void
    {
        $song = $this->song();
        $this->rule('paid', ['name' => 'Big', 'options' => ['currency' => 'NGN', 'least' => 300001]]);
        $this->rule('paid', ['name' => 'Enough', 'options' => ['currency' => 'NGN', 'least' => 300000]]);
        $this->rule('paid', ['name' => 'Euro', 'options' => ['currency' => 'EUR', 'least' => 1]]);
        $this->rule('paid', ['name' => 'This one', 'options' => ['product' => $song->id]]);
        $this->rule('paid', ['name' => 'Another one', 'options' => ['product' => $song->id + 1]]);
        $this->rule('paid', ['name' => 'First', 'options' => ['first' => true]]);
        $this->paid();
        $this->travel(1)->minutes();
        $this->paid();
        $this->artisan('shop:rules');
        $counts = ShopRuleRun::query()->join('shop_rules', 'shop_rules.id', '=', 'rule_id')->selectRaw('name, COUNT(*) AS many')->groupBy('name')->pluck('many', 'name')->map(fn ($n) => (int) $n)->all();
        ksort($counts);
        $this->assertSame(['Enough' => 2, 'First' => 1, 'This one' => 2], $counts);
    }

    public function test_an_order_that_waits_too_long_is_told_once(): void
    {
        $this->rule('not_sent', ['options' => ['days' => 2]]);
        $order = $this->paid();
        $order->update(['needs_delivery' => true]);
        $this->artisan('shop:rules');
        Mail::assertNotSent(ShopRuleNotice::class);
        $this->travel(49)->hours();
        $this->artisan('shop:rules');
        $this->artisan('shop:rules');
        Mail::assertSent(ShopRuleNotice::class, 1);
    }

    public function test_something_that_ends_and_comes_back_is_told_again(): void
    {
        $song = $this->song(['type' => 'digital', 'stock' => 5, 'low_at' => 2]);
        $this->rule('low');
        $this->artisan('shop:rules');
        Mail::assertNotSent(ShopRuleNotice::class);
        foreach ([2, 1, 9, 2] as $left) {
            $song->update(['stock' => $left]);
            $this->artisan('shop:rules');
        }
        Mail::assertSent(ShopRuleNotice::class, 2);
        $this->assertSame(2, ShopRuleRun::query()->count());
    }

    public function test_the_figures_of_a_day_a_week_and_a_month_come_once(): void
    {
        $this->travelTo('2026-11-30 09:00:00');
        foreach (['daily', 'weekly', 'monthly'] as $event) {
            $this->rule($event, ['name' => $event]);
        }
        $this->paid();
        $this->artisan('shop:rules');
        Mail::assertNotSent(ShopRuleNotice::class);
        $this->travelTo('2026-12-01 05:00:00');
        $this->artisan('shop:rules');
        Mail::assertNotSent(ShopRuleNotice::class);
        $this->travelTo('2026-12-01 07:10:00');
        $this->artisan('shop:rules');
        $this->artisan('shop:rules');
        Mail::assertSent(ShopRuleNotice::class, 2);
        Mail::assertSent(ShopRuleNotice::class, fn (ShopRuleNotice $mail) => str_contains($text = $mail->render(), '30 November 2026') && str_contains($text, 'Orders: 1') && str_contains($text, '3,000'));
        Mail::assertSent(ShopRuleNotice::class, fn (ShopRuleNotice $mail) => str_contains($mail->render(), 'November 2026') && str_contains($mail->render(), '1 November'));
        $this->travelTo('2026-12-07 07:10:00');
        $this->artisan('shop:rules');
        $this->assertSame(1, ShopRuleRun::query()->whereHas('rule', fn ($q) => $q->where('event', 'weekly'))->count());
    }

    public function test_a_step_that_fails_is_tried_again_later_each_time_and_then_given_up_with_one_warning(): void
    {
        $owner = $this->staff(Role::Owner);
        $rule = $this->rule('paid', ['steps' => ['email', 'tag'], 'options' => ['tag' => 'New buyer']]);
        $this->paid();
        $works = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('no mail for ada@example.com'));
        $this->artisan('shop:rules');
        $run = ShopRuleRun::query()->sole();
        $this->assertSame(['retry', 1], [$run->state, $run->attempts]);
        $this->assertSame(['tag'], $run->steps_done, 'the other step went and is not done again');
        $this->assertStringNotContainsString('ada@', (string) $run->problem);
        $waits = [];
        for ($i = 0; $i < 4; $i++) {
            $waits[] = (int) round(now()->diffInMinutes($run->next_at));
            $this->artisan('shop:rules');
            $this->assertSame($i + 1, $run->refresh()->attempts, 'not before its time');
            $this->travelTo($run->next_at->copy()->addSecond());
            $this->artisan('shop:rules');
            $run->refresh();
        }
        $this->assertSame([5, 10, 20, 40], $waits);
        $this->assertSame(['gave_up', 5, null], [$run->state, $run->attempts, $run->next_at]);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $owner->id)->count());
        $this->signIn($owner)->get('/admin/shop/rules/'.$rule->id)->assertOk()->assertSee('Gave up')->assertSee('Try again');

        Mail::swap($works);
        $this->post('/admin/shop/rules/runs/'.$run->id.'/again')->assertRedirect();
        $this->assertSame('done', $run->refresh()->state);
        Mail::assertSent(ShopRuleNotice::class, 1);
    }

    public function test_a_trial_shows_what_would_have_happened_and_does_nothing(): void
    {
        $order = $this->paid();
        $this->travel(3)->days();
        $rule = $this->rule('paid', ['is_on' => false, 'on_since' => null, 'steps' => ['email', 'notice', 'tag'], 'options' => ['tag' => 'Example']]);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/rules/'.$rule->id.'?trial=1')->assertOk()->assertSee($order->number())->assertSee('Nothing was sent');
        Mail::assertNotSent(ShopRuleNotice::class);
        $this->assertSame([0, 0], [ShopRuleRun::query()->count(), DB::table('shop_customer_tags')->count()]);
    }

    public function test_off_means_off_and_turning_on_again_does_not_do_the_time_between(): void
    {
        $rule = $this->rule('paid');
        $this->signIn($this->staff(Role::Owner));
        $this->put("/admin/shop/rules/{$rule->id}/switch", ['on' => 0])->assertRedirect();
        $this->paid();
        $this->artisan('shop:rules');
        $this->travel(1)->minutes();
        $this->put("/admin/shop/rules/{$rule->id}/switch", ['on' => 1]);
        $this->artisan('shop:rules');
        $this->assertSame(0, ShopRuleRun::query()->count());
        $this->travel(1)->minutes();
        Setting::put('shop.switch.rules', false);
        $this->paid();
        $this->artisan('shop:rules');
        $this->assertSame(0, ShopRuleRun::query()->count(), 'the switch for all of them');
        Setting::put('shop.switch.rules', true);
        $this->artisan('shop:rules');
        $this->assertSame(1, ShopRuleRun::query()->count());
    }

    public function test_only_the_owner_and_administrators_make_rules_and_only_from_the_list(): void
    {
        $form = ['name' => 'Tell me', 'event' => 'paid', 'steps' => ['email'], 'currency' => 'NGN', 'least' => '2500.50'];
        $this->signIn($this->staff(Role::StoreManager))->get('/admin/shop/rules')->assertForbidden();
        $this->post('/admin/shop/rules', $form)->assertForbidden();
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/rules')->assertOk()->assertSee('When this happens');
        $this->post('/admin/shop/rules', ['steps' => ['refund']] + $form)->assertSessionHasErrors('steps.0');
        $this->post('/admin/shop/rules', ['steps' => []] + $form)->assertSessionHasErrors('steps');
        $this->post('/admin/shop/rules', ['event' => 'price_changed'] + $form)->assertSessionHasErrors('event');
        $this->post('/admin/shop/rules', ['event' => 'not_sent'] + $form)->assertSessionHasErrors('days');
        $this->post('/admin/shop/rules', ['steps' => ['tag']] + $form)->assertSessionHasErrors('tag');
        $this->post('/admin/shop/rules', ['event' => 'low', 'steps' => ['tag'], 'tag' => 'x'] + $form)->assertSessionHasErrors('steps');
        $this->assertSame(0, ShopRule::query()->count());
        $this->post('/admin/shop/rules', $form)->assertSessionHasNoErrors()->assertRedirect();
        $rule = ShopRule::query()->sole();
        $this->assertFalse($rule->is_on, 'it starts when the owner turns it on, after a trial');
        $this->assertSame(['currency' => 'NGN', 'least' => 250050], $rule->options);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shop.rule']);
        $this->put('/admin/shop/rules/'.$rule->id, ['name' => 'Other name'] + $form)->assertSessionHasNoErrors();
        $this->assertSame('Other name', $rule->refresh()->name);
        $this->delete('/admin/shop/rules/'.$rule->id)->assertRedirect('/admin/shop/rules');
        $this->assertSame(0, ShopRule::query()->count());
    }

    private function forgets(ShopOrder $order): void
    {
        $this->withReader($order->email_hash)->delete('/reader', ['sure' => 1])->assertSessionHasNoErrors()->assertRedirect('/');
        $this->flushSession();
    }

    private function tagged(): int
    {
        return DB::table('shop_customer_tags')->count();
    }

    public function test_a_buyer_who_was_forgotten_does_not_come_back_with_an_old_order(): void
    {
        $tag = ['steps' => ['tag'], 'options' => ['tag' => 'New buyer']];
        $this->rule('paid', $tag);
        $order = $this->paid();
        $this->artisan('shop:rules');
        $this->assertSame(1, $this->tagged());
        $this->forgets($order);
        $this->assertSame(0, $this->tagged());
        // Another rule looks at the same old order, and the old rule looks again after its history went.
        $this->rule('paid', ['name' => 'Later', 'on_since' => now()->subDay()] + $tag);
        ShopRuleRun::query()->delete();
        $this->artisan('shop:rules');
        $this->assertSame(2, ShopRuleRun::query()->count());
        $this->assertSame(0, $this->tagged());
        foreach (DB::table('shop_rule_runs')->get() as $run) {
            $this->assertStringNotContainsString($order->email_hash, (string) json_encode($run));
        }
        // Who buys again after that is a buyer again.
        $this->paid();
        $this->artisan('shop:rules');
        $this->assertSame(1, $this->tagged());
    }

    public function test_a_buyer_forgotten_while_a_rule_is_at_work_gets_no_tag(): void
    {
        $this->rule('paid', ['steps' => ['email', 'tag'], 'options' => ['tag' => 'New buyer']]);
        $order = $this->paid();
        $works = Mail::getFacadeRoot();
        // The account is deleted in the middle: the run is claimed and read already, its tag is not written yet.
        Mail::shouldReceive('to')->once()->andReturnUsing(function (string $to) use ($order, $works) {
            Rules::forget($order->email_hash);

            return $works->to($to);
        });
        $this->artisan('shop:rules');
        $this->assertSame('done', ShopRuleRun::query()->sole()->state);
        $this->assertSame(0, $this->tagged());
    }

    /** @return list<string> what this person was told */
    private function told(\App\Models\User $user): array
    {
        return array_values(DB::table('notifications')->where('notifiable_id', $user->id)->pluck('data')->all());
    }

    public function test_a_run_of_an_earlier_event_ends_when_the_rule_waits_for_something_else(): void
    {
        $keeper = $this->staff(Role::ProductManager);
        $rule = $this->rule('paid');
        $order = $this->paid();
        $works = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('no mail'));
        $this->artisan('shop:rules');
        $run = ShopRuleRun::query()->sole();
        $this->assertSame('retry', $run->state);
        Mail::swap($works);
        $form = ['name' => 'Example rule', 'event' => 'low', 'steps' => ['notice']];
        $this->signIn($this->staff(Role::Owner))->put('/admin/shop/rules/'.$rule->id, $form)->assertSessionHasNoErrors();
        $this->assertSame(['ended', null], [$run->refresh()->state, $run->next_at]);
        $this->put("/admin/shop/rules/{$rule->id}/switch", ['on' => 1]);
        // One written at the same moment by a look that still knew the old event.
        $late = $rule->runs()->create(['event' => 'paid', 'subject' => 'order:0', 'title' => 'Order '.$order->number().' is paid', 'url' => 'https://example.com/', 'next_at' => now()]);
        $gone = $rule->runs()->create(['event' => 'paid', 'subject' => 'order:1', 'title' => 'Order '.$order->number().' is paid', 'url' => 'https://example.com/', 'state' => 'gave_up']);
        $this->travel(6)->minutes();
        $this->artisan('shop:rules');
        $this->assertSame('ended', $late->refresh()->state);
        $this->post('/admin/shop/rules/runs/'.$gone->id.'/again')->assertSessionHas('message', 'The rule waits for something else now, so this is not done any more.');
        $this->post('/admin/shop/rules/runs/'.$run->id.'/again');
        $this->assertSame(['ended', 'ended'], [$gone->refresh()->state, $run->refresh()->state]);
        $this->assertSame([], $this->told($keeper), 'who sees the stock hears nothing about an order');
        Mail::assertNotSent(ShopRuleNotice::class);
    }

    public function test_the_same_thing_is_told_again_when_a_rule_comes_back_to_its_first_event(): void
    {
        $this->song(['type' => 'digital', 'stock' => 1, 'low_at' => 2]);
        $rule = $this->rule('low');
        $this->artisan('shop:rules');
        $this->signIn($this->staff(Role::Owner));
        foreach (['paid', 'low'] as $event) {
            $this->put('/admin/shop/rules/'.$rule->id, ['name' => 'Example rule', 'event' => $event, 'steps' => ['email']])->assertSessionHasNoErrors();
        }
        $this->put("/admin/shop/rules/{$rule->id}/switch", ['on' => 1]);
        $this->artisan('shop:rules');
        Mail::assertSent(ShopRuleNotice::class, 2);
    }

    public function test_who_reads_the_history_of_the_rules_may_see_everything_in_it(): void
    {
        $this->assertArrayNotHasKey('shop.settings', Role::GRANTABLE);
        foreach (array_filter(Role::cases(), fn (Role $role) => $role->can('shop.settings')) as $role) {
            foreach (RuleEvent::cases() as $event) {
                $this->assertTrue($role->can($event->ability()), $role->value.' and '.$event->value);
            }
        }
    }

    public function test_the_regular_work_of_the_shop_is_seen_and_a_rule_tells_when_it_stands_still(): void
    {
        $run = function (string $command, int $code): void {
            event(new CommandStarting($command, new ArrayInput([]), new NullOutput));
            event(new CommandFinished($command, new ArrayInput([]), new NullOutput, $code));
        };
        $run('shop:reconcile', 0);
        $run('articles:publish-due', 0);
        $this->assertSame(['shop:reconcile'], DB::table('shop_tasks')->pluck('command')->all(), 'the work of the newsroom is not touched');
        $this->rule('work_late');
        $this->artisan('shop:rules');
        Mail::assertNotSent(ShopRuleNotice::class);
        $this->travel(4)->hours();
        $this->artisan('shop:rules');
        Mail::assertSent(ShopRuleNotice::class, 1);
        $run('shop:reconcile', 1);
        $this->signIn($this->staff(Role::Owner))->get('/admin/shop/regular-work')->assertOk()->assertSee('Payments that got no answer')->assertSee('It did not finish');
        $this->post('/admin/shop/regular-work', ['task' => 'migrate'])->assertSessionHasErrors('task');
        $this->post('/admin/shop/regular-work', ['task' => 'shop:remind'])->assertSessionHasErrors('task');
        $this->post('/admin/shop/regular-work', ['task' => 'shop:reconcile'])->assertSessionHasNoErrors()->assertRedirect();
        $this->signIn($this->staff(Role::StoreManager))->get('/admin/shop/regular-work')->assertForbidden();
    }

    public function test_every_event_on_the_list_can_be_looked_for(): void
    {
        $this->paid();
        foreach (RuleEvent::cases() as $event) {
            $rule = $this->rule($event->value, ['name' => $event->value, 'options' => ['days' => 1, 'hours' => 1]]);
            $this->assertIsArray(app(Rules::class)->trial($rule), $event->value);
        }
        $this->travel(2)->days();
        $this->artisan('shop:rules')->assertSuccessful();
        Http::assertNothingSent();
    }
}
