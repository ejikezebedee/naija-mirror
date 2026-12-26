<?php

namespace App\Http\Controllers\Admin;

use App\Models\ProductLabel;
use App\Models\ShopMaker;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Support\Shop;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** The companies that make the products, or answer for their safety in the European Union. */
final class ShopMakerController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function index(): View
    {
        $this->allow();

        return view('admin.shop.makers', ['makers' => ShopMaker::query()->orderBy('name')->get(), 'countries' => Shop::allCountries()]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, new ShopMaker);
    }

    public function update(Request $request, ShopMaker $maker): RedirectResponse
    {
        return $this->save($request, $maker);
    }

    public function destroy(ShopMaker $maker): RedirectResponse
    {
        $this->allow();
        // Buyers read it beside these products, so it cannot just vanish.
        if (ProductLabel::query()->where('maker_id', $maker->id)->orWhere('responsible_id', $maker->id)->exists()) {
            return redirect()->route('admin.shop.makers')->withErrors(['maker' => $maker->name.' stands on a product. Choose another company there first.']);
        }
        $this->audit->record('shop.maker_deleted', $maker, ['name' => $maker->name]);
        $maker->delete();

        return redirect()->route('admin.shop.makers')->with('message', 'Deleted.');
    }

    private function save(Request $request, ShopMaker $maker): RedirectResponse
    {
        $this->allow();
        $data = $request->validate(['name' => ['required', 'string', 'max:160', 'not_regex:/[\x00-\x1F\x7F]/'], 'address' => ['required', 'string', 'max:400'], 'country' => ['required', Rule::in(array_keys(Shop::allCountries()))],
            'contact' => ['required', 'string', 'max:200', function (string $at, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_EMAIL) === false && (filter_var($value, FILTER_VALIDATE_URL) === false || ! str_starts_with((string) $value, 'https://'))) {
                    $fail('Write an email address, or a web page that starts with https://');
                }
            }]], ['name.*' => 'Write the name of the company.', 'address.*' => 'Write the postal address.', 'country.*' => 'Choose the country.', 'contact.required' => 'Write an email address or web page where buyers reach them.']);
        $maker->fill(['address' => trim(str_replace("\r\n", "\n", $data['address']))] + $data)->save();
        $this->audit->record('shop.maker', $maker, ['name' => $maker->name]);
        $this->cache->bump();

        return redirect()->route('admin.shop.makers')->with('message', 'Saved.');
    }

    private function allow(): void
    {
        Gate::authorize('shop.manage');
        abort_unless(ProductLabel::ready(), 404);
    }
}
