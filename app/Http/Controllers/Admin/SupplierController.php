<?php

namespace App\Http\Controllers\Admin;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\AuditLogger;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The people the owner buys from. */
final class SupplierController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.suppliers', ['suppliers' => Supplier::query()->orderByRaw('archived_at IS NOT NULL')->orderBy('name')->get(), 'supplier' => new Supplier]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow();
        $supplier = Supplier::query()->create($this->typed($request));
        $this->audit->record('shop.supplier_added', $supplier, ['name' => $supplier->name]);

        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('message', 'Saved.');
    }

    public function edit(Supplier $supplier, StockBook $book): View
    {
        $this->allow();

        return view('admin.shop.supplier', ['supplier' => $supplier, 'products' => $supplier->products()->with('product')->get(), 'rows' => $book->rows(), 'purchases' => Purchase::query()->where('supplier_id', $supplier->id)->orderByDesc('id')->limit(20)->get()]);
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->allow();
        $supplier->update($this->typed($request, $supplier) + ['archived_at' => $request->boolean('archived') ? $supplier->archived_at ?? now() : null]);
        $this->audit->record('shop.supplier_changed', $supplier, ['name' => $supplier->name, 'archived' => $supplier->archived_at !== null]);

        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('message', 'Saved.');
    }

    /** What they call it and how many they say they have. */
    public function product(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['item' => ['required', 'string', 'regex:/^\d+\|/'], 'code' => ['nullable', 'string', 'max:80'], 'available' => ['nullable', 'integer', 'min:0', 'max:100000000']], ['item.*' => 'Choose a product.', 'available.*' => 'Write a whole number, or leave it empty.']);
        [$product, $option] = PurchaseController::item($data['item']);
        SupplierProduct::query()->updateOrCreate(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'option' => $option], ['code' => $data['code'] ?? null, 'available' => $data['available'] ?? null, 'checked_at' => isset($data['available']) ? now() : null]);

        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('message', 'Saved.');
    }

    public function forget(Supplier $supplier, int $line): RedirectResponse
    {
        $this->allow();
        $supplier->products()->whereKey($line)->delete();

        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('message', 'Removed.');
    }

    /** @return array<string, mixed> */
    private function typed(Request $request, ?Supplier $supplier = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('suppliers', 'name')->ignore($supplier?->id)],
            'contact' => ['nullable', 'string', 'max:200'], 'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:60'],
            'website' => ['nullable', 'url:http,https', 'max:300'], 'lead_days' => ['nullable', 'integer', 'min:0', 'max:730'], 'note' => ['nullable', 'string', 'max:1000'],
        ], ['name.unique' => 'You have a supplier with this name.', 'lead_days.*' => 'Write a whole number of days, or leave it empty.']);

        return $data + array_fill_keys(['contact', 'email', 'phone', 'website', 'lead_days', 'note'], null);
    }

    private function allow(): void
    {
        abort_unless(Stock::hasBook(), 404);
        Gate::authorize('shop.purchases');
    }
}
