<?php

namespace App\Http\Controllers\Public;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Services\Shop\ShopFinder;
use App\Services\Shop\ShopFront;
use App\Support\Money;
use App\Support\Rooms;
use App\Support\Shop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The shop: digital products, T-shirts and songs. Buying goes through CartController, or another site (Product::$buy_url). */
class ShopController
{
    public function index(Request $request, ShopFront $front): View
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $products = Product::query()->onSale()->with('media')->get();
        $finder = new ShopFinder($products, $request->query(), $currencies = $this->currencies($products));

        return view('shop.index', [
            'products' => $finder->found,
            'finder' => $finder,
            'front' => $finder->isNarrowed() ? null : $front->rows($products),
            'asked' => $finder->asked,
            'types' => $products->pluck('type')->unique()->sortBy(fn (ProductType $t) => array_search($t, ProductType::cases(), true))->values(),
            'type' => ProductType::tryFrom($finder->asked['type'] ?? ''),
            'any' => $products->isNotEmpty(),
            'collections' => Product::hasCatalogue() ? ProductCollection::query()->whereKey($products->pluck('collection_id')->filter()->unique()->all())->orderBy('name')->get() : collect(),
            'others' => $finder->found->isEmpty() ? $products->take(4) : $products->take(0),
            'currencies' => $currencies,
        ]);
    }

    public function show(string $slug): View
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $product = Product::query()->onSale()->with('media')->where('slug', $slug)->firstOrFail();

        return view('shop.product', [
            'product' => $product,
            'pictures' => $product->gallery(),
            'currencies' => $currencies = $this->currencies([$product]),
            'deliveryCurrencies' => $currencies ?: array_slice(Shop::currencies([$product]), 0, 1),
            // Its own collection first, then its own kind, then the shop's own order.
            'others' => Product::query()->onSale()->with('media')->whereKeyNot($product->id)->get()
                ->sortBy(fn (Product $p) => $product->collection_id !== null && $p->collection_id === $product->collection_id ? 0 : ($p->type === $product->type ? 1 : 2))->take(4)->values(),
        ]);
    }

    public function collection(string $slug): View
    {
        abort_unless(Rooms::shopEnabled() && Product::hasCatalogue(), 404);
        $collection = ProductCollection::query()->where('slug', $slug)->firstOrFail();
        $products = Product::query()->onSale()->with('media')->where('collection_id', $collection->id)->get();
        abort_if($products->isEmpty(), 404);

        return view('shop.collection', ['collection' => $collection, 'products' => $products, 'currencies' => $this->currencies($products)]);
    }

    /** The part of a song everyone may hear. The song itself is only in CartController::download. */
    public function listen(string $slug): BinaryFileResponse
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $path = Product::query()->onSale()->where('slug', $slug)->first()?->sample_path;
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => str_ends_with($path, '.m4a') ? 'audio/mp4' : 'audio/mpeg', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    /**
     * The currencies the owner priced any of these in, dollars first.
     *
     * @param  iterable<Product>  $products
     * @return list<string>
     */
    private function currencies(iterable $products): array
    {
        return array_values(array_filter(array_keys(Money::WORLD), fn (string $c) => collect($products)->contains(fn (Product $p) => ! $p->isFree() && $p->priceIn($c) !== null)));
    }
}
