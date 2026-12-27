<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\ShopOrder;
use App\Models\StockHold;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\StockPlace;
use App\Models\Stocktake;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Everything people do with the pieces themselves: change, move, receive and count them, and what that tells them.
 * The product's own number stays the one that counts (Stock); a place has a share of it, and the main place has the rest.
 */
final class StockBook
{
    /** What somebody can say happened: the words, whether good pieces come or go, and whether damaged ones do. */
    public const KINDS = [
        'found' => ['Found more', 1, 0], 'lost' => ['Missing', -1, 0], 'used' => ['Given away or used', -1, 0],
        'damaged' => ['Damaged', -1, 1], 'returned' => ['Came back from a buyer, good', 1, 0], 'returned_damaged' => ['Came back from a buyer, damaged', 0, 1],
        'scrapped' => ['Damaged ones thrown away', 0, -1], 'moved' => ['Moved to another place', 0, 0],
    ];

    /** How far back sales are counted, and how long new stock should last. */
    public const DAYS = 30;

    public function __construct(private readonly Stock $stock, private readonly \App\Services\ContentCache $cache) {}

    /** @param  array{option: string, kind: string, quantity: int, place: ?int, to_place: ?int, note: ?string, form: string}  $asked */
    public function change(Product $product, array $asked, User $user): void
    {
        [, $good, $bad] = self::KINDS[$asked['kind']];
        [$option, $quantity, $place] = [$asked['option'], $asked['quantity'], $asked['place']];
        DB::transaction(function () use ($product, $asked, $user, $good, $bad, $option, $quantity, $place): void {
            $product = $this->lock($product->id, $option);
            if (StockMovement::query()->where('form', $asked['form'])->exists()) {
                return; // the button was pressed twice
            }
            $total = $this->total($product, $option);
            $here = $this->at($product, $option, $place, $total);
            $variant = ProductVariant::query()->where('product_id', $product->id)->where('option', $option)->firstOrFail();
            if (($good < 0 || $asked['kind'] === 'moved') && $quantity > $here) {
                throw ValidationException::withMessages(['quantity' => $here === 0 ? 'The site says none is there.' : "The site says only {$here} ".($here === 1 ? 'is' : 'are').' there. Count again, or say first that you found more.']);
            }
            if ($bad < 0 && $quantity > $variant->damaged) {
                throw ValidationException::withMessages(['quantity' => $variant->damaged === 0 ? 'No damaged ones are written down.' : "Only {$variant->damaged} damaged are written down."]);
            }
            $about = ['quantity' => $quantity, 'place_id' => $place, 'note' => $asked['note'], 'form' => $asked['form']];
            if ($asked['kind'] === 'moved') {
                $this->level($product, $option, $place, -$quantity);
                $this->level($product, $option, $asked['to_place'], $quantity);
                $this->stock->write($product, $option, 'moved', $total, $total, null, $user, $about + ['to_place_id' => $asked['to_place']]);
            } elseif ($good === 0) {
                $this->stock->write($product, $option, $asked['kind'], $total, $total, null, $user, $about);
            } else {
                $this->put($product, $option, $place, $good * $quantity, $asked['kind'], $user, $about);
            }
            if ($bad !== 0) {
                $variant->increment('damaged', $bad * $quantity);
            }
        }, 3);
        $this->cache->bump();
    }

    /**
     * Pieces of a purchase that came.
     *
     * @param  array<int, int>  $good  by line
     * @param  array<int, int>  $damaged  by line
     * @param  array{place: ?int, lot: ?string, note: ?string, form: string}  $about
     */
    public function receive(Purchase $purchase, array $good, array $damaged, array $about, User $user): void
    {
        $lines = $purchase->lines()->orderBy('product_id')->orderBy('id')->get()->filter(fn (PurchaseLine $l) => ($good[$l->id] ?? 0) + ($damaged[$l->id] ?? 0) > 0);
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['good' => 'Write down how many came.']);
        }
        DB::transaction(function () use ($purchase, $lines, $good, $damaged, $about, $user): void {
            $purchase = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $products = Product::query()->whereKey($lines->pluck('product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (StockMovement::query()->where('form', $about['form'])->exists()) {
                return;
            }
            abort_unless($purchase->isOpen(), 409);
            foreach (PurchaseLine::query()->whereKey($lines->modelKeys())->orderBy('product_id')->orderBy('id')->get() as $line) {
                [$fine, $broken] = [$good[$line->id] ?? 0, $damaged[$line->id] ?? 0];
                if ($fine + $broken > $line->open()) {
                    throw ValidationException::withMessages(['good.'.$line->id => $line->label().': only '.$line->open().' '.($line->open() === 1 ? 'is' : 'are').' still expected. If more came, write the rest down as “Found more” on the stock page.']);
                }
                $product = $products->get($line->product_id);
                if ($product === null || ! $product->hasOption($line->option === '' ? null : $line->option) || $this->numberOf($product, $line->option) === null) {
                    throw ValidationException::withMessages(['good.'.$line->id => $line->label().': this size is gone or has no limit. Put it on the product’s page with a number first, 0 is fine.']);
                }
                $this->stock->record($product, 'correction');
                $more = ['place_id' => $about['place'], 'lot' => $about['lot'], 'note' => $about['note'], 'form' => $about['form'], 'purchase_line_id' => $line->id];
                if ($fine > 0) {
                    $this->put($product, $line->option, $about['place'], $fine, 'received', $user, $more + ['quantity' => $fine]);
                }
                if ($broken > 0) {
                    ProductVariant::query()->where('product_id', $product->id)->where('option', $line->option)->firstOrFail()->increment('damaged', $broken);
                    $total = $this->total($product, $line->option);
                    $this->stock->write($product, $line->option, 'arrived_damaged', $total, $total, null, $user, $more + ['quantity' => $broken]);
                }
                $line->update(['received' => $line->received + $fine, 'damaged' => $line->damaged + $broken]);
            }
            $left = $purchase->lines()->get()->sum(fn (PurchaseLine $l) => $l->open());
            $purchase->update($left === 0 ? ['status' => 'received', 'closed_at' => now()] : ['status' => 'part']);
        }, 3);
        $this->cache->bump();
    }

    /**
     * Writes counted numbers down. A number that did not change is left alone: it was counted earlier, and pieces may
     * have been sold since.
     *
     * @param  array<string, int|null>  $counted  by "product|size"; null = not counted
     */
    public function count(Stocktake $count, array $counted): void
    {
        DB::transaction(function () use ($count, $counted): void {
            $ids = collect($counted)->keys()->map(fn (string $key) => (int) strtok($key, '|'))->unique()->sort()->values()->all();
            $count = Stocktake::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            abort_if($count->closed_at !== null, 409);
            $products = Product::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            // The main place still has the pieces whose parcels have not left; the number does not count them any more.
            $waiting = $count->place_id === null ? Stock::waiting($ids) : [];
            $known = $count->lines()->get()->keyBy(fn (\App\Models\StocktakeLine $l) => $l->product_id.'|'.$l->option);
            foreach ($counted as $key => $number) {
                [$id, $option] = explode('|', $key, 2);
                $product = $products->get((int) $id);
                $line = $known->get($key);
                if ($number === null) {
                    $line?->delete();
                } elseif ($product !== null && ($total = $this->numberOf($product, $option)) !== null && $line?->counted !== $number) {
                    $count->lines()->updateOrCreate(['product_id' => $product->id, 'option' => $option], ['expected' => $this->at($product, $option, $count->place_id, $total) + ($waiting[$product->id][$option] ?? 0), 'counted' => $number]);
                }
            }
        }, 3);
    }

    /** The differences go into the stock. @return int how many sizes changed */
    public function finish(Stocktake $count, User $user): int
    {
        $changed = DB::transaction(function () use ($count, $user): int {
            $count = Stocktake::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            if ($count->closed_at !== null) {
                return 0;
            }
            $lines = $count->lines()->orderBy('product_id')->orderBy('id')->lockForUpdate()->get();
            $products = Product::query()->whereKey($lines->pluck('product_id')->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $changed = 0;
            foreach ($lines as $line) {
                $product = $products->get($line->product_id);
                if ($product === null || $line->difference() === 0 || ($total = $this->numberOf($product, $line->option)) === null) {
                    continue;
                }
                $this->stock->record($product, 'correction');
                // Never below nothing: some of the missing ones may have been sold since.
                $by = max($line->difference(), -$this->at($product, $line->option, $count->place_id, $total));
                if ($by !== 0) {
                    $this->put($product, $line->option, $count->place_id, $by, 'counted', $user, ['quantity' => abs($by), 'place_id' => $count->place_id, 'note' => "Count {$count->id}: {$line->counted} counted, {$line->expected} expected"]);
                    $changed++;
                }
            }
            $count->update(['closed_at' => now()]);

            return $changed;
        }, 3);
        $this->cache->bump();

        return $changed;
    }

    /**
     * Every size with a number, and what is promised, coming, damaged and elsewhere.
     *
     * @param  list<int>|null  $only  product ids
     * @return list<array{product: Product, variant: ProductVariant, option: string, left: int|null, held: int, owed: int, free: int|null, incoming: int, damaged: int, waiting: int, places: array<int, StockLevel>}>
     */
    public function rows(?array $only = null): array
    {
        $products = Product::query()->whereNull('archived_at')->whereNull('buy_url')->when($only !== null, fn ($q) => $q->whereKey($only))->orderBy('position')->orderBy('name')->orderBy('id')->get()->filter(fn (Product $p) => $p->isPosted());
        $ids = $products->modelKeys();
        $by = fn (mixed $row) => $row->product_id.'|'.$row->option;
        $variants = ProductVariant::query()->whereIn('product_id', $ids)->where('active', true)->orderBy('position')->orderBy('id')->get()->groupBy('product_id');
        $held = StockHold::query()->whereIn('product_id', $ids)->where('until', '>', now())->toBase()->selectRaw('product_id, `option`, SUM(quantity) AS total')->groupBy('product_id', 'option')->get()->keyBy($by);
        $owed = Stock::bySize(Stock::owedRows()->whereIn('i.product_id', $ids), 'i.owed');
        $waiting = Stock::waiting($ids);
        $incoming = $this->expected()->whereIn('l.product_id', $ids)->get()->keyBy($by);
        $levels = StockLevel::query()->whereIn('product_id', $ids)->get()->groupBy($by);
        $rows = [];
        foreach ($products as $product) {
            foreach ($variants->get($product->id, []) as $variant) {
                $key = $product->id.'|'.$variant->option;
                $left = $this->numberOf($product, $variant->option);
                $promised = [(int) ($held->get($key)->total ?? 0), $owed[$product->id][$variant->option] ?? 0];
                $rows[] = ['product' => $product, 'variant' => $variant, 'option' => $variant->option, 'left' => $left, 'held' => $promised[0], 'owed' => $promised[1],
                    'free' => $left === null ? null : max(0, $left - array_sum($promised)), 'incoming' => (int) ($incoming->get($key)->total ?? 0), 'damaged' => $variant->damaged, 'waiting' => $waiting[$product->id][$variant->option] ?? 0,
                    'places' => $levels->get($key, collect())->keyBy('place_id')->all()];
            }
        }

        return $rows;
    }

    /** @return array<string, int> what suppliers still have to bring, by size */
    public function incoming(int $product): array
    {
        return $this->incomingOf([$product])[$product] ?? [];
    }

    /**
     * @param  list<int>  $products
     * @return array<int, array<string, int>> by product and size
     */
    private function incomingOf(array $products): array
    {
        $coming = [];
        foreach ($this->expected()->whereIn('l.product_id', $products)->get() as $row) {
            $coming[(int) $row->product_id][(string) $row->option] = (int) $row->total;
        }

        return $coming;
    }

    private function expected(): \Illuminate\Database\Query\Builder
    {
        return DB::table('purchase_lines as l')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->whereIn('p.status', Purchase::OPEN)->whereRaw('l.quantity > l.received + l.damaged')
            ->selectRaw('l.product_id, l.`option`, SUM(l.quantity - l.received - l.damaged) AS total')->groupBy('l.product_id', 'l.option')->orderByRaw('MIN(l.id)');
    }

    /**
     * What to order: enough to come above the owner's own number, and for the sales of the coming days at today's speed.
     *
     * @return list<array{product: Product, option: string, left: int, incoming: int, sold: int, days: int, order: int, waiting: int}>
     */
    public function suggestions(): array
    {
        $products = Product::query()->whereNotNull('low_at')->whereNull('archived_at')->whereNull('buy_url')->orderBy('name')->get();
        Stock::knowOwed($products);
        $low = [];
        foreach ($products as $product) {
            foreach (array_keys($product->options ?: ['' => 0]) as $option) {
                $left = $product->leftOf((string) $option);
                if ($left !== null && $left <= $product->low_at) {
                    $low[] = [$product, (string) $option, $left];
                }
            }
        }
        if ($low === []) {
            return [];
        }
        // The rest is asked once for all of them, and only for those that run low.
        $ids = array_values(array_unique(array_map(fn (array $one) => $one[0]->id, $low)));
        $sold = Stock::bySize(DB::table('shop_order_items as i')->join('shop_orders as o', 'o.id', '=', 'i.order_id')->whereIn('i.product_id', $ids)->where('o.status', ShopOrder::PAID)->where('o.provider', '!=', 'practice')->where('o.paid_at', '>', now()->subDays(self::DAYS)), 'i.quantity');
        $coming = $this->incomingOf($ids);
        // How long the supplier of the last purchase needs.
        $last = DB::table('purchase_lines as l')->join('purchases as p', 'p.id', '=', 'l.purchase_id')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->whereIn('l.product_id', $ids)->groupBy('l.product_id')->selectRaw('l.product_id, MAX(p.id) AS purchase');
        $lead = DB::query()->fromSub($last, 'x')->join('purchases as p', 'p.id', '=', 'x.purchase')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->pluck('s.lead_days', 'x.product_id');
        $found = [];
        foreach ($low as [$product, $option, $left]) {
            $speed = $sold[$product->id][$option] ?? 0;
            $incoming = $coming[$product->id][$option] ?? 0;
            $days = self::DAYS + (int) $lead->get($product->id);
            $waiting = max(0, $product->owes($option) - $this->total($product, $option));
            $order = (int) $product->low_at + 1 + (int) ceil($speed * $days / self::DAYS) + $waiting - $left - $incoming;
            if ($order > 0) {
                $found[] = ['product' => $product, 'option' => $option, 'left' => $left, 'incoming' => $incoming, 'sold' => $speed, 'days' => $days, 'order' => $order, 'waiting' => $waiting];
            }
        }

        return $found;
    }

    /**
     * What the pieces that are left cost to buy, by currency. The newest purchases are taken to be the ones still here.
     * Pieces nobody wrote a cost for are counted apart, never guessed.
     *
     * @return array{sums: array<string, int>, unknown: int}
     */
    public function value(): array
    {
        $costs = StockMovement::query()->where('stock_movements.reason', 'received')->join('purchase_lines as l', 'l.id', '=', 'stock_movements.purchase_line_id')->join('purchases as p', 'p.id', '=', 'l.purchase_id')
            ->orderByDesc('stock_movements.id')->toBase()->get(['stock_movements.product_id', 'l.option', 'stock_movements.quantity', 'l.unit_minor', 'p.currency'])->groupBy(fn (object $row) => $row->product_id.'|'.$row->option);
        [$sums, $unknown] = [[], 0];
        foreach (Product::query()->whereNull('buy_url')->orderBy('id')->get()->filter(fn (Product $p) => $p->isPosted()) as $product) {
            foreach ($product->options ?: ['' => $product->stock] as $option => $left) {
                foreach ($left ? $costs->get($product->id.'|'.$option, []) : [] as $cost) {
                    $taken = min((int) $left, (int) $cost->quantity);
                    $left -= $taken;
                    if ($cost->unit_minor === null) {
                        $unknown += $taken;
                    } elseif ($taken > 0) {
                        $sums[$cost->currency] = ($sums[$cost->currency] ?? 0) + $taken * (int) $cost->unit_minor;
                    }
                }
                $unknown += (int) $left;
            }
        }

        return ['sums' => $sums, 'unknown' => $unknown];
    }

    /** How many of a size are at a place; null = the main place, which has whatever is nowhere else. */
    public function at(Product $product, string $option, ?int $place, int $total): int
    {
        $levels = StockLevel::query()->where('product_id', $product->id)->where('option', $option);

        return $place === null ? max(0, $total - (int) $levels->sum('quantity')) : (int) $levels->where('place_id', $place)->value('quantity');
    }

    private function lock(int $id, string $option): Product
    {
        $product = Product::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        if (! $product->hasOption($option === '' ? null : $option)) {
            throw ValidationException::withMessages(['option' => 'Choose a size of this product.']);
        }
        if ($this->numberOf($product, $option) === null) {
            throw ValidationException::withMessages(['option' => 'This size has no limit. Write down how many you have on the product’s page first.']);
        }
        $this->stock->record($product, 'correction');

        return $product;
    }

    private function total(Product $product, string $option): int
    {
        return (int) $this->numberOf($product, $option);
    }

    private function numberOf(Product $product, string $option): ?int
    {
        return $product->options ? $product->options[$option] ?? null : ($option === '' ? $product->stock : null);
    }

    /** @param  array<string, mixed>  $about */
    private function put(Product $product, string $option, ?int $place, int $by, string $reason, User $user, array $about): void
    {
        if ($by < 0) {
            $this->level($product, $option, $place, $by);
        }
        $product->setLeft($option === '' ? null : $option, max(0, $this->total($product, $option) + $by));
        $this->stock->record($product, $reason, null, $user, $about);
        if ($by > 0) {
            $this->level($product, $option, $place, $by);
        }
    }

    private function level(Product $product, string $option, ?int $place, int $by): void
    {
        if ($place === null) {
            return; // the main place has the rest
        }
        abort_unless(StockPlace::query()->whereKey($place)->whereNull('closed_at')->lockForUpdate()->exists(), 409);
        $level = StockLevel::query()->firstOrNew(['place_id' => $place, 'product_id' => $product->id, 'option' => $option]);
        $level->fill(['quantity' => max(0, $level->quantity + $by)])->save();
    }
}
