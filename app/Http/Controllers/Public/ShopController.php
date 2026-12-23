<?php

namespace App\Http\Controllers\Public;

use App\Enums\ProductType;
use App\Models\Product;
use App\Support\Rooms;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The shop: digital products, T-shirts and songs. Buying happens on the seller's checkout page (Product::$buy_url). */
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
        ]);
    }

    public function show(string $slug): View
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $product = Product::query()->onSale()->with('media')->where('slug', $slug)->firstOrFail();

        return view('shop.product', [
            'product' => $product,
            'others' => Product::query()->onSale()->with('media')->whereKeyNot($product->id)->limit(4)->get(),
        ]);
    }
}
