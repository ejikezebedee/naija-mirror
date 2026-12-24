<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Shop\ShopFront;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** "Front of the shop" on the Shop screen: the banner and the featured products. */
class ShopFrontController
{
    public function __invoke(Request $request, AuditLogger $audit): RedirectResponse
    {
        Gate::authorize('shop.manage');
        $data = $request->validate([
            'featured' => ['nullable', 'array', 'max:12'],
            'featured.*' => ['integer', Rule::exists('products', 'id')],
            'banner' => ['nullable', 'array:title,text,to,from,until'],
            'banner.title' => ['nullable', 'required_with:banner.text,banner.to,banner.from,banner.until', 'string', 'max:80'],
            'banner.text' => ['nullable', 'string', 'max:200'],
            'banner.to' => ['nullable', 'string', Rule::in(array_keys(self::places()))],
            'banner.from' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'banner.until' => ['nullable', 'date_format:Y-m-d\TH:i', ...($request->filled('banner.from') ? ['after:banner.from'] : [])],
        ], ['banner.title.required_with' => 'Give the banner a title, or empty its other boxes too.', 'banner.until.after' => 'The banner must end after it starts.'],
            ['banner.title' => 'banner title', 'banner.text' => 'banner text', 'banner.to' => 'place the banner leads to', 'banner.from' => 'first day', 'banner.until' => 'last day']);
        $banner = array_filter($data['banner'] ?? [], fn (mixed $v) => $v !== null && $v !== '');
        $chosen = ['featured' => array_values(array_unique(array_map('intval', $data['featured'] ?? []))), 'banner' => $banner === [] ? null : $banner];
        Setting::put(ShopFront::KEY, $chosen, $request->user()->id);
        $audit->record('shop.front_changed', null, $chosen);

        return redirect()->route('admin.shop')->with('message', 'Saved. The front of the shop has changed.');
    }

    /** @return array<string, string> where a banner can lead: only to the shop's own pages */
    public static function places(): array
    {
        $catalogue = Product::hasCatalogue();

        return ($catalogue ? ProductCollection::query()->orderBy('name')->get()->mapWithKeys(fn (ProductCollection $c) => ['collection:'.$c->id => 'Collection: '.$c->name])->all() : [])
            + Product::query()->when($catalogue, fn ($q) => $q->whereNull('archived_at'))->orderBy('name')->get(['id', 'name'])->mapWithKeys(fn (Product $p) => ['product:'.$p->id => $p->name])->all();
    }
}
