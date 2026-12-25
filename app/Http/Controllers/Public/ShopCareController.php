<?php

namespace App\Http\Controllers\Public;

use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ShopWish;
use App\Services\ContentCache;
use App\Services\Shop\Customers;
use App\Support\LookedAt;
use App\Support\Rooms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Wish lists and reviews of signed-in customers. Everything belongs to the reader of this session. */
final class ShopCareController
{
    public function __construct(private readonly ContentCache $cache) {}

    public function wish(Request $request): RedirectResponse
    {
        abort_unless(ShopWish::open() && Customers::ready(), 404);
        $data = $request->validate(['product' => ['required', 'integer']]);
        $reader = $this->reader($request);
        $product = $this->shown()->findOrFail($data['product']);
        $mine = ShopWish::query()->where('email_hash', $reader);
        if (! (clone $mine)->where('product_id', $product->id)->exists()) {
            if ($mine->count() >= ShopWish::MOST) {
                throw ValidationException::withMessages(['wish' => 'Your wish list holds '.ShopWish::MOST.' products. Take one off first.']);
            }
            ShopWish::query()->insertOrIgnore(['email_hash' => $reader, 'product_id' => $product->id, 'created_at' => now()]);
        }

        return redirect()->route('shop.product', $product->slug)->with('care', $product->name.' is on your wish list.');
    }

    public function unwish(Request $request, int $product): RedirectResponse
    {
        abort_unless(ShopWish::open() && Customers::ready(), 404);
        ShopWish::query()->where('email_hash', $this->reader($request))->where('product_id', $product)->delete();

        return back(fallback: route('reader'))->with('account', 'It is off your wish list.')->with('care', 'It is off your wish list.');
    }

    public function review(Request $request, string $slug): RedirectResponse
    {
        [$product, $reader] = $this->reviewed($request, $slug);
        $order = ProductReview::proof($product, $reader);
        abort_if($order === null, 403);
        $request->merge(['name' => trim((string) preg_replace('/\s+/u', ' ', $request->string('name')->value()))]);
        $data = $request->validate(['stars' => ['required', 'integer', 'between:1,5'], 'name' => ['required', 'string', 'max:60', 'not_regex:/[\x00-\x1F\x7F@]|https?:/i'], 'text' => ['required', 'string', 'min:10', 'max:2000']],
            ['stars.*' => 'Choose from 1 to 5 stars.', 'name.not_regex' => 'Write a name, not an address.', 'text.min' => 'Write a little more, at least 10 letters.'], ['text' => 'review']);
        ProductReview::query()->updateOrCreate(['product_id' => $product->id, 'email_hash' => $reader],
            ['order_id' => $order->id, 'name' => $data['name'], 'stars' => (int) $data['stars'], 'text' => trim($data['text']), 'status' => ProductReview::WAITING, 'decided_by' => null, 'decided_at' => null]);
        $this->cache->bump();

        return redirect()->to($product->url().'#reviews')->with('care', 'Thank you. We read your review before it appears.');
    }

    public function unreview(Request $request, string $slug): RedirectResponse
    {
        [$product, $reader] = $this->reviewed($request, $slug);
        ProductReview::query()->where('product_id', $product->id)->where('email_hash', $reader)->delete();
        $this->cache->bump();

        return redirect()->to($product->url())->with('care', 'Your review was deleted.');
    }

    public function forgetLooked(Request $request): RedirectResponse
    {
        (new LookedAt($request->session()))->forget();

        return redirect()->route('shop.cart');
    }

    /** @return array{Product, string} */
    private function reviewed(Request $request, string $slug): array
    {
        abort_unless(ProductReview::open() && Customers::ready(), 404);

        return [$this->shown()->where('slug', $slug)->firstOrFail(), $this->reader($request)];
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Product> */
    private function shown(): \Illuminate\Database\Eloquent\Builder
    {
        abort_unless(Rooms::shopEnabled(), 404);

        return Product::query()->onSale();
    }

    private function reader(Request $request): string
    {
        $reader = $request->session()->get('reader_hash');

        return is_string($reader) ? $reader : throw new \Illuminate\Http\Exceptions\HttpResponseException(redirect()->route('reader'));
    }
}
