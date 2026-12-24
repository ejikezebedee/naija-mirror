<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\StockPlace;
use App\Models\Supplier;
use App\Services\AuditLogger;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** What was bought from suppliers, and what of it came. The site orders and pays nothing: the owner does, and writes it here. */
final class PurchaseController
{
    public function __construct(private readonly StockBook $book, private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->maySee();

        return view('admin.shop.purchases', ['purchases' => Purchase::query()->with(['supplier', 'lines'])->orderByDesc('id')->paginate(30), 'suppliers' => Supplier::query()->whereNull('archived_at')->orderBy('name')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->mayBuy();
        $purchase = Purchase::query()->create($this->typed($request) + ['status' => 'draft', 'user_id' => $request->user()->id]);
        $this->audit->record('shop.purchase_started', $purchase, ['supplier' => $purchase->supplier->name]);

        return redirect()->route('admin.shop.purchases.show', $purchase);
    }

    public function show(Purchase $purchase): View
    {
        $this->maySee();

        return view('admin.shop.purchase', ['purchase' => $purchase->load('supplier'), 'lines' => $purchase->lines()->orderBy('id')->get(), 'suppliers' => Supplier::query()->whereNull('archived_at')->orWhere('id', $purchase->supplier_id)->orderBy('name')->get(),
            'rows' => $purchase->status === 'draft' ? array_values(array_filter($this->book->rows(), fn (array $r) => $r['left'] !== null)) : [], 'places' => StockPlace::query()->used()->get()]);
    }

    public function update(Request $request, Purchase $purchase): RedirectResponse
    {
        $this->mayBuy();
        $data = $this->typed($request, $purchase);
        $this->draft($purchase, function (Purchase $p) use ($data): void {
            if ($data['currency'] !== $p->currency && $p->lines()->whereNotNull('unit_minor')->exists()) {
                throw ValidationException::withMessages(['currency' => 'The costs here are in '.$p->currency.'. Remove those products first, then change the currency.']);
            }
            $p->update($data);
        });

        return redirect()->route('admin.shop.purchases.show', $purchase)->with('message', 'Saved.');
    }

    public function line(Request $request, Purchase $purchase): RedirectResponse
    {
        $this->mayBuy();
        $request->merge(['unit' => Money::typed($request->input('unit'), $purchase->currency)]);
        $data = $request->validate(['item' => ['required', 'string', 'regex:/^\d+\|/'], 'quantity' => ['required', 'integer', 'min:1', 'max:1000000'], 'unit' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000']],
            ['item.*' => 'Choose a product.', 'quantity.*' => 'Write how many, 1 or more.', 'unit.*' => 'Write the cost of one piece like 4.99, or leave it empty.']);
        [$product, $option] = self::item($data['item']);
        $variant = ProductVariant::query()->where('product_id', $product->id)->where('option', $option)->first();
        $this->draft($purchase, function (Purchase $p) use ($product, $option, $variant, $data): void {
            abort_if($p->lines()->count() >= 200, 422);
            // The same size twice is one line with the new numbers.
            $p->lines()->updateOrCreate(['product_id' => $product->id, 'option' => $option], ['name' => $product->name, 'sku' => $variant?->sku, 'quantity' => (int) $data['quantity'], 'unit_minor' => isset($data['unit']) ? Money::minor($data['unit']) : null]);
        });

        return redirect()->route('admin.shop.purchases.show', $purchase)->with('message', 'Added.');
    }

    public function removeLine(Purchase $purchase, int $line): RedirectResponse
    {
        $this->mayBuy();
        $this->draft($purchase, fn (Purchase $p) => $p->lines()->whereKey($line)->delete());

        return redirect()->route('admin.shop.purchases.show', $purchase)->with('message', 'Removed.');
    }

    /** The owner says: I ordered this. */
    public function ordered(Purchase $purchase): RedirectResponse
    {
        $this->mayBuy();
        $this->draft($purchase, function (Purchase $p): void {
            if (! $p->lines()->exists()) {
                throw ValidationException::withMessages(['lines' => 'Add what you ordered first.']);
            }
            $p->update(['status' => 'ordered', 'ordered_at' => now()]);
        });
        $this->audit->record('shop.purchase_ordered', $purchase);

        return redirect()->route('admin.shop.purchases.show', $purchase)->with('message', 'Written down as ordered. Fill in below what comes.');
    }

    public function receive(Request $request, Purchase $purchase): RedirectResponse
    {
        abort_unless(Stock::hasBook(), 404);
        Gate::authorize('shop.stock');
        $number = ['nullable', 'integer', 'min:0', 'max:1000000'];
        $data = $request->validate(['good' => ['nullable', 'array'], 'good.*' => $number, 'damaged' => ['nullable', 'array'], 'damaged.*' => $number, 'place' => ['nullable', 'integer', Rule::exists('stock_places', 'id')->whereNull('closed_at')],
            'lot' => ['nullable', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:300'], 'form' => ['required', 'uuid']], ['good.*.*' => 'Write whole numbers.', 'damaged.*.*' => 'Write whole numbers.', 'form.*' => 'Open this page again and repeat it.']);
        $this->book->receive($purchase, array_map('intval', array_filter($data['good'] ?? [])), array_map('intval', array_filter($data['damaged'] ?? [])),
            ['place' => StockController::place($data['place'] ?? null), 'lot' => $data['lot'] ?? null, 'note' => $data['note'] ?? null, 'form' => $data['form']], $request->user());
        $this->audit->record('shop.purchase_received', $purchase);

        return redirect()->route('admin.shop.purchases.show', $purchase)->with('message', 'Written down, and added to the stock.');
    }

    /** Nothing more will come. */
    public function close(Purchase $purchase): RedirectResponse
    {
        $this->mayBuy();
        DB::transaction(function () use ($purchase): void {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->isOpen(), 409);
            $locked->update(['status' => 'closed', 'closed_at' => now()]);
        });
        $this->audit->record('shop.purchase_closed', $purchase);

        return redirect()->route('admin.shop.purchases.show', $purchase)->with('message', 'Closed. Nothing more is expected.');
    }

    public function destroy(Purchase $purchase): RedirectResponse
    {
        $this->mayBuy();
        $this->draft($purchase, fn (Purchase $p) => $p->delete());
        $this->audit->record('shop.purchase_dropped', null, ['number' => $purchase->number()]);

        return redirect()->route('admin.shop.purchases')->with('message', 'Deleted.');
    }

    /** @return array{0: Product, 1: string} */
    public static function item(string $item): array
    {
        [$id, $option] = explode('|', $item, 2);
        $product = Product::query()->find((int) $id);
        if ($product === null || ! $product->isPosted() || ! $product->hasOption($option === '' ? null : $option)) {
            throw ValidationException::withMessages(['item' => 'Choose a product.']);
        }

        return [$product, $option];
    }

    /** @param  callable(Purchase): mixed  $change  only while nothing is ordered */
    private function draft(Purchase $purchase, callable $change): void
    {
        DB::transaction(function () use ($purchase, $change): void {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'draft', 409);
            $change($locked);
        });
    }

    /** @return array<string, mixed> */
    private function typed(Request $request, ?Purchase $purchase = null): array
    {
        $currency = is_string($c = $request->input('currency')) ? $c : '';
        $request->merge(['delivery' => Money::typed($request->input('delivery'), $currency)]);
        $data = $request->validate([
            'supplier' => ['required', 'integer', Rule::exists('suppliers', 'id')->where(fn ($q) => $q->whereNull('archived_at')->when($purchase !== null, fn ($q) => $q->orWhere('id', $purchase?->supplier_id)))],
            'currency' => ['required', Rule::in(array_keys(Money::CURRENCIES))],
            'delivery' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
            'expected_on' => ['nullable', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:1000'],
        ], ['supplier.*' => 'Choose a supplier.', 'delivery.*' => 'Write the delivery cost like 4.99, or leave it empty.']);

        return ['supplier_id' => (int) $data['supplier'], 'currency' => $data['currency'], 'delivery_minor' => isset($data['delivery']) ? Money::minor($data['delivery']) : null, 'expected_on' => $data['expected_on'] ?? null, 'note' => $data['note'] ?? null];
    }

    private function maySee(): void
    {
        abort_unless(Stock::hasBook(), 404);
        abort_unless(Gate::any(['shop.stock', 'shop.purchases']), 403);
    }

    private function mayBuy(): void
    {
        abort_unless(Stock::hasBook(), 404);
        Gate::authorize('shop.purchases');
    }
}
