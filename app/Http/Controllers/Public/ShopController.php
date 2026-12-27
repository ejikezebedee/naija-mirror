<?php

namespace App\Http\Controllers\Public;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\ProductQuestion;
use App\Models\ProductRecall;
use App\Models\ProductReview;
use App\Models\ShopWish;
use App\Services\Analytics\BotDetector;
use App\Services\ContentCache;
use App\Services\Shop\BackInStock;
use App\Services\Shop\Catalogue;
use App\Services\Shop\Contents;
use App\Services\Shop\Customers;
use App\Services\Shop\Offers;
use App\Services\Shop\ProductListing;
use App\Services\Shop\SearchWords;
use App\Services\Shop\ShopFigures;
use App\Services\Shop\ShopFinder;
use App\Services\Shop\ShopFront;
use App\Support\ListingPaginator;
use App\Support\LookedAt;
use App\Support\Money;
use App\Support\Rooms;
use App\Support\Shop;
use App\Support\ShopSwitch;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The shop: digital products, T-shirts and songs. Buying goes through CartController, or another site (Product::$buy_url). */
class ShopController
{
    /** Products on the page that compares them. */
    public const COMPARED = 4;

    /** Products on one page of the list. */
    public const PER_PAGE = 24;

    public function index(Request $request): View
    {
        abort_unless(Rooms::shopEnabled(), 404);
        [$front, $contents] = [app(ShopFront::class), app(Contents::class)];
        $products = Product::query()->onSale()->with('media')->get();
        $finder = new ShopFinder($products, $request->query(), $currencies = $this->currencies($products));
        $others = $finder->found->isEmpty() ? $products->take(4) : $products->take(0);
        // Featured products stand above the first page, so they are not repeated in the list.
        $list = ListingPaginator::of($request, $others->isNotEmpty() ? $others : ($finder->isNarrowed() ? $finder->found : $finder->found->whereNotIn('id', ShopFront::chosen()['featured'])), self::PER_PAGE, route('shop'), $finder->asked);
        // What the shop tells at the top and at the end stands on the first page only.
        $first = $list->currentPage() === 1;
        $whole = $first && ! $finder->isNarrowed();
        if ($first && isset($finder->asked['q']) && ! app(BotDetector::class)->isBot($request->userAgent())) {
            SearchWords::count($request, $finder->asked['q'], $finder);
        }

        return view('shop.index', [
            'products' => $finder->found,
            'finder' => $finder,
            'list' => $list, 'first' => $first,
            'front' => $whole ? $front->rows($products) : null,
            'asked' => $finder->asked, 'stars' => $finder->stars, 'onOffer' => $finder->offers,
            'offers' => $whole ? Offers::running() : collect(),
            'said' => ! $whole || ! ShopSwitch::Discover->isOn() || ! ProductReview::open() ? collect()
                : ProductReview::query()->with('product')->where('status', ProductReview::APPROVED)->whereIn('product_id', $products->pluck('id')->all())->latest('id')->limit(3)->get(),
            'blocks' => $whole ? $contents->blocks('front') : collect(),
            'pages' => $contents->listed(),
            'types' => $products->pluck('type')->unique()->sortBy(fn (ProductType $t) => array_search($t, ProductType::cases(), true))->values(),
            'type' => ProductType::tryFrom($finder->asked['type'] ?? ''),
            'any' => $products->isNotEmpty(),
            'collections' => Product::hasCatalogue() ? ProductCollection::query()->whereKey($products->pluck('collection_id')->filter()->unique()->all())->orderBy('name')->get() : collect(),
            'others' => $others,
            'currencies' => $currencies,
            'questions' => $whole ? ProductQuestion::about(null) : collect(),
        ]);
    }

    public function show(Request $request, string $slug): View
    {
        abort_unless(Rooms::shopEnabled(), 404);

        return $this->page($request, Product::query()->onSale()->with('media')->where('slug', $slug)->firstOrFail());
    }

    /** The page of a product. The office shows it before the product is in the shop (Admin\ShopCatalogueController::preview). */
    public function page(Request $request, Product $product): View
    {
        $reader = $request->session()->get('reader_hash');
        $reader = is_string($reader) && Customers::ready() ? $reader : null;
        $mine = $reader !== null && ProductReview::open() ? ProductReview::query()->where('product_id', $product->id)->where('email_hash', $reader)->first() : null;

        $rest = Product::query()->onSale()->with('media')->whereKeyNot($product->id)->get();
        $together = ShopSwitch::Discover->isOn() && Shop::enabled() ? collect(app(ShopFigures::class)->boughtWith($product->id))->map(fn (int $id) => $rest->firstWhere('id', $id))->filter()->take(4)->values() : $rest->take(0);

        $pictures = $product->gallery();

        return view('shop.product', [
            'reviews' => ProductReview::about($product), 'mine' => $mine, 'mayReview' => $reader !== null && ProductReview::open() && ProductReview::proof($product, $reader) !== null,
            'questions' => ProductQuestion::about($product), 'recalls' => ProductRecall::current($product->id),
            // Null: not signed in. The wish list needs an account.
            'wishes' => ShopWish::open() && Customers::ready(), 'wished' => $reader === null || ! ShopWish::open() ? null : ShopWish::query()->where('email_hash', $reader)->where('product_id', $product->id)->exists(),
            'offers' => Offers::of([$product])[$product->id] ?? [],
            'gone' => BackInStock::isOpen() ? BackInStock::soldOut($product) : [],
            'product' => $product, 'shareImage' => ProductListing::shareImage($product, $pictures),
            'pictures' => $pictures,
            'currencies' => $currencies = $this->currencies([$product]),
            'deliveryCurrencies' => $currencies ?: array_slice(Shop::currencies([$product]), 0, 1),
            'together' => $together,
            'others' => Catalogue::goesWith($product, $rest->whereNotIn('id', $together->pluck('id'))),
        ]);
    }

    /** Products that are not safe, and what to do. Open also while there are none, so an old link never breaks. */
    public function recalls(): View
    {
        abort_unless(ProductRecall::isOpen(), 404);

        return view('shop.recalls', ['recalls' => ProductRecall::current()]);
    }

    /** What this browser looked at, and products like it: a piece of a page, because the product's own page is the same for everybody. */
    public function seen(Request $request): Response
    {
        abort_unless(Rooms::shopEnabled() && ShopSwitch::Looked->isOn(), 404);
        $seen = (new LookedAt($request->session()))->products(most: 9);
        $now = $seen->firstWhere('slug', (string) $request->query('not'));
        $looked = $seen->where('id', '!=', $now?->id)->take(4)->values();
        // The more it has in common with what was looked at, the further in front. Nothing in common: not shown.
        $like = $seen->count() < 2 ? collect() : Product::query()->onSale()->with('media')->whereKeyNot($seen->pluck('id')->all())->get()
            ->map(fn (Product $p) => ['product' => $p, 'points' => $seen->sum(fn (Product $s) => ($p->collection_id !== null && $p->collection_id === $s->collection_id ? 3 : 0) + ($p->colour !== null && $p->colour === $s->colour ? 2 : 0) + ($p->type === $s->type ? 1 : 0))])
            ->where('points', '>', 0)->sortByDesc('points')->take(4)->pluck('product')->values();

        return response()->view('shop.seen', ['looked' => $looked, 'like' => $like, 'currencies' => $this->currencies($looked->concat($like))])->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store, private');
    }

    /** Products side by side. The address holds the choice, so it can be shared and nothing is stored. */
    public function compare(Request $request): Response
    {
        abort_unless(Rooms::shopEnabled() && ShopSwitch::Discover->isOn(), 404);
        $asked = array_slice(array_values(array_unique(array_filter((array) $request->query('p'), is_string(...)))), 0, self::COMPARED);
        $all = Product::query()->onSale()->with('media')->get();
        $chosen = collect($asked)->map(fn (string $slug) => $all->firstWhere('slug', $slug))->filter()->values();

        return response()->view('shop.compare', ['chosen' => $chosen, 'more' => $chosen->count() < self::COMPARED ? $all->whereNotIn('id', $chosen->pluck('id'))->sortBy('name')->values() : collect(),
            'stars' => ProductReview::averages(), 'currencies' => $this->currencies($chosen)]);
    }

    /** What the search of the shop shows while somebody types: a piece of a page for shop.js. Without words, what many people ask. */
    public function suggest(Request $request): Response
    {
        abort_unless(Rooms::shopEnabled() && ShopSwitch::Suggest->isOn(), 404);
        $products = Product::query()->onSale()->with('media')->get();
        $finder = new ShopFinder($products, ['q' => $request->query('q')], $currencies = $this->currencies($products));
        $words = $finder->asked['q'] ?? '';
        $start = SearchWords::plain($words);

        return response()->view('shop.suggest', [
            'words' => $words, 'found' => $words === '' ? collect() : $finder->found, 'currencies' => $currencies,
            // The owner's own suggestions, as long as they find something.
            'first' => $words !== '' ? [] : array_filter(SearchWords::first(), fn (string $q) => (new ShopFinder($products, ['q' => $q], []))->found->isNotEmpty()),
            'collections' => $start === '' ? collect() : ProductCollection::query()->whereIn('slug', array_keys($finder->choices['collection']))->get()->filter(fn (ProductCollection $c) => str_contains(SearchWords::plain($c->name), $start))->take(3),
        ])->header('X-Robots-Tag', 'noindex');
    }

    /** The quick look at one product: a piece of a page, which shop.js shows in a dialog. */
    public function quick(string $slug): Response
    {
        abort_unless(Shop::enabled() && ShopSwitch::Quick->isOn(), 404);
        $product = Product::query()->onSale()->with('media')->where('slug', $slug)->firstOrFail();

        return response()->view('shop.quick', ['product' => $product, 'currencies' => $this->currencies([$product])])->header('X-Robots-Tag', 'noindex');
    }

    /** For Google Merchant Center, once the owner has an account there. */
    public function feed(ContentCache $cache): Response
    {
        abort_unless(Rooms::shopEnabled() && ShopSwitch::Feed->isOn() && config('site.indexable'), 404);

        return response()->view('shop.feed', ['lines' => $cache->remember('shop-feed', ProductListing::lines(...), 300, 3600)], 200, ['Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=300']);
    }

    public function collection(string $slug): View
    {
        abort_unless(Rooms::shopEnabled() && Product::hasCatalogue(), 404);
        $collection = ProductCollection::query()->where('slug', $slug)->firstOrFail();
        abort_unless(Product::query()->onSale()->where('collection_id', $collection->id)->exists(), 404);

        return $this->collectionPage($collection);
    }

    /** Also for the office, before the collection has a product on show (Admin\ShopContentController::preview). */
    public function collectionPage(ProductCollection $collection): View
    {
        $products = Product::query()->onSale()->with('media')->where('collection_id', $collection->id)->get();
        $blocks = app(Contents::class)->blocks('collection-'.$collection->id);

        return view('shop.collection', ['collection' => $collection, 'products' => $products, 'blocks' => $blocks, 'currencies' => $this->currencies($products->concat($blocks->pluck('found')->filter()->flatten(1)))]);
    }

    /** A page the office wrote (App\Services\Shop\Contents). */
    public function content(string $slug, Contents $contents): View
    {
        abort_unless(Rooms::shopEnabled(), 404);
        $content = $contents->live('page-'.$slug);
        abort_if($content === [], 404);

        return $this->contentPage($slug, $content);
    }

    /** @param  array<string, mixed>  $content */
    public function contentPage(string $slug, array $content): View
    {
        $blocks = app(Contents::class)->blocks('page-'.$slug);

        return view('shop.page', ['title' => (string) ($content['title'] ?? ''), 'summary' => $content['summary'] ?? null, 'url' => route('shop.page', $slug), 'blocks' => $blocks, 'currencies' => $this->currencies($blocks->pluck('found')->filter()->flatten(1))]);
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
