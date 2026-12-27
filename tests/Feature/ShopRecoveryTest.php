<?php

namespace Tests\Feature;

use App\Mail\ShopMoneyAlert;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopReceipt;
use App\Mail\ShopRefunded;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\StockHold;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\ShopCheckout;
use App\Support\Tables;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BrokenCache;
use Tests\Support\FakePaystackShop;
use Tests\TestCase;

/** The shop's regular check after something went wrong. SIMULATION: example orders and a pretend Paystack. */
class ShopRecoveryTest extends TestCase
{
    use BrokenCache, FakePaystackShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
    }

    /** Paid, and its receipt did not leave. */
    private function withoutReceipt(string $email): ShopOrder
    {
        $order = $this->paidOrder($email);
        ShopOrder::query()->whereKey($order->id)->update(['receipt_sent_at' => null]);

        return $order;
    }

    /** Paid at Paystack, and nobody told us. */
    private function unheard(string $email = 'chidi@example.com'): ShopOrder
    {
        $order = $this->buys(null, $email);
        $this->opens($order);
        $this->atPaystack($order);

        return $order;
    }

    public function test_an_order_that_cannot_be_read_stops_neither_payments_nor_other_receipts_nor_the_daily_clean_up(): void
    {
        $old = $this->buys(null, 'old@example.com');
        $this->travel(31)->days();
        $bad = $this->withoutReceipt('ada@example.com');
        DB::table('shop_orders')->where('id', $bad->id)->update(['email' => 'written with another key']);
        $good = $this->withoutReceipt('bola@example.com');
        $unheard = $this->unheard();
        $this->travel(15)->minutes();
        Mail::fake();

        $this->artisan('shop:reconcile', ['--all' => true])->assertFailed();

        $this->assertTrue($unheard->refresh()->isPaid(), 'the payment was found');
        Mail::assertSent(ShopReceipt::class, fn (ShopReceipt $mail) => $mail->hasTo('bola@example.com'));
        $this->assertNotNull($good->refresh()->receipt_sent_at);
        $this->assertNull(DB::table('shop_orders')->where('id', $bad->id)->value('receipt_sent_at'));
        $this->assertNull(ShopOrder::query()->find($old->id), 'the daily clean-up ran');
    }

    /** @return array<string, array{0: string}> */
    public static function parts(): array
    {
        return ['the list of receipts' => ['receipt_sent_at is null'], 'print files' => ['artwork_id is not null'], 'pieces held too long' => ['from stock_holds where until <=']];
    }

    #[DataProvider('parts')]
    public function test_no_broken_part_stops_the_payment_check_or_the_parts_after_it(string $sql): void
    {
        $unheard = $this->unheard();
        $this->travel(2)->hours();
        $hold = StockHold::query()->create(['order_id' => $unheard->id, 'product_id' => Product::query()->sole()->id, 'option' => 'M', 'quantity' => 1, 'until' => now()->subHour()]);
        $broken = 0;
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($sql, &$broken): void {
            if (str_contains(str_replace(['"', '`'], '', $query->sql), $sql)) {
                $broken++;
                throw new RuntimeException('This part is broken.');
            }
        });

        $this->artisan('shop:reconcile')->assertFailed();

        $this->assertSame(1, $broken);
        $this->assertTrue($unheard->refresh()->isPaid());
        str_contains($sql, 'stock_holds') ?: $this->assertNull(StockHold::query()->find($hold->id));
    }

    public function test_a_payment_nobody_heard_of_for_three_weeks_is_found_by_the_daily_check(): void
    {
        $order = $this->unheard();
        $this->travel(29)->days();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->assertSame(ShopOrder::PENDING, $order->refresh()->status, 'the hourly check looks back two days');
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertTrue($order->refresh()->isPaid());
    }

    /** An order with two payment pages, both paid. */
    private function paidTwice(): ShopOrder
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'failed');
        $this->opens($order);
        $this->assertSame(2, $order->attempts()->count());
        $this->atPaystack($order);

        return $order;
    }

    public function test_a_second_payment_nobody_heard_of_for_three_weeks_is_found_too(): void
    {
        $order = $this->paidTwice();
        $this->atPaystack($order, 'success', [], 2);
        $this->travel(20)->days();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertTrue($order->refresh()->isPaid());
        $this->assertSame(1, $order->attempts()->where('state', PaymentAttempt::EXTRA)->count(), 'somebody has to give it back');
    }

    public function test_a_second_payment_of_an_order_paid_before_the_outage_is_found_after_it(): void
    {
        $order = $this->paidTwice();
        unset($this->payments['nms-'.$order->uuid]);
        $this->atPaystack($order, 'success', [], 2);
        $this->assertTrue(app(ShopCheckout::class)->confirm($order));
        $this->atPaystack($order);
        $this->travel(20)->days();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame(1, $order->attempts()->where('state', PaymentAttempt::EXTRA)->count());
    }

    public function test_a_second_payment_is_looked_for_after_an_outage_of_any_length(): void
    {
        $order = $this->paidTwice();
        $this->atPaystack($order, 'success', [], 2);
        $this->travel(40)->days();
        // The first run asks about the order before it would delete it, and finds it paid; the second one finds the other payment.
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertTrue($order->refresh()->isPaid());
        $this->travel(1)->days();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $this->assertSame(1, $order->attempts()->where('state', PaymentAttempt::EXTRA)->count());
    }

    /** Paid while the mail server is down. */
    private function paidWithoutMail(string $email = 'ada@example.com'): ShopOrder
    {
        Setting::put('shop.notify_email', 'office@example.org');
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        Mail::swap(new MailManager(app()));
        $order = $this->paidOrder($email);
        $this->assertNull($order->receipt_sent_at);
        Mail::fake();

        return $order;
    }

    public function test_the_office_hears_of_an_order_when_mail_works_again_and_only_once(): void
    {
        $order = $this->paidWithoutMail();
        $this->travel(5)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertNothingSent();
        $this->travel(10)->minutes();
        foreach ([[], [], ['--all' => true]] as $with) {
            $this->artisan('shop:reconcile', $with)->assertSuccessful();
        }
        Mail::assertSent(ShopOrderAlert::class, 1);
        Mail::assertSent(ShopOrderAlert::class, fn (ShopOrderAlert $mail) => $mail->hasTo('office@example.org') && $mail->order->is($order));
        Mail::assertSent(ShopReceipt::class, 1);
        $this->assertEquals(now()->toDateTimeString(), $order->refresh()->office_told_at?->toDateTimeString());
    }

    public function test_the_office_hears_of_an_order_whose_receipt_cannot_be_written(): void
    {
        Setting::put('shop.notify_email', 'office@example.org');
        $order = $this->unheard();
        DB::table('shop_orders')->where('id', $order->id)->update(['email' => 'written with another key']);
        $this->travel(15)->minutes();
        $this->artisan('shop:reconcile');
        $this->assertSame(ShopOrder::PAID, DB::table('shop_orders')->where('id', $order->id)->value('status'));
        Mail::assertSent(ShopOrderAlert::class, 1);
    }

    public function test_in_normal_running_the_office_is_told_once(): void
    {
        Setting::put('shop.notify_email', 'office@example.org');
        $order = $this->paidOrder();
        $this->assertNotNull($order->office_told_at);
        $this->travel(15)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        Mail::assertSent(ShopOrderAlert::class, 1);
    }

    /** The hourly and the daily check, or one that the office starts by hand, can run at the same time. */
    public function test_two_checks_at_once_send_each_email_once(): void
    {
        $order = $this->paidWithoutMail();
        $this->travel(15)->minutes();
        config(['mail.default' => 'array']);
        Mail::swap(new MailManager(app()));
        $inside = 0;
        Event::listen(MessageSending::class, function () use (&$inside): void {
            // While the first one hands this email over, the second one looks for emails that did not leave.
            if ($inside++ === 0) {
                app(ShopCheckout::class)->resendReceipts();
            }
        });
        app(ShopCheckout::class)->resendReceipts();
        app(ShopCheckout::class)->resendReceipts();
        $to = collect(Mail::mailer('array')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress())->sort()->values()->all();
        $this->assertSame(['ada@example.com', 'office@example.org'], $to);
        $this->assertNotNull($order->refresh()->office_told_at);
    }

    /** Paid before this version, or while the version before it ran: whether the office was told is not known, so nothing is sent. */
    public function test_an_order_of_the_earlier_version_causes_no_late_email(): void
    {
        Setting::put('shop.notify_email', 'office@example.org');
        $order = $this->paidOrder();
        ShopOrder::query()->whereKey($order->id)->update(['office_due_at' => null, 'office_told_at' => null]);
        Mail::fake();
        $this->travel(15)->minutes();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_nobody_is_told_late_when_no_address_was_set_as_the_order_was_paid(): void
    {
        $this->paidOrder();
        Setting::put('shop.notify_email', 'office@example.org');
        $this->travel(15)->minutes();
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertNotSent(ShopOrderAlert::class);
    }

    public function test_orders_are_paid_and_told_before_the_database_change_has_run(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking columns away would end the test database transaction here.');
        }
        Setting::put('shop.notify_email', 'office@example.org');
        $change = require database_path('migrations/2026_12_30_0501_when_the_office_was_told.php');
        $change->down();
        $this->assertFalse(Schema::hasColumn('shop_orders', 'office_told_at'));
        $order = $this->paidOrder();
        $this->assertTrue($order->isPaid());
        Mail::assertSent(ShopOrderAlert::class, 1);
        $this->travel(15)->minutes();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        $change->up();
        $this->artisan('shop:reconcile', ['--all' => true])->assertSuccessful();
        Mail::assertSent(ShopOrderAlert::class, 1);
    }

    /** Paid, and then paid a second time on the older page. Nobody has looked since. */
    private function secondPayment(?string $office = 'office@example.org'): ShopOrder
    {
        Setting::put('shop.notify_email', $office);
        $order = $this->paidTwice();
        unset($this->payments['nms-'.$order->uuid]);
        $this->atPaystack($order, 'success', [], 2);
        $this->assertTrue(app(ShopCheckout::class)->confirm($order));
        $this->atPaystack($order);
        $this->travel(15)->minutes();

        return $order;
    }

    public function test_a_money_warning_leaves_later_when_the_mail_server_was_away(): void
    {
        $order = $this->secondPayment();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        Mail::swap(new MailManager(app()));
        $this->artisan('shop:reconcile');
        $this->assertSame(1, $order->attempts()->where('state', PaymentAttempt::EXTRA)->count());
        Mail::fake();
        $this->travel(15)->minutes();
        foreach ([[], [], ['--all' => true]] as $with) {
            $this->artisan('shop:reconcile', $with)->assertSuccessful();
        }
        Mail::assertSent(ShopMoneyAlert::class, 1);
        Mail::assertSent(ShopMoneyAlert::class, fn (ShopMoneyAlert $mail) => $mail->hasTo('office@example.org') && $mail->order->is($order) && str_contains($mail->render(), 'paid twice'));
    }

    public function test_a_money_warning_does_not_need_the_cache(): void
    {
        $this->secondPayment();
        $this->app->forgetScopedInstances();
        Cache::store()->setStore($this->brokenStore());
        $this->artisan('shop:reconcile');
        Mail::assertSent(ShopMoneyAlert::class, 1);
    }

    public function test_a_money_warning_is_sent_once_in_normal_running_and_waits_for_an_address(): void
    {
        $order = $this->secondPayment(null);
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertNotSent(ShopMoneyAlert::class);
        Setting::put('shop.notify_email', 'office@example.org');
        $this->travel(15)->minutes();
        foreach ([1, 2, 3] as $hour) {
            $this->artisan('shop:reconcile')->assertSuccessful();
        }
        Mail::assertSent(ShopMoneyAlert::class, 1);
        $this->assertSame(1, DB::table('shop_money_alerts')->where('order_id', $order->id)->whereNotNull('told_at')->count());
    }

    public function test_a_money_warning_leaves_before_the_database_change_has_run(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Taking columns away would end the test database transaction here.');
        }
        $this->secondPayment();
        Schema::drop('shop_money_alerts');
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        $this->artisan('shop:reconcile')->assertSuccessful();
        Mail::assertSent(ShopMoneyAlert::class, 1);
    }

    /** Two refunds are done and their buyers wait for the email. What belongs to the first one breaks. */
    public function test_one_refund_that_cannot_be_told_does_not_stop_the_others(): void
    {
        $refunds = collect(['ada@example.com', 'bola@example.com'])->map(function (string $email): ShopRefund {
            $order = $this->paidOrder($email);

            return ShopRefund::query()->forceCreate(['uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'attempt_id' => $order->attempts()->sole()->id, 'amount_minor' => $order->amount_minor, 'currency' => $order->currency,
                'state' => ShopRefund::DONE, 'extra' => false, 'by_hand' => false, 'put_back' => false, 'done_at' => now()]);
        });
        $this->travel(15)->minutes();
        $first = $refunds[0]->order_id;
        // The first order cannot be closed.
        Event::listen('eloquent.updating: '.ShopOrder::class, function (ShopOrder $order) use ($first): void {
            if ($order->id === $first) {
                throw new RuntimeException('It cannot be written.');
            }
        });
        $this->artisan('shop:reconcile')->assertFailed();
        $this->assertSame(ShopOrder::REFUNDED, $refunds[1]->order->refresh()->status);
        Mail::assertSent(ShopRefunded::class, fn (ShopRefunded $mail) => $mail->hasTo('bola@example.com'));
        Mail::assertSent(ShopRefunded::class, fn (ShopRefunded $mail) => $mail->hasTo('ada@example.com'));
    }

    public function test_two_checks_at_once_tell_a_buyer_about_a_refund_once(): void
    {
        $order = $this->paidOrder();
        ShopRefund::query()->forceCreate(['uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'attempt_id' => $order->attempts()->sole()->id, 'amount_minor' => $order->amount_minor, 'currency' => $order->currency,
            'state' => ShopRefund::DONE, 'extra' => false, 'by_hand' => false, 'put_back' => false, 'done_at' => now()]);
        $this->travel(15)->minutes();
        config(['mail.default' => 'array']);
        Mail::swap(new MailManager(app()));
        $inside = 0;
        Event::listen(MessageSending::class, function () use (&$inside): void {
            if ($inside++ === 0) {
                app(Refunds::class)->reconcile();
            }
        });
        app(Refunds::class)->reconcile();
        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
    }
}
