<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ReturnAlert;
use App\Mail\ReturnNews;
use App\Models\AuditLog;
use App\Models\PaymentAttempt;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Services\Comments\CommentGuard;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Finance\Seller;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Support\Phrases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ReadsPhrases;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** COM-12-018: one button in the office cancels an order nobody sent yet, the way a buyer's own withdrawal does. SIMULATION: no real money. */
class ShopCancelOrderTest extends TestCase
{
    use ReadsPhrases, RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        Setting::put('shop.notify_email', 'office@example.com');
    }

    private function stop(ShopOrder $order, array $with = [], Role $role = Role::StoreManager): TestResponse
    {
        return $this->signIn($this->staff($role))->post(route('admin.shop.order.cancel', $order), $with + ['reason' => 'shop_none', 'sure' => '1']);
    }

    public function test_one_button_stops_the_order_and_the_money_waits_for_the_payment_company(): void
    {
        $order = $this->bought($shirt = $this->shirt(), ['M' => 2, 'L' => 1]);
        $this->assertSame([8, 9], [$this->left($shirt), $this->left($shirt, 'L')]);
        $this->signIn($this->staff(Role::StoreManager))->get(route('admin.shop.order', $order))->assertOk()->assertSee('Cancel this order');
        $answer = $this->stop($order, ['answer' => 'Example: we are sorry.']);
        $return = ShopReturn::query()->sole();
        // As shipped, this site sends no money: somebody gives it back in Paystack first, and then writes it down on the usual page.
        $answer->assertSessionHasNoErrors()->assertRedirect(route('admin.shop.returns.show', $return));
        $this->assertSame([ShopReturn::WITHDRAWAL, 'shop_none', ShopReturn::APPROVED, false, null], [$return->kind, $return->reason, $return->status, $return->send_back, $return->refund_key]);
        $this->assertSame([10, 10], [$this->left($shirt), $this->left($shirt, 'L')], 'the pieces are back in the stock');
        $this->assertSame([ShopOrder::PAID, 'stopped', false], [$order->refresh()->status, $order->shipping_state, $order->toSend()]);
        $this->assertSame(0, ShopRefund::query()->count(), 'nothing says that money went back');
        $this->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('Cancelled order '.$return->number)->assertSee('We do not have it any more')->assertSee('First give the money back in your Paystack account')->assertDontSee('The buyer withdrew')->assertDontSee('Accept it');
        $this->get(route('admin.shop.returns'))->assertSee($return->number);
        // The buyer hears it once, in words that say who did it. The office did it itself, so it gets no email.
        Mail::assertSentCount(1 + $this->receipts());
        $mail = Mail::sent(ReturnNews::class)->sole();
        $this->assertTrue($mail->hasTo('ada@example.com'));
        $text = $mail->render();
        $this->assertSame('We cancelled your order '.$order->number(), $mail->subject);
        foreach (['nothing of it will be sent', 'Example: we are sorry.', 'We give your money back'] as $words) {
            $this->assertStringContainsString($words, $text);
        }
        $this->assertStringNotContainsString('withdr', $text);
        Mail::assertNotSent(ReturnAlert::class);
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertOk()->assertSee('We cancelled this order on')->assertDontSee('You withdrew')->assertDontSee('I want to keep it');

        $this->step($return, 'money', ['extras' => 'back'], Role::StoreManager)->assertSessionHasNoErrors();
        $this->assertSame([ShopOrder::REFUNDED, 3500], [$order->refresh()->status, ShopRefund::query()->sole()->amount_minor]);
        $this->assertSame([10, 10], [$this->left($shirt), $this->left($shirt, 'L')], 'not a second time');
    }

    private function receipts(): int
    {
        return Mail::sent(\App\Mail\ShopReceipt::class)->count() + Mail::sent(\App\Mail\ShopOrderAlert::class)->count();
    }

    public function test_with_refunds_on_the_refund_is_asked_for_and_nobody_is_told_that_money_moved(): void
    {
        Setting::put('shop.switch.refunds', true);
        $order = $this->bought($this->shirt(), ['M' => 1], ['wrap_minor' => 300, 'amount_minor' => 1800]);
        $this->stop($order)->assertSessionHasNoErrors();
        $return = ShopReturn::query()->sole();
        $refund = ShopRefund::query()->sole();
        $this->assertSame([ShopRefund::ASKED, 1800, $return->refund_key, 800], [$refund->state, $refund->amount_minor, $refund->uuid, $return->extras_minor]);
        $this->assertSame([ShopReturn::DONE, ShopOrder::PAID], [$return->status, $order->refresh()->status]);
        Http::assertNothingSent();
        $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->assertDontSee('We gave you')->assertDontSee('You get');
    }

    public function test_it_is_written_down_who_did_it_and_why_without_the_words_for_the_buyer(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $this->stop($order, ['reason' => 'shop_address', 'answer' => 'Example words for ada@example.com']);
        $entry = AuditLog::query()->where('event', 'shop.order_cancelled')->sole();
        $this->assertSame(['shop_address', ShopReturn::query()->sole()->number], [$entry->context['reason'], $entry->context['number']]);
        $this->assertStringNotContainsString('ada@example.com', json_encode($entry->getAttributes()));
        $this->assertStringNotContainsString('Example words', json_encode(DB::table('shop_returns')->get()), 'encrypted');
        $this->get(route('admin.shop.order', $order))->assertSee('Cancelled by the shop')->assertDontSee('Cancel this order');
    }

    public function test_only_the_right_people_and_only_with_a_reason(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1]);
        foreach ([Role::CustomerSupport, Role::FinanceManager, Role::WarehouseManager, Role::Editor] as $role) {
            $this->stop($order, [], $role)->assertForbidden();
        }
        $this->signIn($this->staff(Role::CustomerSupport))->get(route('admin.shop.order', $order))->assertOk()->assertDontSee('Cancel this order');
        $this->stop($order, ['reason' => 'withdraw'])->assertSessionHasErrors('reason');
        $this->stop($order, ['sure' => null])->assertSessionHasErrors('sure');
        $this->assertSame(0, ShopReturn::query()->count());
    }

    public function test_an_order_that_is_packed_sent_or_in_a_return_is_not_cancelled_and_nothing_is_left_behind(): void
    {
        $order = $this->bought($shirt = $this->shirt(), ['M' => 2]);
        $no = function (string $says) use ($order, $shirt): void {
            $before = [ShopReturn::query()->count(), Mail::sent(ReturnNews::class)->count(), $this->left($shirt)];
            $this->stop($order->refresh())->assertSessionHasErrors('cancel');
            $this->assertStringContainsString($says, session('errors')->first('cancel'));
            $this->assertSame($before, [ShopReturn::query()->count(), Mail::sent(ReturnNews::class)->count(), $this->left($shirt)]);
        };
        app(Parcels::class)->pack($order, [$order->items->first()->id => 1], [], null, false, (string) Str::uuid());
        $no('Unpack');
        $parcel = $order->shipments()->firstOrFail();
        app(Parcels::class)->move($parcel, Shipment::SENT, null, false, [], null);
        $no('sent already');
        app(Parcels::class)->sendRest($order->refresh(), null);
        $no('sent already');
        $this->get(route('admin.shop.order', $order))->assertDontSee('Cancel this order');

        $second = $this->bought($shirt, ['L' => 1]);
        app(Returns::class)->withdraw($second->number(), 'ada@example.com', (string) Str::uuid());
        $this->stop($second)->assertSessionHasErrors('cancel');
        $this->assertSame(1, $second->returns()->count());
        $third = $this->bought($shirt, ['L' => 1]);
        $this->stop($third)->assertSessionHasNoErrors();
        $this->stop($third)->assertSessionHasErrors('cancel');
        $this->assertSame(1, $third->returns()->count(), 'pressed twice');
        $third->forceFill(['status' => ShopOrder::REFUNDED])->save();
        $this->stop($third)->assertSessionHasErrors('cancel');
    }

    public function test_an_order_that_cost_nothing_is_finished_at_once(): void
    {
        $order = $this->bought($shirt = $this->shirt(), ['M' => 1], ['discount_minor' => 1500, 'amount_minor' => 0, 'provider' => 'free']);
        $this->stop($order)->assertSessionHasNoErrors();
        $this->assertSame([ShopReturn::DONE, null], [ShopReturn::query()->sole()->status, ShopReturn::query()->sole()->refund_key]);
        $this->assertSame([10, 0, false], [$this->left($shirt), ShopRefund::query()->count(), $order->refresh()->toSend()]);
    }

    /** Somebody asked for the refund before. Until it is finished or refused nobody can say that all is done. */
    public function test_a_refund_that_waits_for_a_yes_keeps_the_case_open(): void
    {
        Setting::put('shop.switch.refunds', true);
        $order = $this->bought($this->shirt(), ['M' => 1]);
        $this->signIn($this->staff(Role::StoreManager))->post(route('admin.shop.refunds.ask', $order), ['reason' => 'Example', 'amount' => '15.00', 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $refund = ShopRefund::query()->sole();
        $answer = $this->stop($order);
        $return = ShopReturn::query()->sole();
        $answer->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('paid nothing', session('message'));
        $this->assertStringContainsString('asked for before', session('message'));
        $this->assertSame([ShopReturn::APPROVED, false], [$return->status, $order->refresh()->toSend()]);
        $this->get(route('admin.shop.returns.show', $return))->assertOk()->assertSee('A refund of this order was asked for before')->assertDontSee('Write it down</button>', false);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.refunds.decline', $refund), ['reason' => 'Example'])->assertSessionHasNoErrors();
        $this->get(route('admin.shop.returns.show', $return))->assertOk()->assertDontSee('was asked for before');
        $this->step($return, 'money', ['extras' => 'back'], Role::StoreManager)->assertSessionHasNoErrors();
        $this->assertSame([ShopReturn::DONE, 1500], [$return->refresh()->status, $return->refund_minor]);
    }

    public function test_points_that_paid_for_all_of_it_come_back(): void
    {
        $order = $this->bought($shirt = $this->shirt(), ['M' => 1], ['points_minor' => 1500, 'points_used' => 100, 'amount_minor' => 0, 'provider' => 'free']);
        $this->points($order, 50);
        $this->stop($order)->assertSessionHasNoErrors();
        $this->assertStringContainsString('paid nothing', session('message'));
        $this->assertSame([150, 10, ShopReturn::DONE, ShopOrder::REFUNDED], [Loyalty::balance($order->email_hash), $this->left($shirt), ShopReturn::query()->sole()->status, $order->refresh()->status]);

        // The buyer's own withdrawal, before anything was sent: closing it does the same.
        $second = $this->bought($shirt, ['L' => 1], ['points_minor' => 1500, 'points_used' => 100, 'amount_minor' => 0, 'provider' => 'free']);
        $this->points($second, 0);
        $this->assertSame(0, Loyalty::balance($second->email_hash));
        app(Returns::class)->withdraw($second->number(), 'ada@example.com', (string) Str::uuid());
        $return = $second->returns()->sole();
        $this->step($return, 'approve', ['send_back' => '0'], Role::StoreManager)->assertSessionHasNoErrors();
        $this->step($return, 'close', ['answer' => 'Example'], Role::StoreManager)->assertSessionHasNoErrors();
        $this->assertSame([100, ShopOrder::REFUNDED, 10], [Loyalty::balance($second->email_hash), $second->refresh()->status, $this->left($shirt, 'L')]);
    }

    public function test_points_come_back_too_for_an_order_with_a_file_or_ended_in_two_parts(): void
    {
        $paid = ['points_minor' => 1500, 'points_used' => 100, 'amount_minor' => 0, 'provider' => 'free'];
        $order = $this->bought($shirt = $this->shirt(), ['M' => 1], $paid);
        $order->items()->create(['product_id' => \App\Models\Product::query()->create(['name' => 'Example song', 'slug' => 'example-song-'.uniqid(), 'type' => 'music', 'price_minor' => 500, 'currency' => 'USD', 'published' => true])->id, 'name' => 'Example song', 'unit_minor' => 500, 'quantity' => 1]);
        $order->update(['items_minor' => $order->items_minor + 500]);
        $this->points($order, 0);
        $this->stop($order)->assertSessionHasNoErrors();
        $this->assertSame([100, ShopOrder::REFUNDED], [Loyalty::balance($order->email_hash), $order->refresh()->status]);

        // One line today and the other one tomorrow: with the last one nothing is left, and the points come back once.
        $second = $this->bought($shirt, ['M' => 1, 'L' => 1], $paid);
        $this->points($second, 0);
        foreach ($second->items()->orderBy('id')->get() as $n => $line) {
            $return = app(Returns::class)->ask($second->refresh(), [$line->id => 1], [], ['reason' => 'mind', 'wish' => 'money'], [], (string) Str::uuid());
            $this->step($return, 'approve', ['send_back' => '0'], Role::StoreManager)->assertSessionHasNoErrors();
            $this->step($return, 'close', ['answer' => 'Example'], Role::StoreManager)->assertSessionHasNoErrors();
            $this->assertSame([$n * 100, $n === 0 ? ShopOrder::PAID : ShopOrder::REFUNDED], [Loyalty::balance($second->email_hash), $second->refresh()->status]);
        }
        $this->assertSame([10, 10], [$this->left($shirt), $this->left($shirt, 'L')]);
    }

    /** They had this many besides, and the order took its own. */
    private function points(ShopOrder $order, int $besides): void
    {
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $order->email_hash, 'created_at' => now()]);
        DB::table('loyalty_entries')->where('order_id', $order->id)->delete();
        Loyalty::write($order->email_hash, 'changed', $besides + $order->points_used - Loyalty::balance($order->email_hash));
        Loyalty::write($order->email_hash, 'used', -$order->points_used, $order->id);
    }

    public function test_the_papers_are_those_of_a_withdrawal(): void
    {
        app(Seller::class)->save(['name' => 'Example Seller Ltd', 'street' => '1 Example Road', 'city' => 'Exampletown 12345', 'country' => 'Exampleland', 'tax_number' => 'EX-TAX-1', 'no_tax_note' => 'Example wording of an adviser.', 'confirmed' => '1'], $this->staff(Role::Owner));
        $this->travel(1)->minutes();
        $order = $this->bought($this->shirt(), ['M' => 2]);
        app(Documents::class)->of($order);
        $this->stop($order)->assertSessionHasNoErrors();
        $this->step(ShopReturn::query()->sole(), 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        app(Documents::class)->of($order->refresh());
        $this->assertSame([['invoice', 2500], ['cancellation', 2500]], app(Documents::class)->of($order->refresh())->map(fn (ShopDocument $d) => [$d->kind, $d->amount_minor])->all());
        $this->assertSame(1, PaymentAttempt::query()->count());
    }

    public function test_german_buyers_read_it_in_german_and_it_is_in_their_file(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 1], ['language' => 'de']);
        $this->stop($order)->assertSessionHasNoErrors();
        $return = ShopReturn::query()->sole();
        session()->forget('message'); // what the office read
        $page = $this->sentences((string) $this->get('/shop/order/'.$order->uuid.'/return/'.$return->uuid)->getContent(), '//main//section');
        foreach (array_filter($page, fn (string $one) => str_contains($one, 'ancelled')) as $one) {
            $this->assertNotNull($this->phrase('de', $one), $one);
        }
        $this->assertStringContainsString('ancelled', implode(' ', $page));
        Mail::assertSent(ReturnNews::class, function (ReturnNews $mail) use ($order): bool {
            $this->assertSame(0, preg_match('/\b(We|this|order|money|sent)\b/', (string) preg_replace('~https?://\S+~', '', $mail->render())), $mail->render());
            $this->assertNotNull(Phrases::line('de', 'We cancelled your order '.$order->number()));

            return true;
        });
        $kept = Returns::exported(app(CommentGuard::class)->emailHash('ada@example.com'));
        $this->assertSame('We do not have it any more', $kept[0]['why']);
    }
}
