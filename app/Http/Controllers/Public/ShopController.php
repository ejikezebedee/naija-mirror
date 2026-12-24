<?php

namespace App\Http\Controllers\Public;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductCollection;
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
    public function index(Request $request): View
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $asked = $request->query('type');
        $type = is_string($asked) ? ProductType::tryFrom($asked) : null;
        $products = Product::query()->onSale()->with('media')->get();

        return view('shop.index', [
            'products' => $type === null ? $products : $products->where('type', $type)->values(),
            'types' => $products->pluck('type')->unique()->sortBy(fn (ProductType $t) => array_search($t, ProductType::cases(), true))->values(),
            'type' => $type,
            'any' => $products->isNotEmpty(),
            'collections' => Product::hasCatalogue() ? ProductCollection::query()->whereKey($products->pluck('collection_id')->filter()->unique()->all())->orderBy('name')->get() : collect(),
            'currencies' => $this->currencies($products),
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
            'others' => Product::query()->onSale()->with('media')->whereKeyNot($product->id)->limit(4)->get(),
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
