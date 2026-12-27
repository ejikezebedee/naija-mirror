<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ShopOrder;
use App\Services\Shop\Finance\Documents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\FakePaystackShop;
use Tests\TestCase;

/** What the office asks after a copy of the site was put back. SIMULATION: example orders and a pretend Paystack. */
class ShopAfterRestoreTest extends TestCase
{
    use FakePaystackShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePaystack();
    }

    /** @param  array<string, mixed>  $with */
    private function restored(array $with = []): array
    {
        $code = Artisan::call('shop:after-restore', $with);

        return [$code, Artisan::output()];
    }

    /** Known at Paystack only: the order came after the copy was made. @param  array<string, mixed>  $with */
    private function lost(array $with = [], string $before = 'nms-'): string
    {
        $reference = $before.Str::uuid();
        $this->payments[$reference] = $with + ['id' => 7000 + count($this->payments), 'domain' => 'test', 'reference' => $reference, 'status' => 'success', 'amount' => 1234500, 'requested_amount' => 1200000, 'currency' => 'NGN',
            'paid_at' => now()->subDays(3)->toIso8601ZuluString(), 'customer' => ['email' => 'secret.buyer@example.com', 'customer_code' => 'CUS_secret', 'first_name' => 'Secretname', 'phone' => '0800secret'], 'ip_address' => '192.0.2.7', 'authorization' => ['last4' => '4081']];

        return $reference;
    }

    /** @return array<string, mixed> everything the command could have changed */
    private function kept(): array
    {
        return collect(['shop_orders', 'payment_attempts', 'shop_order_events', 'shop_documents', 'shop_document_series', 'audit_logs', 'settings'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->get()->toJson()])->all();
    }

    public function test_it_lists_payments_without_an_order_and_writes_nothing(): void
    {
        $known = $this->paidOrder();
        $this->payments['nms-'.$known->uuid]['paid_at'] = now()->subDays(2)->toIso8601ZuluString();
        $lost = $this->lost();
        $declined = $this->lost(['status' => 'failed']);
        $older = $this->lost(['paid_at' => now()->subDays(20)->toIso8601ZuluString()]);
        $member = $this->lost([], 'nm-');
        Mail::fake();
        $before = $this->kept();

        [$code, $said] = $this->restored();

        $this->assertSame(0, $code);
        $this->assertStringContainsString($lost, $said);
        $this->assertStringContainsString('₦12,345', $said);
        $this->assertStringContainsString(now()->subDays(3)->toDateString(), $said);
        foreach ([$known->uuid, $known->number(), $declined, $older, $member, 'secret', 'Secret', '4081', '192.0.2.7'] as $not) {
            $this->assertStringNotContainsString($not, $said);
        }
        $this->assertSame($before, $this->kept());
        Mail::assertNothingSent();

        $this->assertStringContainsString($older, $this->restored(['--since' => now()->subDays(30)->toDateString()])[1]);
        $this->assertStringNotContainsString($lost, $this->restored(['--since' => now()->subDay()->toDateString()])[1]);
    }

    public function test_it_reads_the_whole_list_and_says_when_it_could_not(): void
    {
        $first = $this->lost();
        for ($i = 0; $i < 120; $i++) {
            $last = $this->lost();
        }
        [$code, $said] = $this->restored();
        $this->assertSame(0, $code);
        $this->assertStringContainsString($first, $said);
        $this->assertStringContainsString($last, $said);
        $this->assertSame(121, substr_count($said, '| nms-'));

        $this->paymentList = 'one page';
        [$code, $said] = $this->restored();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not be read', $said);
        $this->assertStringNotContainsString('Every payment', $said);
    }

    public function test_it_trusts_the_status_and_the_day_only_when_it_sees_them(): void
    {
        $this->paymentList = 'everything';
        $declined = $this->lost(['status' => 'failed']);
        $older = $this->lost(['paid_at' => now()->subDays(20)->toIso8601ZuluString()]);
        [$code, $said] = $this->restored();
        $this->assertSame(0, $code);
        $this->assertStringNotContainsString($declined, $said);
        $this->assertStringNotContainsString($older, $said);
        $this->assertStringContainsString('Every payment', $said);
    }

    /** The buyer opened a second payment page after the copy was made, and paid there. */
    public function test_it_names_a_second_payment_that_this_copy_does_not_know(): void
    {
        $order = $this->buys();
        $this->opens($order);
        $this->atPaystack($order, 'success', ['paid_at' => now()->toIso8601ZuluString()], 2);
        [$code, $said] = $this->restored();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('order '.$order->number().' try 2', $said);
        $this->assertStringNotContainsString($order->uuid, $said, 'that is the secret address of the buyer’s page');
        $this->assertSame(1, $order->attempts()->count());
    }

    public function test_paystack_down_or_not_connected_is_said_and_the_rest_is_still_shown(): void
    {
        $this->paidOrder();
        $this->down = true;
        [$code, $said] = $this->restored();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not be read', $said);
        $this->assertStringContainsString('can read', $said);
        $this->assertStringContainsString('No invoice', $said);

        config(['membership.paystack.secret_key' => '']);
        [$code, $said] = $this->restored();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not connected', $said);
    }

    private function row(string $kind, int $last, int $year = 2026): void
    {
        DB::table('shop_document_series')->insert(['kind' => $kind, 'year' => $year, 'last' => $last, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function last(string $kind, int $year = 2026): ?int
    {
        $last = DB::table('shop_document_series')->where(['kind' => $kind, 'year' => $year])->value('last');

        return $last === null ? null : (int) $last;
    }

    public function test_it_shows_the_last_numbers_and_moves_a_row_forward_only_when_asked(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $this->row('invoice', 57);
        $this->row('credit_note', 3);
        [$code, $said] = $this->restored();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('INV-2026-00057', $said);
        $this->assertStringContainsString('CN-2026-00003', $said);
        $this->assertSame([57, 3], [$this->last('invoice'), $this->last('credit_note')]);
        $this->assertSame(0, AuditLog::query()->where('event', 'shop.numbers_moved')->count());

        [$code, $said] = $this->restored(['--last-given' => ['INV-2026-00061', 'CAN-2026-00002']]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('INV-2026-00062', $said, 'the next one is named');
        $this->assertSame([61, 3, 2], [$this->last('invoice'), $this->last('credit_note'), $this->last('cancellation')]);
        $logs = AuditLog::query()->where('event', 'shop.numbers_moved')->orderBy('id')->get();
        $this->assertEquals([['from' => 'INV-2026-00057', 'to' => 'INV-2026-00061'], ['from' => 'CAN-2026-00000', 'to' => 'CAN-2026-00002']], $logs->pluck('context')->all());
        $this->artisan('audit:verify')->assertSuccessful();

        // The same again changes nothing and is no mistake.
        $this->assertSame(0, $this->restored(['--last-given' => ['INV-2026-00061']])[0]);
        $this->assertSame(2, AuditLog::query()->where('event', 'shop.numbers_moved')->count());
    }

    public function test_a_row_never_goes_back_nor_far_ahead_by_a_typing_mistake(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $this->row('invoice', 57);
        foreach (['INV-2026-00056', 'INV-2026-00000', 'INV-2026-57000', 'INV-2027-00001', 'INV-2026', '2026:58', 'RE-2026-00058', 'INV-2026-00058x', ''] as $wrong) {
            [$code] = $this->restored(['--last-given' => [$wrong]]);
            $this->assertSame(1, $code, $wrong);
            $this->assertSame(57, $this->last('invoice'), $wrong);
        }
        // Another year has a row of its own; a refusal leaves none behind.
        $this->assertSame(1, $this->restored(['--last-given' => ['INV-2025-05000']])[0]);
        $this->assertSame(1, DB::table('shop_document_series')->count());
        $this->assertSame(0, AuditLog::query()->where('event', 'shop.numbers_moved')->count());
    }

    public function test_the_next_paper_gets_the_number_after_the_last_one_given(): void
    {
        $this->travelTo('2026-12-28 10:00:00');
        $this->row('invoice', 57);
        $this->restored(['--last-given' => ['INV-2026-00061']]);
        $number = new \ReflectionMethod(Documents::class, 'number');
        $this->assertSame('INV-2026-00062', $number->invoke(app(Documents::class), 'invoice', 'INV', now()));
    }

    public function test_it_says_whether_the_key_can_read_the_data(): void
    {
        [$code, $said] = $this->restored();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('no order', $said);

        $old = $this->paidOrder();
        $this->assertStringContainsString('can read', $this->restored()[1]);

        // Somebody ordered after the site was back with another key: the newest order can be read, the old ones cannot.
        DB::table('shop_orders')->where('id', $old->id)->update(['email' => 'written with another key']);
        $this->paidOrder('bola@example.com');
        $this->assertSame(2, ShopOrder::query()->count());
        [$code, $said] = $this->restored();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('CANNOT read', $said);
        $this->assertStringContainsString('APP_KEY', $said);
        $this->assertStringNotContainsString('example.com', $said);
        $this->assertStringNotContainsString((string) config('app.key'), $said);
    }

    public function test_a_day_that_is_none_is_refused(): void
    {
        foreach (['yesterday-ish', '2026-13-40', now()->addDay()->toDateString()] as $wrong) {
            $this->assertSame(1, $this->restored(['--since' => $wrong])[0], $wrong);
        }
        $this->assertSame(0, $this->asked('GET', '/transaction'));
    }

    /** The copy was made between "order" and the payment page. Nothing asks about such an order, and it goes after 30 days. */
    public function test_it_names_a_payment_whose_order_is_here_and_never_opened_its_page(): void
    {
        $order = $this->buys();
        $this->atPaystack($order, 'success', ['paid_at' => now()->toIso8601ZuluString()]);
        $before = $this->kept();
        [$code, $said] = $this->restored();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('order '.$order->number(), $said);
        $this->assertStringContainsString('--record', $said);
        $this->assertStringNotContainsString($order->uuid, $said);
        $this->assertStringNotContainsString('Every payment', $said);
        $this->assertSame($before, $this->kept());
    }

    public function test_it_records_payments_of_orders_that_are_here_only_when_asked(): void
    {
        $unopened = $this->buys();
        $this->atPaystack($unopened, 'success', ['paid_at' => now()->toIso8601ZuluString()]);
        $second = $this->buys(null, 'bola@example.com');
        $this->opens($second);
        $this->atPaystack($second, 'success', ['paid_at' => now()->toIso8601ZuluString()], 2);
        $wrong = $this->buys(null, 'chidi@example.com');
        $this->atPaystack($wrong, 'success', ['paid_at' => now()->toIso8601ZuluString(), 'amount' => 100, 'requested_amount' => 100]);
        $lost = $this->lost();

        [$code, $said] = $this->restored(['--record' => true]);

        $this->assertSame(1, $code, 'one of them could not be recorded');
        $this->assertSame(['paid', 'paid', 'pending'], [$unopened->refresh()->status, $second->refresh()->status, $wrong->refresh()->status]);
        $this->assertStringContainsString('Recorded: order '.$unopened->number(), $said);
        $this->assertStringContainsString('Not recorded: order '.$wrong->number(), $said);
        $this->assertStringContainsString($lost, $said, 'its order is not here, so nothing can be recorded');
        $this->assertSame(3, ShopOrder::query()->count());

        [, $said] = $this->restored(['--record' => true]);
        $this->assertStringNotContainsString($unopened->number(), $said);
        $this->assertStringNotContainsString($second->number(), $said);
    }
}
