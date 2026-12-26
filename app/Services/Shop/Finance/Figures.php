<?php

namespace App\Services\Shop\Finance;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The shop's money for some days, read from its books. Every currency stands alone: nothing is converted or added together. */
final class Figures
{
    public function __construct(private readonly Ledger $ledger, private readonly Missing $missing) {}

    /**
     * From the sales down to what is left. "…Known" is false where a cost is missing, or where more was booked for these days
     * after they were closed: the number is then without it.
     *
     * @return array<string, array<string, mixed>> by currency
     */
    public function between(Carbon $from, Carbon $to): array
    {
        $sums = $this->ledger->sums($from, $to);
        $unknown = $this->missing->counts($from, $to);
        $any = $unknown[Missing::ANY] ?? Missing::NOTHING;
        unset($unknown[Missing::ANY]);
        $later = $this->later($from, $to);
        $mixed = $this->mixed($from, $to);
        $figures = [];
        foreach (array_unique([...array_keys($sums), ...array_keys($unknown), ...array_keys($later)]) as $currency) {
            $of = $sums[$currency] ?? [];
            $gaps = $unknown[$currency] ?? Missing::NOTHING;
            $gaps['lost'] += $any['lost'];
            $row = self::steps($of);
            // Only the lines that were booked for these days afterwards.
            $row['later'] = array_filter(array_intersect_key(self::steps($later[$currency] ?? []), array_flip(self::PARTS)));
            $row['mixed'] = $mixed[$currency] ?? [];
            $same = fn (string ...$parts): bool => array_intersect_key($row['later'], array_flip($parts)) === [];
            $row['netKnown'] = $same('revenue', 'discounts', 'refunds', 'tax');
            $row['goodsKnown'] = $gaps['pieces'] === 0 && $gaps['purchase'] === 0 && $same('goods');
            $row['grossKnown'] = $row['netKnown'] && $row['goodsKnown'] && $row['mixed'] === [];
            $row['sellingKnown'] = $gaps['fee'] === 0 && $gaps['delivery'] === 0 && $gaps['dispute'] === 0 && $same('selling');
            $row['contributionKnown'] = $row['grossKnown'] && $row['sellingKnown'];
            $row['runningKnown'] = $gaps['lost'] === 0 && $same('running');
            $row['profitKnown'] = $row['contributionKnown'] && $row['runningKnown'];
            $figures[$currency] = $row + ['unknown' => $gaps, 'accounts' => $of];
        }
        ksort($figures);

        // Only money that moved between places, or was put in: there is nothing to show then.
        return array_filter($figures, fn (array $f) => $f['later'] !== [] || array_filter([$f['revenue'], $f['discounts'], $f['refunds'], $f['tax'], $f['goods'], $f['selling'], $f['running'], ...array_values($f['unknown'])]) !== []);
    }

    /** The lines that are added up; the others are what is left after them. */
    public const PARTS = ['revenue', 'discounts', 'refunds', 'tax', 'goods', 'selling', 'running'];

    /**
     * @param  array<string, int>  $of  debits minus credits, by account
     * @return array{revenue: int, discounts: int, refunds: int, tax: int, net: int, goods: int, gross: int, selling: int, contribution: int, running: int, profit: int}
     */
    private static function steps(array $of): array
    {
        $sum = fn (array $accounts): int => array_sum(array_intersect_key($of, array_flip($accounts)));
        [$revenue, $discounts, $refunds, $tax] = [-$sum(Accounts::INCOME), $sum(['discounts', 'points']), $sum(['refunds']), $sum(['tax_in_sales'])];
        [$goods, $selling, $running] = [$sum(Accounts::GOODS), $sum(Accounts::SELLING), $sum(Accounts::RUNNING)];
        $net = $revenue - $discounts - $refunds - $tax;

        return ['revenue' => $revenue, 'discounts' => $discounts, 'refunds' => $refunds, 'tax' => $tax, 'net' => $net, 'goods' => $goods, 'gross' => $net - $goods, 'selling' => $selling, 'contribution' => $net - $goods - $selling, 'running' => $running, 'profit' => $net - $goods - $selling - $running];
    }

    /**
     * What happened on these days and stands in the books after them, because their month was closed.
     *
     * @return array<string, array<string, int>> debits minus credits, by currency and account
     */
    private function later(Carbon $from, Carbon $to): array
    {
        $after = $to->copy()->addDay()->toDateString();
        $later = [];
        foreach (DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->where('b.happened_on', '>=', $from->toDateString())->where('b.happened_on', '<', $after)->where('b.booked_on', '>=', $after)
            ->selectRaw('b.currency, l.account, SUM(l.debit_minor) AS debit, SUM(l.credit_minor) AS credit')->groupBy('b.currency', 'l.account')->get() as $row) {
            $later[$row->currency][$row->account] = (int) $row->debit - (int) $row->credit;
        }

        return $later;
    }

    /**
     * Orders that brought money in one currency and cost money in another: what is left cannot be said in either of them.
     *
     * @return array<string, list<string>> the other currencies, by currency
     */
    private function mixed(Carbon $from, Carbon $to): array
    {
        $mixed = [];
        foreach (DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->join('shop_orders as o', 'o.id', '=', 'b.order_id')->whereColumn('b.currency', '!=', 'o.currency')->whereIn('l.account', [...Accounts::GOODS, ...Accounts::SELLING])
            ->where('b.booked_on', '>=', $from->toDateString())->where('b.booked_on', '<', $to->copy()->addDay()->toDateString())->groupBy('b.currency', 'o.currency')->havingRaw('SUM(l.debit_minor) <> SUM(l.credit_minor)')->orderBy('b.currency')->orderBy('o.currency')->get(['b.currency as cost', 'o.currency as sale']) as $row) {
            $mixed[$row->sale][] = $row->cost;
            $mixed[$row->cost][] = $row->sale;
        }

        return array_map(fn (array $others) => array_values(array_unique($others)), $mixed);
    }

    /**
     * What is still to come and still to pay at the end of a day. Above zero: that much.
     *
     * @return array<string, array{receive: int, suppliers: int, partners: int, buyers: int, tax: int, stock: int}>
     */
    public function open(Carbon $on): array
    {
        $open = [];
        foreach ($this->ledger->sums(null, $on) as $currency => $of) {
            $row = ['receive' => $of['paystack'] ?? 0, 'suppliers' => -($of['payable'] ?? 0), 'partners' => -($of['commission_due'] ?? 0), 'buyers' => -($of['buyers_due'] ?? 0), 'tax' => -($of['tax'] ?? 0), 'stock' => $of['stock'] ?? 0];
            if (array_filter($row) !== []) {
                $open[$currency] = $row;
            }
        }

        return $open;
    }

    /**
     * Money that came in and went out, at the payment company and at the bank. A booking that was taken back counts as if it
     * had never been.
     *
     * @return array<string, array<string, array{in: int, out: int}>> by currency and place
     */
    public function cash(Carbon $from, Carbon $to): array
    {
        $cash = [];
        foreach (DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->whereIn('l.account', Accounts::MONEY)->where('b.booked_on', '>=', $from->toDateString())->where('b.booked_on', '<', $to->copy()->addDay()->toDateString())
            ->selectRaw('b.currency, l.account, SUM(CASE WHEN b.reverses_id IS NULL THEN l.debit_minor ELSE 0 END) - SUM(CASE WHEN b.reverses_id IS NULL THEN 0 ELSE l.credit_minor END) AS came, SUM(CASE WHEN b.reverses_id IS NULL THEN l.credit_minor ELSE 0 END) - SUM(CASE WHEN b.reverses_id IS NULL THEN 0 ELSE l.debit_minor END) AS went')
            ->groupBy('b.currency', 'l.account')->orderBy('b.currency')->orderByDesc('l.account')->get() as $row) {
            $cash[$row->currency] ??= array_fill_keys(Accounts::MONEY, ['in' => 0, 'out' => 0]);
            $cash[$row->currency][$row->account] = ['in' => (int) $row->came, 'out' => (int) $row->went];
        }

        return $cash;
    }
}
