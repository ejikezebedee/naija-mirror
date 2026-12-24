<?php

namespace App\Http\Controllers\Admin;

use App\Services\AuditLogger;
use App\Services\Shop\ShopFigures;
use App\Support\Tables;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The owner's page about the shop: what was sold, what waits, and the same as a table. */
class ShopFiguresController
{
    public const PERIODS = ['today' => 'Today', '7' => '7 days', '30' => '30 days', 'month' => 'This month', 'year' => 'This year'];

    public function __construct(private readonly ShopFigures $figures) {}

    public function index(Request $request): View
    {
        $this->allow();
        [$from, $to, $period] = $this->period($request);
        $length = (int) $from->diffInDays($to) + 1;

        return view('admin.shop.figures', ['from' => $from, 'to' => $to, 'period' => $period, 'length' => $length,
            'now' => $this->figures->between($from, $to), 'countries' => $this->figures->countries($from, $to), 'before' => $this->figures->totals($from->copy()->subDays($length), $from->copy()->subDay()), 'todo' => $this->figures->todo(), 'perBuyer' => $this->figures->perBuyer()]);
    }

    public function csv(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->allow();
        [$from, $to] = $this->period($request);
        $now = $this->figures->between($from, $to);
        $audit->record('shop.figures_exported', null, ['from' => $from->toDateString(), 'to' => $to->toDateString()]);
        $rows = [['What', 'Currency', 'Amount'], ['From', '', $from->toDateString()], ['To', '', $to->toDateString()]];
        foreach (['sales' => 'Sales', 'delivery' => 'Delivery, included in sales', 'refunds' => 'Refunds', 'net' => 'Sales minus refunds', 'average' => 'Average order'] as $key => $label) {
            foreach ($now[$key] as $currency => $minor) {
                $rows[] = [$label, $currency, self::plain($minor)];
            }
        }
        foreach (['orders' => 'Orders', 'pieces' => 'Pieces', 'newBuyers' => 'New buyers', 'returningBuyers' => 'Returning buyers', 'free' => 'Free downloads'] as $key => $label) {
            $rows[] = [$label, '', $now[$key]];
        }
        $rows[] = [];
        $rows[] = ['Product', 'Pieces', 'Currency', 'Sales without delivery, before refunds'];
        foreach ($now['products'] as $product) {
            foreach ($product['sales'] as $currency => $minor) {
                $rows[] = [$product['name'], $product['by'][$currency], $currency, self::plain($minor)];
            }
        }
        $rows[] = [];
        $rows[] = ['Day (UTC)', 'Orders'];
        foreach ($now['days'] as $day => $orders) {
            $rows[] = [$day, $orders];
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // tells Excel that the letters are UTF-8, so Igbo and Yoruba names stay right
            foreach ($rows as $row) {
                // A cell that begins like a formula is run by spreadsheet programs, so it gets a quote in front.
                fputcsv($out, array_map(fn ($cell) => is_string($cell) && preg_match('/^[=+@\t\r]|^-(?!\d+(\.\d+)?$)/D', $cell) ? "'".$cell : $cell, $row), escape: '');
            }
            fclose($out);
        }, 'shop-'.$from->toDateString().'-'.$to->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private static function plain(int $minor): string
    {
        return number_format($minor / 100, 2, '.', '');
    }

    private function allow(): void
    {
        Gate::authorize('shop.orders');
        Gate::authorize('shop.money');
        abort_unless(Tables::ready('shop_orders'), 404);
    }

    /** @return array{Carbon, Carbon, string} */
    private function period(Request $request): array
    {
        $data = $request->validate(['period' => ['nullable', 'in:'.implode(',', array_keys(self::PERIODS))],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d', 'after:2020-01-01'], 'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $today = now('UTC')->startOfDay();
        if (isset($data['from'], $data['to'])) {
            [$from, $to] = [Carbon::parse($data['from'], 'UTC'), Carbon::parse($data['to'], 'UTC')];
            if ($from->diffInDays($to) > 800) {
                throw ValidationException::withMessages(['from' => 'Choose two years at most.']);
            }

            return [$from, $to, ''];
        }
        $period = (string) ($data['period'] ?? '30');

        return [match ($period) {
            'today' => $today->copy(),
            'month' => $today->copy()->startOfMonth(),
            'year' => $today->copy()->startOfYear(),
            default => $today->copy()->subDays((int) $period - 1),
        }, $today, $period];
    }
}
