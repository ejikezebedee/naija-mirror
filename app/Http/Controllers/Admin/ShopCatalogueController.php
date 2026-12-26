<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Public\ShopController;
use App\Models\Product;
use App\Services\Shop\Catalogue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** What is missing in the products, and a look at a product before buyers see it. */
class ShopCatalogueController
{
    public function gaps(Catalogue $catalogue): View
    {
        Gate::authorize('shop.manage');
        abort_unless(Catalogue::open(), 404);

        return view('admin.shop.gaps', ['products' => $catalogue->gaps(), 'any' => Product::query()->whereNull('archived_at')->exists()]);
    }

    /** The page buyers will see, also while the product is hidden. */
    public function preview(Request $request, Product $product, ShopController $shop): Response
    {
        Gate::authorize('shop.manage');

        return response($shop->page($request, $product->load('media'))->with('preview', true))
            ->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, no-store');
    }
}
