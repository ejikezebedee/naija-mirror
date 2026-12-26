<?php

namespace App\Services\Shop\Finance;

use App\Support\Money;
use LogicException;

/** A booking before it is written: one currency, whole minor units, and both sides equal. */
final class Entry
{
    /** @var list<array{account: string, debit_minor: int, credit_minor: int, item_id: int|null, product_id: int|null, quantity: int|null}> */
    private array $lines = [];

    /** @param  string  $day  the day it happened, like 2026-12-31 */
    public function __construct(public readonly string $kind, public readonly string $day, public readonly string $currency, public readonly ?int $order = null, public readonly ?int $user = null)
    {
        if (! isset(Money::CURRENCIES[$currency]) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
            throw new LogicException('A booking needs a currency and a day.');
        }
    }

    public function debit(string $account, int $minor, ?int $item = null, ?int $product = null, ?int $quantity = null): self
    {
        return $this->line($account, $minor, 0, $item, $product, $quantity);
    }

    public function credit(string $account, int $minor, ?int $item = null, ?int $product = null, ?int $quantity = null): self
    {
        return $this->line($account, 0, $minor, $item, $product, $quantity);
    }

    private function line(string $account, int $debit, int $credit, ?int $item, ?int $product, ?int $quantity): self
    {
        if (! isset(Accounts::NAMES[$account]) || $debit < 0 || $credit < 0) {
            throw new LogicException('A line needs a known account and an amount of 0 or more.');
        }
        // A line without money is kept only when it says that pieces cost nothing.
        if ($debit + $credit > 0 || $quantity !== null) {
            $this->lines[] = ['account' => $account, 'debit_minor' => $debit, 'credit_minor' => $credit, 'item_id' => $item, 'product_id' => $product, 'quantity' => $quantity];
        }

        return $this;
    }

    /** @return list<array{account: string, debit_minor: int, credit_minor: int, item_id: int|null, product_id: int|null, quantity: int|null}> */
    public function lines(): array
    {
        return $this->lines;
    }

    /** Whether there is anything to write down. */
    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    public function check(): void
    {
        if ($this->isEmpty() || array_sum(array_column($this->lines, 'debit_minor')) !== array_sum(array_column($this->lines, 'credit_minor'))) {
            throw new LogicException('Both sides of a booking must be equal.');
        }
    }

    /** The opposite, which takes a booking back. */
    public static function opposite(\App\Models\ShopBooking $of): self
    {
        $entry = new self($of->kind, $of->happened_on->toDateString(), $of->currency, $of->order_id);
        foreach ($of->lines as $line) {
            $entry->lines[] = ['account' => $line->account, 'debit_minor' => $line->credit_minor, 'credit_minor' => $line->debit_minor, 'item_id' => $line->item_id, 'product_id' => $line->product_id, 'quantity' => $line->quantity === null ? null : -$line->quantity];
        }

        return $entry;
    }

    public function hash(): string
    {
        return self::hashOf($this->kind, $this->day, $this->currency, $this->order, $this->lines);
    }

    /** @param  array<int, array{account: string, debit_minor: int, credit_minor: int, item_id: int|null, product_id: int|null, quantity: int|null}>  $lines */
    public static function hashOf(string $kind, string $day, string $currency, ?int $order, array $lines): string
    {
        return hash('sha256', (string) json_encode([$kind, $day, $currency, $order, array_map(fn (array $l) => [$l['account'], $l['debit_minor'], $l['credit_minor'], $l['item_id'], $l['product_id'], $l['quantity']], array_values($lines))], JSON_THROW_ON_ERROR));
    }
}
