<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductParcel;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\Shipping\Parcels;
use App\Support\Money;
use App\Support\Shop;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Weight, size and customs details of one piece of a product. The site suggests none of them. */
final class ProductParcelController
{
    public function edit(Product $product): View
    {
        $this->allow($product);

        return view('admin.shop.product-parcel', ['product' => $product, 'parcel' => ProductParcel::query()->where('product_id', $product->id)->first() ?? new ProductParcel, 'countries' => Shop::allCountries()]);
    }

    public function update(Request $request, Product $product, AuditLogger $audit, ContentCache $cache): RedirectResponse
    {
        $this->allow($product);
        abort_if($product->archived_at !== null, 409);
        $request->merge(['declared' => Money::typedAll((array) $request->input('declared', []))]);
        $number = fn (string $say) => ['nullable', function (string $at, mixed $value, Closure $fail) use ($say): void {
            if (! Load::typed($value)) {
                $fail($say);
            }
        }];
        $size = $number('Write the size in centimetres, like 30 or 20.5.');
        $data = $request->validate(['weight' => $number('Write the weight in kilograms, like 0.25.'), 'length' => $size, 'width' => $size, 'height' => $size,
            'customs_name' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'], 'hs_code' => ['nullable', 'string', 'regex:/^\d{4}(?:[ .]?\d{2}){0,4}$/D'], 'origin_country' => ['nullable', Rule::in(array_keys(Shop::allCountries()))],
            'declared' => ['array:'.implode(',', array_keys(Money::WORLD))], 'declared.*' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000'],
        ], ['hs_code.regex' => 'An HS code has 4 to 12 digits, like 0000.00.', 'declared.*.*' => 'Write the price like 39.99.']);
        // Three decimals of a centimetre are more than a tape measure knows: whole millimetres are kept.
        $mm = fn (?string $typed) => ($n = Load::typed($typed ?? '')) === null ? null : max(1, (int) round($n / 100));
        $values = ['weight_grams' => Load::typed($data['weight'] ?? ''), 'length_mm' => $mm($data['length'] ?? null), 'width_mm' => $mm($data['width'] ?? null), 'height_mm' => $mm($data['height'] ?? null),
            'customs_name' => $data['customs_name'] ?? null, 'hs_code' => $data['hs_code'] ?? null, 'origin_country' => $data['origin_country'] ?? null, 'declared' => CheckoutSettingsController::money($data['declared'] ?? []) ?: null];
        ProductParcel::query()->updateOrCreate(['product_id' => $product->id], $values);
        $audit->record('shop.product_parcel', $product, ['name' => $product->name]);
        // A delivery price on the product's page may depend on its weight.
        $cache->bump();

        return redirect()->route('admin.shop.parcel.product', $product)->with('message', 'Saved.');
    }

    private function allow(Product $product): void
    {
        Gate::authorize('shop.manage');
        abort_unless(Parcels::ready() && $product->isPosted(), 404);
    }
}
