<?php

namespace App\Services\Shop\Rules;

use App\Support\Tables;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The regular work of the shop: when each part last ran and how it ended. Only the shop's own commands; the newsroom has its own. */
final class Tasks
{
    /** What it does, after how many minutes without a good end it stands still, and whether the owner can start it by hand. */
    public const KNOWN = [
        'shop:publish-due' => ['Products that appear at a time you chose', 15, true],
        'shop:reconcile' => ['Payments that got no answer, refunds, and old data that must go', 180, true],
        'shop:rules' => ['Your rules', 30, true],
        'shop:books' => ['The books', 180, true],
        'shop:papers' => ['Receipts and invoices', 180, true],
        'shop:files' => ['Emails about new versions of a file, for buyers who asked', 180, false],
        'shop:remind' => ['Reminders of a cart, for customers who asked', 180, false],
        'shop:back-in-stock' => ['Emails that something is back, for visitors who asked', 60, false],
        'shop:supply-late' => ['Suppliers and production that are late', 1560, true],
        'shop:marketing' => ['Discounts, points and partners', 1560, true],
    ];

    public static function ready(): bool
    {
        return Tables::ready('shop_tasks');
    }

    public static function started(?string $command): void
    {
        self::write($command, ['started_at' => now()]);
    }

    public static function finished(?string $command, int $code): void
    {
        self::write($command, ['finished_at' => now(), 'code' => min(255, max(0, $code))] + ($code === 0 ? ['good_at' => now()] : []));
    }

    /** @param  array<string, mixed>  $values */
    private static function write(?string $command, array $values): void
    {
        if ($command === null || ! isset(self::KNOWN[$command])) {
            return;
        }
        try {
            if (self::ready()) {
                DB::table('shop_tasks')->updateOrInsert(['command' => $command], $values);
            }
        } catch (Throwable $e) {
            // The work itself is more important than this note about it.
            report($e);
        }
    }

    /** @return list<array{command: string, label: string, by_hand: bool, good: Carbon|null, last: Carbon|null, failed: bool, still: bool}> */
    public static function all(): array
    {
        $rows = self::ready() ? DB::table('shop_tasks')->get()->keyBy('command') : collect();
        $all = [];
        foreach (self::KNOWN as $command => [$label, $minutes, $byHand]) {
            $row = $rows->get($command);
            $good = isset($row->good_at) ? Carbon::parse($row->good_at) : null;
            // Without a good end so far, it counts from its first start.
            $since = $good ?? (isset($row->started_at) ? Carbon::parse($row->started_at) : null);
            $all[] = ['command' => $command, 'label' => $label, 'by_hand' => $byHand, 'good' => $good, 'last' => isset($row->finished_at) ? Carbon::parse($row->finished_at) : null,
                'failed' => isset($row->code) && (int) $row->code !== 0, 'still' => $since?->lt(now()->subMinutes($minutes)) === true];
        }

        return $all;
    }
}
