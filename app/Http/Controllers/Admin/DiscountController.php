<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Services\AuditLogger;
use App\Services\Shop\Finance\Margins;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The owner's discounts. One that was used is switched off, never deleted: orders name it. */
final class DiscountController
{
    public function __construct(private readonly AuditLogger $audit, private readonly Margins $margins) {}

    public function index(): View
    {
        $this->allow();
        $used = ShopOrder::query()->whereNotNull('discount_id')->where('status', '!=', ShopOrder::PENDING)->selectRaw('discount_id, COUNT(*) AS total')->groupBy('discount_id')->pluck('total', 'discount_id');
        // Orders where several counted name the first one; here every one is counted once.
        $together = ShopDiscount::hasMore() ? DB::table('shop_order_discounts')->join('shop_orders', 'shop_orders.id', '=', 'shop_order_discounts.order_id')->where('shop_orders.status', '!=', ShopOrder::PENDING)
            ->whereRaw('shop_orders.discount_id <> shop_order_discounts.discount_id')->selectRaw('shop_order_discounts.discount_id, COUNT(*) AS total')->groupBy('shop_order_discounts.discount_id')->pluck('total', 'discount_id') : collect();
        foreach ($together as $id => $total) {
            $used[$id] = (int) ($used[$id] ?? 0) + (int) $total;
        }

        return view('admin.shop.discounts', ['discounts' => ShopDiscount::query()->orderByDesc('id')->get()->sortByDesc('active')->values(), 'used' => $used, 'discount' => new ShopDiscount(['active' => true]), 'products' => $this->products(null), 'collections' => $this->collections()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow();
        $discount = new ShopDiscount($this->typed($request));
        $below = $this->below($request, $discount);
        $discount->save();
        $this->audit->record('shop.discount_added', $discount, ['name' => $discount->name, 'code' => $discount->code, 'below_lowest_margin' => $below]);

        return redirect()->route('admin.shop.discounts')->with('message', 'The discount was made.');
    }

    public function edit(ShopDiscount $discount): View
    {
        $this->allow();

        return view('admin.shop.discount', ['discount' => $discount, 'products' => $this->products($discount), 'collections' => $this->collections()]);
    }

    public function update(Request $request, ShopDiscount $discount): RedirectResponse
    {
        $this->allow();
        $discount->fill($this->typed($request, $discount));
        $below = $this->below($request, $discount);
        $discount->save();
        $this->audit->record('shop.discount_changed', $discount, ['name' => $discount->name, 'code' => $discount->code, 'active' => $discount->active, 'fields' => array_keys($discount->getChanges()), 'below_lowest_margin' => $below]);

        return redirect()->route('admin.shop.discounts')->with('message', 'Saved.');
    }

    /** Stops one that sells something below the lowest margin the owner typed, until the owner ticks that it is meant. No price is suggested. */
    private function below(Request $request, ShopDiscount $discount): bool
    {
        $names = $this->margins->soldBelow($discount);
        if ($names !== [] && ! $request->boolean('below_margin')) {
            $more = count($names) - 10;
            throw ValidationException::withMessages(['below_margin' => 'With this discount you would sell these below the lowest margin you typed: '.implode(', ', array_slice($names, 0, 10)).($more > 0 ? ' and '.$more.' more' : '')
                .'. Change the discount, or tick “Sell below my lowest margin all the same”.']);
        }

        return $names !== [];
    }

    /** @return array<string, mixed> */
    private function typed(Request $request, ?ShopDiscount $discount = null): array
    {
        $request->merge(['code' => is_string($request->input('code')) ? ShopDiscount::plain($request->input('code')) : null,
            'amounts' => Money::typedAll((array) $request->input('amounts', [])), 'minimum' => Money::typedAll((array) $request->input('minimum', []))]);
        $money = 'array:'.implode(',', array_keys(Money::WORLD));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => ['nullable', 'string', 'regex:/^[A-Z0-9-]{3,40}$/', Rule::unique('shop_discounts', 'code')->ignore($discount?->id)],
            'kind' => ['required', Rule::in(array_keys(ShopDiscount::KINDS))],
            'percent' => ['nullable', 'required_if:kind,percent', 'integer', 'min:1', 'max:100'],
            'amounts' => ['nullable', $money], 'amounts.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000'],
            'minimum' => ['nullable', $money], 'minimum.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000'],
            // Asked for by name: a list that lost its ticks must never turn into "everything".
            'scope' => ['required', Rule::in(['all', 'some', 'collections'])], 'products' => ['nullable', 'required_if:scope,some', 'array', 'max:500'], 'products.*' => ['integer', Rule::exists('products', 'id')],
            'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'most' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'collections' => ['nullable', 'required_if:scope,collections', 'array', 'max:100'], 'collections.*' => ['integer', Rule::exists('product_collections', 'id')],
            'buy_pieces' => ['nullable', 'required_if:kind,buy_get', 'integer', 'min:1', 'max:20'], 'get_pieces' => ['nullable', 'required_if:kind,buy_get', 'integer', 'min:1', 'max:20'],
            'min_pieces' => ['nullable', 'integer', 'min:2', 'max:400'], 'zone' => ['nullable', Rule::in([ShopDiscount::HOME, ShopDiscount::ABROAD])],
        ], ['code.regex' => 'A code has 3 to 40 letters and numbers.', 'code.unique' => 'You have a discount with this code.', 'percent.*' => 'Write a whole number from 1 to 100.',
            'amounts.*.*' => 'Write the amount like 5.00.', 'minimum.*.*' => 'Write the amount like 50.00.', 'scope.required' => 'Choose whether it is for all products.', 'products.required_if' => 'Tick at least one product, or choose all products.', 'collections.required_if' => 'Tick at least one collection, or choose all products.', 'buy_pieces.*' => 'Write how many to buy, from 1 to 20.', 'get_pieces.*' => 'Write how many cost less, from 1 to 20.', 'ends_at.after' => 'It must end after it starts.']);
        $amounts = CheckoutSettingsController::money($data['amounts'] ?? []);
        if ($data['kind'] === 'amount' && $amounts === []) {
            throw ValidationException::withMessages(['amounts' => 'Write how much it takes off, in at least one currency.']);
        }

        $more = ! ShopDiscount::hasMore() ? [] : ['first_order' => $request->boolean('first_order'), 'stacks' => $request->boolean('stacks'), 'zone' => $data['zone'] ?? null, 'min_pieces' => isset($data['min_pieces']) ? (int) $data['min_pieces'] : null,
            'collections' => $data['scope'] === 'collections' ? array_map('intval', array_values($data['collections'])) : null,
            'buy_pieces' => $data['kind'] === 'buy_get' ? (int) $data['buy_pieces'] : null, 'get_pieces' => $data['kind'] === 'buy_get' ? (int) $data['get_pieces'] : null];

        return $more + ['name' => $data['name'], 'code' => $data['code'] ?? null, 'kind' => $data['kind'], 'percent' => $data['kind'] === 'percent' || ($data['kind'] === 'buy_get' && isset($data['percent'])) ? (int) $data['percent'] : null, 'amounts' => $data['kind'] === 'amount' ? $amounts : null,
            'minimum' => CheckoutSettingsController::money($data['minimum'] ?? []) ?: null, 'products' => $data['scope'] === 'some' ? array_map('intval', array_values($data['products'])) : null,
            'starts_at' => $data['starts_at'] ?? null, 'ends_at' => $data['ends_at'] ?? null, 'most' => isset($data['most']) ? (int) $data['most'] : null, 'once' => $request->boolean('once'), 'active' => $request->boolean('active')];
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    private function products(?ShopDiscount $discount): \Illuminate\Support\Collection
    {
        return Product::query()->where(fn ($q) => $q->whereNull('archived_at')->orWhereIn('id', $discount->products ?? []))->orderBy('name')->get()
            ->mapWithKeys(fn (Product $p) => [$p->id => $p->name.($p->archived_at === null ? '' : ' (archived)')]);
    }

    /** @return \Illuminate\Support\Collection<int, string> */
    private function collections(): \Illuminate\Support\Collection
    {
        return ShopDiscount::hasMore() && Product::hasCatalogue() ? ProductCollection::query()->orderBy('name')->pluck('name', 'id') : collect();
    }

    private function allow(): void
    {
        abort_unless(ShopDiscount::ready(), 404);
        Gate::authorize('shop.settings');
    }
}
