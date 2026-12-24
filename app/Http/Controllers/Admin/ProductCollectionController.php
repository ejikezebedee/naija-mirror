<?php

namespace App\Http\Controllers\Admin;

use App\Models\Product;
use App\Models\ProductChange;
use App\Models\ProductCollection;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Collections of products, on the Shop screen. */
class ProductCollectionController
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, new ProductCollection);
    }

    public function update(Request $request, ProductCollection $collection): RedirectResponse
    {
        return $this->save($request, $collection);
    }

    /** The products stay; they only lose the collection. */
    public function destroy(ProductCollection $collection): RedirectResponse
    {
        Gate::authorize('shop.manage');
        DB::transaction(function () use ($collection): void {
            foreach (Product::query()->where('collection_id', $collection->id)->orderBy('id')->lockForUpdate()->get() as $before) {
                $after = clone $before;
                $after->update(['collection_id' => null]);
                ProductChange::remember($before, $after, auth()->user());
            }
            $collection->delete();
            $this->audit->record('shop.collection_deleted', $collection, ['name' => $collection->name]);
        });
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', 'Collection deleted. Its products are still in the shop.');
    }

    private function save(Request $request, ProductCollection $collection): RedirectResponse
    {
        Gate::authorize('shop.manage');
        abort_unless(Product::hasCatalogue(), 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'slogan' => ['nullable', 'string', 'max:200']]);
        if (! $collection->exists) {
            $collection->slug = ProductCollection::freeSlug($data['name']);
        }
        $collection->fill(['name' => trim($data['name']), 'slogan' => $data['slogan'] ?? null])->save();
        $this->audit->record('shop.collection_saved', $collection, ['name' => $collection->name]);
        $this->cache->bump();

        return redirect()->route('admin.shop')->with('message', 'Collection saved. Choose it on the page of each product that belongs to it.');
    }
}
