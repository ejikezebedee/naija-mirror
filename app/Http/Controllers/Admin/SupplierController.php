<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use App\Services\Shop\Suppliers\Channels;
use App\Services\Shop\Suppliers\Production;
use App\Services\Shop\Suppliers\SupplierOrders;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

    public function edit(Supplier $supplier, StockBook $book, SupplierOrders $orders): View
    {
        $this->allow();

        return view('admin.shop.supplier', ['supplier' => $supplier, 'products' => $supplier->products()->with('product')->get(), 'rows' => $book->rows(), 'purchases' => Purchase::query()->where('supplier_id', $supplier->id)->orderByDesc('id')->limit(20)->get()]
            + (Supply::ready() ? ['record' => $orders->record($supplier), 'openPieces' => Production::openPieces($supplier->id), 'files' => $supplier->files()->get(), 'people' => $supplier->people()->orderBy('name')->get(), 'supplierOrders' => $supplier->supplierOrders()->limit(20)->get(),
                'free' => User::query()->where('role', Role::Supplier->value)->where('is_active', true)->whereNotIn('id', DB::table('supplier_users')->select('user_id'))->orderBy('name')->get()] : []));
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->allow();
        $supplier->update($this->typed($request, $supplier) + ['archived_at' => $request->boolean('archived') ? $supplier->archived_at ?? now() : null]);
        $this->audit->record('shop.supplier_changed', $supplier, ['name' => $supplier->name, 'archived' => $supplier->archived_at !== null] + (Supply::ready() ? ['paused' => $supplier->paused_at !== null, 'agreement' => $supplier->agreement] : []));

        return redirect()->route('admin.shop.suppliers.edit', $supplier)->with('message', 'Saved.');
    }

    /** What they call it and how many they say they have. */
    public function product(Request $request, Supplier $supplier): RedirectResponse
    {
        $this->allow();
        $currency = is_string($c = $request->input('currency')) ? $c : '';
        $request->merge(['cost' => Money::typed($request->input('cost'), $currency)]);
        $data = $request->validate(['item' => ['required', 'string', 'regex:/^\d+\|/'], 'code' => ['nullable', 'string', 'max:80'], 'available' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'cost' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'], 'currency' => ['nullable', 'required_with:cost', Rule::in(array_keys(Money::CURRENCIES))], 'min_quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'], 'turn' => ['nullable', 'integer', 'min:1', 'max:99']],
            ['item.*' => 'Choose a product.', 'available.*' => 'Write a whole number, or leave it empty.', 'cost.*' => 'Write the cost of one piece like 4.99, or leave it empty.', 'min_quantity.*' => 'Write a whole number, 1 or more, or leave it empty.', 'turn.*' => 'Write a number from 1 to 99, or leave it empty.']);
        [$product, $option] = PurchaseController::item($data['item']);
        SupplierProduct::query()->updateOrCreate(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'option' => $option], ['code' => $data['code'] ?? null, 'available' => $data['available'] ?? null, 'checked_at' => isset($data['available']) ? now() : null]
            + (Supply::ready() ? ['cost_minor' => isset($data['cost']) ? Money::minor($data['cost']) : null, 'currency' => isset($data['cost']) ? $data['currency'] : null, 'min_quantity' => $data['min_quantity'] ?? null, 'turn' => $data['turn'] ?? null] : []));
        if (Supply::ready()) {
            $this->audit->record('shop.supplier_cost', $supplier, ['product' => $product->name, 'size' => $option, 'cost' => $data['cost'] ?? null, 'currency' => $data['currency'] ?? null]);
        }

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

        return $data + array_fill_keys(['contact', 'email', 'phone', 'website', 'lead_days', 'note'], null) + (Supply::ready() && $supplier !== null ? $this->more($request, $supplier) : []);
    }

    /**
     * Everything milestone 12 keeps about a supplier, typed by the owner.
     *
     * @return array<string, mixed>
     */
    private function more(Request $request, Supplier $supplier): array
    {
        $request->merge(['ships_to' => array_values(array_filter((array) preg_split('/[\s,;]+/', strtoupper((string) (is_string($s = $request->input('ships_to')) ? $s : ''))))) ?: null]);
        $day = ['nullable', 'date_format:Y-m-d'];
        $data = $request->validate([
            'country' => ['nullable', Rule::in(array_keys(Shop::allCountries()))], 'ships_to' => ['nullable', 'array', 'max:250'], 'ships_to.*' => [Rule::in(array_keys(Shop::allCountries()))],
            'agreement' => ['nullable', Rule::in(array_keys(Supplier::AGREEMENTS))], 'agreement_on' => $day, 'agreement_until' => $day,
            'make_days' => ['nullable', 'integer', 'min:0', 'max:730'], 'week_pieces' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'quality_note' => ['nullable', 'string', 'max:1000'],
            'channel' => ['nullable', Rule::in(Channels::usable())], 'pause_note' => ['nullable', 'string', 'max:300'], 'check_note' => ['nullable', 'string', 'max:300'],
        ], ['ships_to.*' => 'Write the countries as two letters each, like NG, GH.', 'channel.*' => 'This way of sending is not connected yet.', 'make_days.*' => 'Write a whole number of days, or leave it empty.', 'week_pieces.*' => 'Write a whole number, or leave it empty.']);
        $checked = $request->boolean('checked');

        return ['paused_at' => $request->boolean('paused') ? $supplier->paused_at ?? now() : null, 'checked_at' => $checked ? $supplier->checked_at ?? now() : null, 'checked_by' => $checked ? $supplier->checked_by ?? $request->user()->id : null,
            'agreement' => $data['agreement'] ?? 'none', 'channel' => $data['channel'] ?? 'hand'] + array_intersect_key($data, array_flip(['country', 'ships_to', 'agreement_on', 'agreement_until', 'make_days', 'week_pieces', 'quality_note', 'pause_note', 'check_note']))
            + array_fill_keys(['country', 'ships_to', 'agreement_on', 'agreement_until', 'make_days', 'week_pieces', 'quality_note', 'pause_note', 'check_note'], null);
    }

    private function allow(): void
    {
        abort_unless(Stock::hasBook(), 404);
        Gate::authorize('shop.purchases');
    }
}
