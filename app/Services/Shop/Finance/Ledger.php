<?php

namespace App\Services\Shop\Finance;

use App\Models\ShopBooking;
use App\Models\User;
use App\Support\Tables;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The shop's books. Every booking has equal debits and credits in one currency. What it is about ("sale:12") is booked once;
 * when that changes, the old booking is taken back by its opposite and the right one gets the next number. Nothing is
 * changed or deleted, and nothing is written into a closed month.
 */
final class Ledger
{
    /** Locked first by everything that writes here, so two processes never book the same thing side by side. */
    private const GATE = '0000-00';

    /** False until the release has changed the database. */
    public static function ready(): bool
    {
        return Tables::ready('shop_book_lines');
    }

    /**
     * Makes the books say this about the source, and nothing else. Null = there is nothing to book (any more).
     *
     * @return bool whether something was written
     */
    public function settle(string $source, ?Entry $entry): bool
    {
        $entry = $entry?->isEmpty() === true && $entry->kind !== 'sale' ? null : $entry;
        $entry?->check();

        return $this->locked(function () use ($source, $entry): bool {
            $last = ShopBooking::query()->where('source', $source)->orderByDesc('version')->first();
            $active = $last !== null && ! ShopBooking::query()->where('reverses_id', $last->id)->exists() ? $last : null;
            if ($active?->hash === $entry?->hash()) {
                return false;
            }
            if ($active !== null) {
                $this->write('undo:'.$active->id, 1, Entry::opposite($active), $active->id, $entry?->user);
            }
            if ($entry !== null) {
                $this->write($source, ($last->version ?? 0) + 1, $entry, null, $entry->user);
            }

            return true;
        });
    }

    /**
     * Which sources are in the books now, with the fingerprint of what they say.
     *
     * @param  list<string>  $sources
     * @return array<string, string>
     */
    public function known(array $sources): array
    {
        $known = [];
        foreach (array_chunk($sources, 500) as $some) {
            $known += DB::table('shop_bookings as b')->whereIn('b.source', $some)->whereNotExists(fn ($q) => $q->from('shop_bookings as r')->whereColumn('r.reverses_id', 'b.id'))->pluck('b.hash', 'b.source')->all();
        }

        return $known;
    }

    /**
     * Runs something that writes, after everybody else who writes here.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function locked(callable $work): mixed
    {
        // Made before anybody waits for it: several processes that make it inside their transactions block each other.
        if (DB::transactionLevel() === 0 && DB::table('shop_book_months')->where('month', self::GATE)->doesntExist()) {
            DB::table('shop_book_months')->insertOrIgnore(['month' => self::GATE]);
        }

        return DB::transaction(function () use ($work): mixed {
            $gate = fn () => DB::table('shop_book_months')->where('month', self::GATE)->lockForUpdate()->first();
            if ($gate() === null) {
                DB::table('shop_book_months')->insertOrIgnore(['month' => self::GATE]);
                $gate();
            }

            return $work();
        }, 3);
    }

    private function write(string $source, int $version, Entry $entry, ?int $reverses, ?int $user): void
    {
        $booking = ShopBooking::query()->create(['source' => $source, 'version' => $version, 'kind' => $entry->kind, 'currency' => $entry->currency, 'happened_on' => $entry->day, 'booked_on' => $this->openDay($entry->day),
            'order_id' => $entry->order, 'reverses_id' => $reverses, 'user_id' => $user, 'hash' => $entry->hash()]);
        $booking->lines()->createMany($entry->lines());
    }

    /** The same day, or the first day after the closed months. */
    private function openDay(string $day): string
    {
        $closed = $this->closedUntil();

        return $closed === null || substr($day, 0, 7) > $closed ? $day : Carbon::parse($closed.'-01', 'UTC')->addMonth()->toDateString();
    }

    /** The last closed month, like "2026-11". Every month before it is closed too. */
    public function closedUntil(): ?string
    {
        $month = DB::table('shop_book_months')->whereNotNull('closed_at')->max('month');

        return $month === null ? null : (string) $month;
    }

    /** Closes this month and every one before it, for good. */
    public function close(string $month, User $user): void
    {
        if (preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $month) !== 1 || $month >= now('UTC')->format('Y-m')) {
            throw ValidationException::withMessages(['month' => 'Choose a month that is over.']);
        }
        $this->locked(function () use ($month, $user): void {
            if ($month <= (string) $this->closedUntil()) {
                throw ValidationException::withMessages(['month' => 'This month is closed already.']);
            }
            DB::table('shop_book_months')->insert(['month' => $month, 'closed_at' => now(), 'closed_by' => $user->id]);
        });
    }

    /**
     * Debits minus credits of every account, by currency. Costs and what the shop has are above zero, income and what it
     * owes are below.
     *
     * @return array<string, array<string, int>>
     */
    public function sums(?Carbon $from, ?Carbon $to): array
    {
        $sums = [];
        foreach (DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->when($from !== null, fn ($q) => $q->where('b.booked_on', '>=', $from?->toDateString()))
            ->when($to !== null, fn ($q) => $q->where('b.booked_on', '<', $to?->copy()->addDay()->toDateString()))
            ->selectRaw('b.currency, l.account, SUM(l.debit_minor) AS debit, SUM(l.credit_minor) AS credit')->groupBy('b.currency', 'l.account')->orderBy('b.currency')->orderBy('l.account')->get() as $row) {
            $sums[$row->currency][$row->account] = (int) $row->debit - (int) $row->credit;
        }

        return $sums;
    }

    /** @return list<int> bookings that do not balance or are not what was written: somebody changed the database */
    public function problems(): array
    {
        $wrong = [];
        ShopBooking::query()->with('lines')->chunkById(500, function ($bookings) use (&$wrong): void {
            foreach ($bookings as $b) {
                $lines = $b->lines->map(fn (\App\Models\ShopBookLine $l) => $l->only(['account', 'debit_minor', 'credit_minor', 'item_id', 'product_id', 'quantity']))->all();
                if ($b->lines->sum('debit_minor') !== $b->lines->sum('credit_minor') || Entry::hashOf($b->kind, $b->happened_on->toDateString(), $b->currency, $b->order_id, $lines) !== $b->hash) {
                    $wrong[] = $b->id;
                }
            }
        });

        return $wrong;
    }
}
