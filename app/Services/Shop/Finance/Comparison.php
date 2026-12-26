<?php

namespace App\Services\Shop\Finance;

use App\Models\PaymentAttempt;
use App\Models\ShopBookNote;
use App\Models\ShopRefund;
use App\Services\Shop\Payments\Attempts;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Compares a table of the payment company or the bank with what the site knows. The table has the site's own simple form
 * (docs/SHOP.md): we have no proven sample of Paystack's own file, so none is claimed to work. Nothing of it is kept.
 *
 * @phpstan-type Line array{line: int, kind: string, day: string, reference: string, currency: string, amount: int, fee: int|null}
 */
final class Comparison
{
    public const HEADINGS = ['Kind', 'Day', 'Reference', 'Currency', 'Amount', 'Fee'];

    public const KINDS = ['payment', 'refund', 'payout'];

    public const MOST = 5000;

    /** A payout reaches the bank some days after it was written down, or before. */
    private const DAYS = 4;

    /** @return list<Line> */
    public function read(string $text): array
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $first = (string) strtok($text, "\r\n");
        $between = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $file = fopen('php://temp', 'r+');
        fwrite($file, $text);
        rewind($file);
        $head = array_map(fn (?string $h) => mb_strtolower(trim((string) $h)), fgetcsv($file, separator: $between, escape: '') ?: []);
        if (! mb_check_encoding($text, 'UTF-8') || array_diff(['kind', 'day', 'reference', 'currency', 'amount'], $head) !== []) {
            throw ValidationException::withMessages(['table' => 'The first line must have these headings: '.implode(', ', self::HEADINGS).'.']);
        }
        [$lines, $wrong, $number] = [[], [], 1];
        while (($cells = fgetcsv($file, separator: $between, escape: '')) !== false) {
            $number++;
            if (array_filter($cells, fn (?string $c) => trim((string) $c) !== '') === []) {
                continue;
            }
            $row = array_combine($head, array_slice(array_pad(array_map(fn (?string $c) => trim((string) $c), $cells), count($head), ''), 0, count($head)));
            [$kind, $currency] = [mb_strtolower($row['kind']), strtoupper($row['currency'])];
            [$amount, $fee] = [Money::typed($row['amount'], $currency), Money::typed($row['fee'] ?? '', $currency)];
            $why = match (true) {
                ! in_array($kind, self::KINDS, true) => 'the kind must be payment, refund or payout',
                ! Carbon::canBeCreatedFromFormat($row['day'], 'Y-m-d') => 'write the day like 2026-12-31',
                ! isset(Money::CURRENCIES[$currency]) => 'the currency is not one of '.implode(', ', array_keys(Money::CURRENCIES)),
                preg_match('/^\d{1,10}(\.\d{1,2})?$/D', (string) $amount) !== 1 => 'write the amount like 39.99',
                $fee !== '' && preg_match('/^\d{1,10}(\.\d{1,2})?$/D', (string) $fee) !== 1 => 'write the fee like 0.90, or leave it empty',
                default => null,
            };
            if ($why !== null) {
                $wrong[] = "Line {$number}: {$why}.";
            } elseif (count($lines) < self::MOST) {
                $lines[] = ['line' => $number, 'kind' => $kind, 'day' => $row['day'], 'reference' => mb_substr($row['reference'], 0, 100), 'currency' => $currency, 'amount' => Money::whole((string) $amount), 'fee' => $fee === '' ? null : Money::whole((string) $fee)];
            } else {
                $wrong[] = 'The table has more than '.number_format(self::MOST).' lines. Load a shorter time.';
                break;
            }
        }
        if ($wrong !== [] || $lines === []) {
            throw ValidationException::withMessages(['table' => $wrong === [] ? 'The table has no lines.' : ['Nothing was compared.', ...array_slice($wrong, 0, 20)]]);
        }

        return $lines;
    }

    /**
     * @param  list<Line>  $lines
     * @return array{same: int, different: list<array{line: Line, here: string, order: int|null}>, notHere: list<Line>, notThere: Collection<int, PaymentAttempt>}
     */
    public function with(array $lines): array
    {
        $result = ['same' => 0, 'different' => [], 'notHere' => [], 'notThere' => collect()];
        $all = collect($lines);
        $payments = $all->where('kind', 'payment');
        $known = Attempts::ready() ? PaymentAttempt::query()->with('order')->whereIn('reference', $all->whereIn('kind', ['payment', 'refund'])->pluck('reference')->filter()->unique()->values()->all())->get()->keyBy('reference') : collect();
        $payouts = $this->payouts($all->where('kind', 'payout'));
        $back = Attempts::ready() ? ShopRefund::query()->whereIn('attempt_id', $known->pluck('id')->all())->where('state', ShopRefund::DONE)->get()->all() : [];
        foreach ($lines as $line) {
            $try = $line['kind'] === 'payout' ? null : $known->get($line['reference']);
            if ($line['kind'] === 'payout') {
                $found = $payouts->search(fn (ShopBookNote $n) => $n->currency === $line['currency'] && $n->amount_minor === $line['amount'] && abs($n->day->diffInDays(Carbon::parse($line['day']))) <= self::DAYS);
                $found === false ? $result['notHere'][] = $line : $result['same']++;
                $found === false ?: $payouts->forget($found);
            } elseif ($try === null || ! $try->hasMoney()) {
                $result['notHere'][] = $line;
            } elseif ($line['kind'] === 'refund') {
                $found = array_find_key($back, fn (ShopRefund $r) => $r->attempt_id === $try->id && $r->currency === $line['currency'] && $r->amount_minor === $line['amount']);
                $found === null ? $result['notHere'][] = $line : $result['same']++;
                unset($back[$found ?? -1]);
            } elseif ([$try->currency, $try->amount_minor] !== [$line['currency'], $line['amount']]) {
                $result['different'][] = ['line' => $line, 'here' => 'Here the amount is '.$try->amount().'.', 'order' => $try->order_id];
            } elseif ($line['fee'] !== null && $try->fee_minor !== $line['fee']) {
                $result['different'][] = ['line' => $line, 'here' => $try->fee_minor === null ? 'Here the fee is not known.' : 'Here the fee is '.Money::label($try->fee_minor, $try->currency).'.', 'order' => $try->order_id];
            } else {
                $result['same']++;
            }
        }
        if ($payments->isNotEmpty() && Attempts::ready()) {
            // Paid here in the days and currencies of the table, and not in it.
            $result['notThere'] = PaymentAttempt::query()->with('order')->whereHas('order', fn ($q) => $q->where('provider', '!=', 'practice'))->whereIn('state', [PaymentAttempt::PAID, PaymentAttempt::EXTRA])->whereIn('currency', $payments->pluck('currency')->unique()->values()->all())
                ->where('paid_at', '>=', (string) $payments->min('day'))->where('paid_at', '<', Carbon::parse((string) $payments->max('day'))->addDay())->whereNotIn('reference', $payments->pluck('reference')->all())->orderBy('paid_at')->limit(500)->get()->toBase();
        }

        return $result;
    }

    /**
     * @param  Collection<int, Line>  $lines
     * @return Collection<int, ShopBookNote>
     */
    private function payouts(Collection $lines): Collection
    {
        return $lines->isEmpty() ? collect() : ShopBookNote::query()->where('kind', 'payout')->whereNull('withdrawn_at')->whereBetween('day', [Carbon::parse((string) $lines->min('day'))->subDays(self::DAYS)->toDateString(), Carbon::parse((string) $lines->max('day'))->addDays(self::DAYS + 1)->toDateString()])->orderBy('day')->get()->toBase();
    }
}
