<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductLabel;
use App\Models\ShopMaker;
use App\Models\SizeChart;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Shop\Legal\Care;
use App\Services\Shop\Legal\Fibres;
use App\Services\Shop\Legal\Markets;
use App\Services\Shop\Legal\PriceMemory;
use App\Support\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** What must stand beside a product. The site fills in none of it. */
final class ProductLabelController
{
    public function edit(Product $product): View
    {
        $this->allow($product);
        $label = $product->label ?? new ProductLabel;
        $rows = [];
        foreach ($label->fibres ?? [] as $part) {
            foreach ($part['fibres'] as $fibre) {
                $rows[] = ['part' => $part['part'], 'name' => $fibre['name'], 'percent' => $fibre['percent']];
            }
        }

        return view('admin.shop.product-label', ['product' => $product, 'label' => $label, 'rows' => (array) old('fibres', $rows), 'charts' => SizeChart::query()->orderBy('name')->get(), 'makers' => ShopMaker::query()->orderBy('name')->get(),
            'places' => implode(', ', array_map(fn (string $code) => Shop::allCountries()[$code] ?? $code, $label->countries['countries'] ?? [])), 'prices' => $label->show_reduced && $product->prices() !== [] && ! $product->isFree() ? PriceMemory::explain($product) : []]);
    }

    public function update(Request $request, Product $product, AuditLogger $audit, ContentCache $cache): RedirectResponse
    {
        $this->allow($product);
        abort_if($product->archived_at !== null, 409);
        $data = $request->validate(['size_chart_id' => ['nullable', 'integer', Rule::exists('size_charts', 'id')], 'maker_id' => ['nullable', 'integer', Rule::exists('shop_makers', 'id')], 'responsible_id' => ['nullable', 'integer', Rule::exists('shop_makers', 'id')],
            'fibres' => ['nullable', 'array', 'max:30'], 'care' => ['nullable', 'array:'.implode(',', array_keys(Care::CHOICES))],
            ...collect(Care::CHOICES)->mapWithKeys(fn (array $c, string $what) => ['care.'.$what => ['nullable', Rule::in(array_map(strval(...), array_keys($c[1])))]])->all(),
            'identifier' => ['nullable', 'string', 'max:120'], 'warnings' => ['nullable', 'string', 'max:3000'], 'warnings_de' => ['nullable', 'string', 'max:3000'],
            'send' => ['required', Rule::in(['all', 'only', 'not'])], 'countries' => ['nullable', 'string', 'max:4000']]);
        $answers = isset($data['responsible_id']) ? ShopMaker::query()->findOrFail($data['responsible_id']) : null;
        if ($answers !== null && ! $answers->isInEu()) {
            throw ValidationException::withMessages(['responsible_id' => $answers->name.' is not in the European Union. This must be a company or person there.']);
        }
        if ($request->boolean('no_warnings') && (($data['warnings'] ?? null) !== null || ($data['warnings_de'] ?? null) !== null)) {
            throw ValidationException::withMessages(['no_warnings' => 'You wrote safety information, so take the tick away.']);
        }
        $countries = $data['send'] === 'all' ? [] : Markets::read((string) ($data['countries'] ?? ''));
        if ($data['send'] !== 'all' && $countries === []) {
            throw ValidationException::withMessages(['countries' => 'Name the countries, or choose “Everywhere the shop delivers”.']);
        }
        $plain = fn (string $key) => isset($data[$key]) ? trim(str_replace("\r\n", "\n", $data[$key])) : null;
        ProductLabel::query()->updateOrCreate(['product_id' => $product->id], ['size_chart_id' => $data['size_chart_id'] ?? null, 'maker_id' => $data['maker_id'] ?? null, 'responsible_id' => $data['responsible_id'] ?? null,
            'fibres' => Fibres::read($data['fibres'] ?? []), 'animal_parts' => $request->boolean('animal_parts'), 'care' => array_filter($data['care'] ?? [], fn (?string $one) => $one !== null) ?: null,
            'identifier' => $data['identifier'] ?? null, 'warnings' => $plain('warnings'), 'warnings_de' => $plain('warnings_de'), 'no_warnings' => $request->boolean('no_warnings'), 'show_reduced' => $request->boolean('show_reduced'),
            'countries' => $countries === [] ? null : ['only' => $data['send'] === 'only', 'countries' => $countries]]);
        $audit->record('shop.product_label', $product, ['name' => $product->name]);
        $cache->bump();

        return redirect()->route('admin.shop.label', $product)->with('message', 'Saved. Buyers read it on the page of the product.');
    }

    private function allow(Product $product): void
    {
        Gate::authorize('shop.manage');
        abort_unless(ProductLabel::ready() && $product->isPosted(), 404);
    }
}
