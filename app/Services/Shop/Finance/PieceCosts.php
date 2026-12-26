<?php

namespace App\Services\Shop\Finance;

use App\Models\ShopOrder;
use App\Models\SupplierOrder;
use App\Services\Shop\Stock;
use App\Services\Shop\Suppliers\Supply;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds out which purchase every piece came from that was sold, sent again or lost: the oldest one that was here then and has
 * pieces left. It goes through everything that happened, day by day, each time, and writes down only what is different from
 * before. So the answer does not depend on when it is asked, or on what was typed first. Pieces from no purchase have no
 * known cost, and none is made up. Runs behind the books' lock (Ledger::locked).
 *
 * shop_cost_parts: one row for each purchase the pieces came from. Without unit_minor the cost is not known. Below zero: pieces
 * that came back, or that never have to be paid for because they were never sent.
 *
 * @phpstan-type Item array{id: int, key: string, group: string, paid: string, base: int, later: bool}
 * @phpstan-type Move array{id: int, reason: string, by: int, order: int|null, key: string, at: string}
 * @phpstan-type Row array{item: int, move: int, line: int, quantity: int, unit: int|null, currency: string}
 */
final class PieceCosts
{
    /** Pieces that left without a buyer. A "correction" at night is not among them: nobody knows what it was. */
    public const LOST = ['lost', 'used', 'damaged', 'counted', 'owner', 'removed'];

    /** They were there after all. */
    private const FOUND = ['found', 'counted', 'owner'];

    /** More pieces than were sold: sent a second time, or put on sale after a refund and then found to be spoilt. */
    public const AGAIN = ['resent', 'spoilt'];

    /** Instead of a purchase: nobody knows which. */
    private const NONE = 0;

    /** @var array<string, array<int, array{line: int, left: int, unit: int|null, currency: string}>> what is here, by product and size, oldest first */
    private array $shelf = [];

    /** @var array<string, list<array{item: int, left: int}>> sold before they came, by product and size */
    private array $waiting = [];

    /** @var array<int, list<array{at: int|null, line: int, left: int, unit: int|null, currency: string, typed: bool}>> what each order line has */
    private array $has = [];

    /** @var array<string, list<array{row: int, at: int|null, left: int}>> what was lost, by product and size */
    private array $gone = [];

    /** @var array<int, int> pieces whose cost the owner typed, by order line */
    private array $typed = [];

    /** @var array<int, int> pieces that did not leave at the payment, by order line */
    private array $open = [];

    /** @var array<int, Row> */
    private array $rows = [];

    /** @return array{items: list<int>, movements: list<int>} what has other costs than before */
    public function find(): array
    {
        if (! Stock::hasBook()) {
            return ['items' => [], 'movements' => []];
        }
        $this->shelf = $this->waiting = $this->has = $this->gone = $this->open = $this->rows = [];
        $this->typed = DB::table('shop_book_notes')->where('kind', 'pieces')->whereNull('withdrawn_at')->whereNotNull('item_id')->groupBy('item_id')->selectRaw('item_id, SUM(quantity) AS n')->pluck('n', 'item_id')->map(fn (mixed $n) => (int) $n)->all();
        $moves = $this->moves();
        [$items, $sent] = $this->items($moves);
        // Orders of a product that was deleted since keep what they have.
        $kept = DB::table('shop_cost_parts')->get()->reject(fn (object $part) => $part->item_id !== null ? isset($items[(int) $part->item_id]) : isset($moves[(int) $part->movement_id]));
        $events = $lines = [];
        foreach ($this->arrivals($kept) as $i => $came) {
            $events[] = [$came['at'], 0, $i, $came];
        }
        foreach ($items as $id => $item) {
            $events[] = [$item['paid'], 1, $id, $item];
            $lines[$item['group']][] = $id;
        }
        foreach ($moves as $id => $move) {
            $events[] = [$move['at'], 2, $id, $move];
        }
        usort($events, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        foreach ($events as [, $what, , $of]) {
            if ($what === 0) {
                /** @var array{line: int, left: int, unit: int|null, currency: string, key: string} $of */
                $this->arrive($of);
            } elseif ($what === 1) {
                /** @var Item $of */
                $this->sell($of);
            } else {
                /** @var Move $of */
                $this->move($of, $lines[$of['order'].'|'.$of['key']] ?? [], $sent[$of['id']] ?? []);
            }
        }

        return $this->write($items, $moves);
    }

    /** @return array<int, Move> what the stock history says about sold, sent, returned and lost pieces */
    private function moves(): array
    {
        $moves = [];
        foreach (DB::table('stock_movements')->whereIn('reason', ['sale', 'owed', 'resent', 'spoilt', 'refund', 'returned', ...self::LOST, ...self::FOUND])->whereNotNull('product_id')->whereNotNull('before')->whereNotNull('after')->whereColumn('before', '!=', 'after')
            ->orderBy('id')->get(['id', 'reason', 'before', 'after', 'order_id', 'product_id', 'option', 'created_at']) as $m) {
            $moves[(int) $m->id] = ['id' => (int) $m->id, 'reason' => (string) $m->reason, 'by' => (int) $m->after - (int) $m->before, 'order' => $m->order_id === null ? null : (int) $m->order_id, 'key' => $m->product_id.'|'.$m->option, 'at' => (string) $m->created_at];
        }

        return $moves;
    }

    /**
     * The lines of paid orders, with how many pieces left the shelf at the payment; and which line each sent piece belongs to.
     *
     * @param  array<int, Move>  $moves
     * @return array{0: array<int, Item>, 1: array<int, array<int, int>>}
     */
    private function items(array $moves): array
    {
        $made = Supply::ready() ? DB::table('supplier_order_lines as l')->join('supplier_orders as s', 's.id', '=', 'l.supplier_order_id')->whereNotIn('s.status', SupplierOrder::ENDED)->whereNull('l.again_of')->whereNotNull('l.item_id')->groupBy('l.item_id')->selectRaw('l.item_id, SUM(l.quantity) AS n')->pluck('n', 'item_id') : collect();
        $lines = DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')->where('o.provider', '!=', 'practice')->where('o.status', '!=', ShopOrder::PENDING)->whereNotNull('o.paid_at')->whereNotNull('i.product_id')
            ->orderBy('i.id')->get(['i.*', 'o.paid_at'])->keyBy('id');
        $groups = $lines->groupBy(fn (object $i) => $i->order_id.'|'.$i->product_id.'|'.$i->option);
        $sold = $owed = $sent = [];
        foreach ($moves as $move) {
            if ($move['order'] === null || $move['by'] > 0) {
                continue;
            }
            $left = -$move['by'];
            foreach ($groups->get($move['order'].'|'.$move['key'], collect()) as $i) {
                $most = (int) $i->quantity - (in_array($move['reason'], self::AGAIN, true) ? 0 : ($sold[$i->id] ?? 0) + ($owed[$i->id] ?? 0));
                $many = max(0, min($left, $most));
                $left -= $many;
                if ($move['reason'] === 'sale') {
                    $sold[$i->id] = ($sold[$i->id] ?? 0) + $many;
                } elseif ($many > 0) {
                    $sent[$move['id']][(int) $i->id] = $many;
                    if ($move['reason'] === 'owed') {
                        $owed[$i->id] = ($owed[$i->id] ?? 0) + $many;
                    }
                }
            }
        }
        // A line whose size the office changed took its pieces on that day, not when it was paid.
        $swapped = DB::table('stock_movements')->where('reason', 'swapped')->whereNotNull('order_id')->whereColumn('after', '<', 'before')->groupBy('order_id', 'product_id', 'option')
            ->selectRaw('order_id, product_id, option, MAX(created_at) AS at')->get()->mapWithKeys(fn (object $m) => [$m->order_id.'|'.$m->product_id.'|'.$m->option => (string) $m->at]);
        $items = [];
        foreach ($lines as $id => $i) {
            $all = (int) $i->quantity;
            $rest = max(0, $all - ($sold[$id] ?? 0) - ($owed[$id] ?? 0) - (int) ($i->owed ?? 0));
            // Pieces the buyer did not want any more, that were not there yet: they never leave, and never cost anything.
            $never = min($rest, (int) ($i->stopped ?? 0));
            if ($never > 0) {
                $this->rows[] = ['item' => (int) $id, 'move' => 0, 'line' => self::NONE, 'quantity' => -$never, 'unit' => null, 'currency' => ''];
            }
            // What a supplier makes for this order did not come from the shelf.
            $open = max(0, $all - $never - (int) ($made[$id] ?? 0));
            $base = min($open, $sold[$id] ?? $rest - $never);
            $this->open[(int) $id] = $open - $base;
            $items[(int) $id] = ['id' => (int) $id, 'key' => $i->product_id.'|'.$i->option, 'group' => $i->order_id.'|'.$i->product_id.'|'.$i->option, 'paid' => isset($sold[$id]) ? (string) $i->paid_at : ($swapped[$i->order_id.'|'.$i->product_id.'|'.$i->option] ?? (string) $i->paid_at), 'base' => $base, 'later' => $i->later_note !== null && ! isset($sold[$id])];
        }

        return [$items, $sent];
    }

    /**
     * @param  Collection<int, \stdClass>  $kept
     * @return list<array{at: string, key: string, line: int, left: int, unit: int|null, currency: string}>
     */
    private function arrivals(Collection $kept): array
    {
        $used = $kept->groupBy('purchase_line_id')->map(fn (Collection $parts) => (int) $parts->sum(fn (object $p) => (int) $p->quantity))->all();
        $arrivals = [];
        foreach (DB::table('stock_movements as m')->where('m.reason', 'received')->join('purchase_lines as l', 'l.id', '=', 'm.purchase_line_id')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->whereNotNull('m.product_id')
            ->orderBy('m.id')->get(['m.product_id', 'l.option', 'l.id', 'm.quantity', 'l.unit_minor', 'p.currency', 'm.created_at']) as $came) {
            $gone = min((int) $came->quantity, max(0, $used[$came->id] ?? 0));
            $used[$came->id] = ($used[$came->id] ?? 0) - $gone;
            $arrivals[] = ['at' => (string) $came->created_at, 'key' => $came->product_id.'|'.$came->option, 'line' => (int) $came->id, 'left' => (int) $came->quantity - $gone, 'unit' => $came->unit_minor === null ? null : (int) $came->unit_minor, 'currency' => (string) $came->currency];
        }

        return $arrivals;
    }

    /** @param  array{line: int, left: int, unit: int|null, currency: string, key: string}  $came */
    private function arrive(array $came): void
    {
        $key = $came['key'];
        $this->shelf[$key][] = ['line' => $came['line'], 'left' => $came['left'], 'unit' => $came['unit'], 'currency' => $came['currency']];
        // Those who paid before it came are first.
        foreach ($this->waiting[$key] ?? [] as $i => $wait) {
            $this->waiting[$key][$i]['left'] = $this->take($wait['item'], 0, $key, $wait['left']);
        }
    }

    /** @param  Item  $item */
    private function sell(array $item): void
    {
        $open = $this->cover($item['id'], $this->take($item['id'], 0, $item['key'], $item['base']));
        if ($open > 0 && $item['later']) {
            $this->waiting[$item['key']][] = ['item' => $item['id'], 'left' => $open];
        } elseif ($open > 0) {
            $this->has[$item['id']][] = ['at' => null, 'line' => self::NONE, 'left' => $open, 'unit' => null, 'currency' => '', 'typed' => false];
        }
    }

    /**
     * @param  Move  $move
     * @param  list<int>  $lines  of the same order, product and size
     * @param  array<int, int>  $sent  pieces by order line
     */
    private function move(array $move, array $lines, array $sent): void
    {
        if ($move['order'] === null) {
            if ($move['by'] < 0 && in_array($move['reason'], self::LOST, true)) {
                $this->lose($move);
            } elseif ($move['by'] > 0 && in_array($move['reason'], self::FOUND, true)) {
                $this->recover($move);
            }
        } elseif ($move['by'] > 0 && in_array($move['reason'], ['refund', 'returned'], true)) {
            $this->back($move, $lines);
        } elseif (in_array($move['reason'], ['owed', ...self::AGAIN], true)) {
            foreach ($sent as $id => $many) {
                $again = in_array($move['reason'], self::AGAIN, true);
                if (! $again) {
                    $many = min($many, $this->open[$id] ?? 0);
                    $this->open[$id] = ($this->open[$id] ?? 0) - $many;
                }
                $without = $this->take($id, $move['id'], $move['key'], $many);
                $open = $this->cover($id, $without);
                if ($open > 0) {
                    $this->has[$id][] = ['at' => null, 'line' => self::NONE, 'left' => $open, 'unit' => null, 'currency' => '', 'typed' => false];
                }
                if ($again && $without > 0) {
                    // More pieces than were sold: the row says how many, so that their cost is asked for.
                    $this->rows[] = ['item' => $id, 'move' => $move['id'], 'line' => self::NONE, 'quantity' => $without, 'unit' => null, 'currency' => ''];
                }
            }
        }
    }

    /** Takes pieces from what is here, the oldest first. @return int how many were not there */
    private function take(int $item, int $move, string $key, int $pieces): int
    {
        foreach ($this->shelf[$key] ?? [] as $i => $came) {
            $many = min($pieces, $came['left']);
            if ($many > 0) {
                $this->shelf[$key][$i]['left'] -= $many;
                $pieces -= $many;
                $this->rows[] = ['item' => $item, 'move' => $move, 'line' => $came['line'], 'quantity' => $many, 'unit' => $came['unit'], 'currency' => $came['currency']];
                if ($item !== 0) {
                    $typed = $came['unit'] === null ? min($many, $this->typed[$item] ?? 0) : 0;
                    $this->typed[$item] = ($this->typed[$item] ?? 0) - $typed;
                    foreach ([[$typed, true], [$many - $typed, false]] as [$n, $is]) {
                        if ($n > 0) {
                            $this->has[$item][] = ['at' => $i, 'line' => $came['line'], 'left' => $n, 'unit' => $came['unit'], 'currency' => $came['currency'], 'typed' => $is];
                        }
                    }
                } else {
                    $this->gone[$key][] = ['row' => (int) array_key_last($this->rows), 'at' => $i, 'left' => $many];
                }
            }
        }

        return $pieces;
    }

    /** The owner typed what some of them cost. @return int how many are still unknown */
    private function cover(int $item, int $pieces): int
    {
        $typed = min($pieces, $this->typed[$item] ?? 0);
        if ($typed > 0) {
            $this->typed[$item] -= $typed;
            $this->has[$item][] = ['at' => null, 'line' => self::NONE, 'left' => $typed, 'unit' => null, 'currency' => '', 'typed' => true];
        }

        return $pieces - $typed;
    }

    /**
     * Good pieces of an order that went back to the shelf: the last ones that left come back first.
     *
     * @param  Move  $move
     * @param  list<int>  $items
     */
    private function back(array $move, array $items): void
    {
        $left = $move['by'];
        foreach (array_reverse($items) as $item) {
            for ($i = count($this->has[$item] ?? []) - 1; $i >= 0 && $left > 0; $i--) {
                $part = $this->has[$item][$i];
                $many = min($left, $part['left']);
                if ($many === 0) {
                    continue;
                }
                $left -= $many;
                $this->has[$item][$i]['left'] -= $many;
                if ($part['at'] !== null) {
                    $this->shelf[$move['key']][$part['at']]['left'] += $many;
                }
                // What the owner typed stays with the order until the owner takes it back.
                if (! $part['typed']) {
                    $this->rows[] = ['item' => $item, 'move' => $move['id'], 'line' => $part['line'], 'quantity' => -$many, 'unit' => $part['unit'], 'currency' => $part['currency']];
                }
            }
        }
    }

    /** @param  Move  $move */
    private function lose(array $move): void
    {
        $open = $this->take(0, $move['id'], $move['key'], -$move['by']);
        if ($open > 0) {
            $this->rows[] = ['item' => 0, 'move' => $move['id'], 'line' => self::NONE, 'quantity' => $open, 'unit' => null, 'currency' => ''];
            $this->gone[$move['key']][] = ['row' => (int) array_key_last($this->rows), 'at' => null, 'left' => $open];
        }
    }

    /** Pieces that were lost and are there after all: the last lost ones first. @param  Move  $move */
    private function recover(array $move): void
    {
        $left = $move['by'];
        $gone = $this->gone[$move['key']] ?? [];
        for ($i = count($gone) - 1; $i >= 0 && $left > 0; $i--) {
            $many = min($left, $gone[$i]['left']);
            if ($many === 0) {
                continue;
            }
            $left -= $many;
            $this->gone[$move['key']][$i]['left'] -= $many;
            if ($gone[$i]['at'] !== null) {
                $this->shelf[$move['key']][$gone[$i]['at']]['left'] += $many;
            }
            $row = $this->rows[$gone[$i]['row']];
            if ($row['unit'] === null) {
                // Nothing was booked for them, so there is nothing to take back, and nothing to ask any more.
                $this->rows[$gone[$i]['row']]['quantity'] -= $many;
            } else {
                $this->rows[] = ['move' => $move['id'], 'quantity' => -$many] + $row;
            }
        }
    }

    /**
     * Writes down what is different from before.
     *
     * @param  array<int, Item>  $items
     * @param  array<int, Move>  $moves
     * @return array{items: list<int>, movements: list<int>}
     */
    private function write(array $items, array $moves): array
    {
        $new = $old = [];
        foreach ($this->rows as $row) {
            $part = $row['line'].'|'.$row['unit'].'|'.$row['currency'];
            $new[$row['item'].'|'.$row['move']][$part] = ($new[$row['item'].'|'.$row['move']][$part] ?? 0) + $row['quantity'];
        }
        foreach (DB::table('shop_cost_parts')->get() as $row) {
            if ($row->item_id !== null ? isset($items[(int) $row->item_id]) : isset($moves[(int) $row->movement_id])) {
                $old[(int) $row->item_id.'|'.(int) $row->movement_id][$row->purchase_line_id.'|'.$row->unit_minor.'|'.trim((string) $row->currency)] = (int) $row->quantity;
            }
        }
        $changed = ['items' => [], 'movements' => []];
        foreach (array_keys($new + $old) as $of) {
            $parts = array_filter($new[$of] ?? []);
            $before = $old[$of] ?? [];
            ksort($parts);
            ksort($before);
            if ($parts === $before) {
                continue;
            }
            [$item, $move] = array_map(intval(...), explode('|', $of));
            $about = ['item_id' => $item ?: null, 'movement_id' => $move ?: null];
            DB::table('shop_cost_parts')->where($about)->delete();
            foreach ($parts as $part => $quantity) {
                [$line, $unit, $currency] = explode('|', $part);
                DB::table('shop_cost_parts')->insert($about + ['purchase_line_id' => (int) $line, 'quantity' => $quantity, 'unit_minor' => $unit === '' ? null : (int) $unit, 'currency' => $currency, 'created_at' => now()]);
            }
            $move === 0 ? $changed['items'][$item] = $item : $changed['movements'][$move] = $move;
        }

        return ['items' => array_values($changed['items']), 'movements' => array_values($changed['movements'])];
    }

    /**
     * What the pieces cost, by currency, of those whose cost is known.
     *
     * @param  Collection<int, \stdClass>  $parts
     * @return array<string, array{minor: int, pieces: int}>
     */
    public static function sums(Collection $parts): array
    {
        $sums = [];
        foreach ($parts->whereNotNull('unit_minor') as $part) {
            $sums[$part->currency] ??= ['minor' => 0, 'pieces' => 0];
            $sums[$part->currency]['minor'] += abs((int) $part->quantity) * (int) $part->unit_minor;
            $sums[$part->currency]['pieces'] += abs((int) $part->quantity);
        }

        return $sums;
    }
}
