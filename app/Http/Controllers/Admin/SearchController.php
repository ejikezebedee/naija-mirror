<?php

namespace App\Http\Controllers\Admin;

use App\Models\Article;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Support\Tables;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** One box for orders, products and stories. Each list is there only for people who may open what it shows. */
class SearchController
{
    private const MOST = 10;

    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $q = is_string($q = $request->input('q')) ? mb_substr(trim($q), 0, 200) : '';
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($q)).'%';
        $has = fn (string $column) => fn ($query) => $query->whereRaw("LOWER($column) LIKE ? ESCAPE '!'", [$like]);
        $orders = $products = $articles = collect();
        if ($q !== '') {
            if ($user->canAccess('shop.orders') && Tables::ready('shop_orders')) {
                $orders = ShopOrder::query()->found($q, $user->canAccess('shop.customers'))->with('items')->latest('id')->limit(self::MOST)->get();
            }
            if ($user->canAccess('shop.manage')) {
                $products = Product::query()->where($has('name'))->orWhere($has('sku'))->orderBy('name')->limit(self::MOST)->get();
            }
            if ($user->canAccess('articles.library') || $user->canAccess('articles.create')) {
                $articles = Article::query()->where($has('title'))->when(! $user->canAccess('articles.library'), fn ($a) => $a->where('user_id', $user->id))->latest('id')->limit(self::MOST)->get(['id', 'title', 'status']);
            }
        }

        return view('admin.search', ['q' => $q, 'orders' => $orders, 'products' => $products, 'articles' => $articles]);
    }
}
