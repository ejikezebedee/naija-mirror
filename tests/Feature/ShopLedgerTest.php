<?php

namespace Tests\Feature;

use App\Models\ShopBooking;
use App\Models\ShopBookLine;
use App\Services\Shop\Finance\Entry;
use App\Services\Shop\Finance\Ledger;
use App\Support\Share;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** Commerce milestone 15: the books balance, nothing is booked twice, and nothing is changed or deleted. */
class ShopLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'UTC'));
        $this->ledger = app(Ledger::class);
    }

    private function entry(int $amount = 5000, string $day = '2026-12-10', string $currency = 'NGN'): Entry
    {
        return (new Entry('sale', $day, $currency, 7))->debit('paystack', $amount)->credit('sales', $amount);
    }

    /** @return array<string, int> */
    private function balance(string $currency = 'NGN'): array
    {
        return array_filter($this->ledger->sums(null, null)[$currency] ?? []);
    }

    public function test_an_entry_is_booked_once_however_often_it_is_asked_for(): void
    {
        $this->assertTrue($this->ledger->settle('sale:7', $this->entry()));
        $this->assertFalse($this->ledger->settle('sale:7', $this->entry()));
        $booking = ShopBooking::query()->sole();
        $this->assertSame(['sale:7', 1, 'NGN', '2026-12-10', '2026-12-10', 7], [$booking->source, $booking->version, $booking->currency, $booking->happened_on->toDateString(), $booking->booked_on->toDateString(), $booking->order_id]);
        $this->assertSame(['paystack' => 5000, 'sales' => -5000], $this->balance());
        // Two processes at once: the database refuses the second one.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('shop_bookings')->insert(['source' => 'sale:7', 'version' => 1, 'kind' => 'sale', 'currency' => 'NGN', 'happened_on' => '2026-12-10', 'booked_on' => '2026-12-10', 'hash' => 'x', 'created_at' => now()]);
    }

    public function test_debits_and_credits_must_be_equal_and_whole_and_not_below_zero(): void
    {
        foreach ([(new Entry('sale', '2026-12-10', 'NGN'))->debit('paystack', 5000)->credit('sales', 4999), (new Entry('sale', '2026-12-10', 'NGN'))->debit('paystack', 0), new Entry('sale', '2026-12-10', 'NGN')] as $wrong) {
            try {
                $this->ledger->settle('sale:8', $wrong);
                $this->fail('An entry that does not balance was booked.');
            } catch (LogicException) {
                $this->assertDatabaseCount('shop_bookings', 0);
            }
        }
        foreach ([fn () => (new Entry('sale', '2026-12-10', 'NGN'))->debit('paystack', -1), fn () => (new Entry('sale', '2026-12-10', 'NGN'))->debit('no_such_account', 1), fn () => new Entry('sale', '2026-12-10', 'naira')] as $wrong) {
            try {
                $wrong();
                $this->fail('A wrong line was taken.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_correction_books_the_opposite_and_then_the_right_one(): void
    {
        $this->ledger->settle('fee:1', $this->entry(100));
        $this->ledger->settle('fee:1', $this->entry(250));
        $all = ShopBooking::query()->orderBy('id')->get();
        $this->assertSame([['fee:1', 1, null], ['undo:'.$all[0]->id, 1, $all[0]->id], ['fee:1', 2, null]], $all->map(fn ($b) => [$b->source, $b->version, $b->reverses_id])->all());
        $this->assertSame(['paystack' => 250, 'sales' => -250], $this->balance());
        // Gone altogether, and back again.
        $this->ledger->settle('fee:1', null);
        $this->ledger->settle('fee:1', null);
        $this->assertSame([], $this->balance());
        $this->ledger->settle('fee:1', $this->entry(250));
        $this->assertSame(3, ShopBooking::query()->where('source', 'fee:1')->max('version'));
        $this->assertDatabaseCount('shop_bookings', 5);
        $this->assertSame([], $this->ledger->problems());
    }

    public function test_nothing_in_the_books_is_changed_or_deleted(): void
    {
        $this->ledger->settle('sale:7', $this->entry());
        foreach ([fn () => ShopBooking::query()->sole()->update(['kind' => 'other']), fn () => ShopBooking::query()->sole()->delete(), fn () => ShopBookLine::query()->first()?->update(['debit_minor' => 1]), fn () => ShopBookLine::query()->first()?->delete()] as $change) {
            try {
                $change();
                $this->fail('The books were changed.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $this->assertSame([], $this->ledger->problems());
        // Somebody changes the database itself: the check sees it.
        DB::table('shop_book_lines')->where('account', 'sales')->update(['credit_minor' => 4000]);
        $this->assertSame([ShopBooking::query()->sole()->id], $this->ledger->problems());
    }

    public function test_nothing_is_booked_into_a_closed_month(): void
    {
        $this->ledger->settle('sale:7', $this->entry(5000, '2026-10-31'));
        $this->ledger->close('2026-11', $this->staff(\App\Enums\Role::Owner));
        $this->assertSame('2026-11', $this->ledger->closedUntil());
        $this->ledger->settle('sale:8', $this->entry(700, '2026-10-30'));
        $late = ShopBooking::query()->where('source', 'sale:8')->sole();
        $this->assertSame(['2026-10-30', '2026-12-01'], [$late->happened_on->toDateString(), $late->booked_on->toDateString()]);
        // A correction of an old booking is booked now, and the old month keeps its numbers.
        $this->ledger->settle('sale:7', null);
        $this->assertSame(5000, $this->ledger->sums(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-30'))['NGN']['paystack']);
        $this->assertSame(700 - 5000, $this->ledger->sums(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))['NGN']['paystack']);
        // The running month cannot be closed, and a closed one is not closed again.
        foreach (['2026-12', '2027-01', '2026-11', '2026-10', 'nonsense'] as $month) {
            try {
                $this->ledger->close($month, $this->staff(\App\Enums\Role::Owner));
                $this->fail($month.' was closed.');
            } catch (\Illuminate\Validation\ValidationException) {
                $this->assertSame('2026-11', $this->ledger->closedUntil());
            }
        }
    }

    public function test_each_currency_is_kept_apart(): void
    {
        $this->ledger->settle('sale:7', $this->entry(5000));
        $this->ledger->settle('sale:9', $this->entry(1999, '2026-12-11', 'EUR'));
        $this->assertSame(['EUR' => ['paystack' => 1999, 'sales' => -1999], 'NGN' => ['paystack' => 5000, 'sales' => -5000]], $this->ledger->sums(null, null));
    }

    public function test_money_is_shared_out_in_whole_units_without_losing_one(): void
    {
        $this->assertSame([34, 33, 33], Share::out(100, [1, 1, 1]));
        $this->assertSame([0, 0, 0], Share::out(0, [1, 2, 3]));
        $this->assertSame([7, 0], Share::out(7, [0, 0]));
        $this->assertSame([], Share::out(5, []));
        $this->assertSame(['a' => 1, 'b' => 9], Share::out(10, ['a' => 1, 'b' => 9]));
        $big = 900_000_000_000;
        $this->assertSame($big, array_sum(Share::out($big, [3, 7_000_000_000, 11])));
        $this->assertSame(3, Share::part(5, 1, 2), 'half goes up, like round()');
        $this->assertSame(2, Share::part(5, 49, 100));
        $this->assertSame(0, Share::part(5, 1, 0));
    }

    public function test_tax_inside_a_price_is_worked_out_without_fractions_and_as_before(): void
    {
        foreach ([1, 7, 99, 101, 1999, 4850000, 123456789, 9_999_999_999] as $amount) {
            foreach ([1, 500, 700, 750, 1900, 2000, 2550, 10000] as $rate) {
                $this->assertSame((int) round($amount * $rate / (10000 + $rate)), \App\Services\Shop\Totals::taxIn($amount, $rate), "$amount at $rate");
            }
        }
    }
}
