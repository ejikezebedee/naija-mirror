<?php

namespace App\Http\Controllers\Public;

use App\Models\CustomerAddress;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Comments\CommentGuard;
use App\Services\Membership\PaystackGateway;
use App\Services\Shop\Customers;
use App\Services\Shop\ShopCheckout;
use App\Services\Studio\Studio;
use App\Support\Cart;
use App\Support\Members;
use App\Support\Shop;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** The cart, the checkout, and the buyer's order with its downloads. */
final class CartController
{
    public function __construct(private readonly ShopCheckout $shop, private readonly Customers $customers) {}

    public function show(Request $request): Response
    {
        abort_unless(Shop::enabled(), 404);
        $cart = new Cart($request->session());
        $lines = $cart->lines();
        $products = $lines->pluck('product');
        $posts = $products->contains(fn (Product $p) => $p->isPosted());

        return $this->page('shop.cart', ['lines' => $lines, 'changed' => $cart->hasChanged(), 'currencies' => Shop::currencies($products), 'posts' => $posts, 'countries' => $posts ? Shop::countries() : [],
            'signedIn' => is_string($reader = $request->session()->get('reader_hash')) && Customers::ready(),
            'usual' => $posts && is_string($reader) ? ($this->customers->addresses($reader)->first()->address ?? []) : []]);
    }

    public function add(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $data = $request->validate(['product' => ['required', 'integer'], 'option' => ['nullable', 'string', 'max:40'], 'artwork' => ['nullable', 'string', 'max:40'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:'.Cart::MAX_QUANTITY]]);
        $product = Product::query()->onSale()->find($data['product']);
        $artwork = null;
        if ($product !== null && isset($data['artwork'])) {
            $artwork = Studio::approved($request->session(), $data['artwork']);
            if ($artwork === null || ! $artwork->fits($product)) {
                throw ValidationException::withMessages(['artwork' => 'Open your design and approve it again.']);
            }
            $product = $product->withDesign(count($artwork->sides()));
        }
        if ($product === null || $product->state() !== Product::ON_SITE) {
            throw ValidationException::withMessages(['product' => 'This cannot be bought now.']);
        }
        $option = $data['option'] ?? null;
        if (! $product->hasOption($option)) {
            throw ValidationException::withMessages(['option' => 'Choose a size.']);
        }
        $cart = new Cart($request->session());
        $before = $cart->count($product, $option, $artwork);
        $taken = $cart->taken($product, $option);
        $most = $product->most($option, $cart->heldOrder());
        $more = (int) ($data['quantity'] ?? 1);
        if ($taken + $more > $most && ($product->isPosted() || $before === 0)) {
            throw ValidationException::withMessages(['quantity' => $most === 0 ? ($product->leftOf($option) === 0 ? 'This size is sold out.' : 'Someone is paying for the last one now. Try again in half an hour.') : "You can take {$most} at most.".($taken > 0 ? " You have {$taken} in your cart." : '')]);
        }
        if ($before === 0 && $cart->isFull()) {
            throw ValidationException::withMessages(['product' => 'Your cart is full. Pay for these first.']);
        }
        $cart->put($product, $option, min($before + $more, $most), $artwork);

        return redirect()->route('shop.cart')->with('added', $product->name);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $data = $request->validate(['quantity' => ['nullable', 'array', 'max:'.Cart::MAX_LINES], 'quantity.*' => ['required', 'integer', 'min:0', 'max:'.Cart::MAX_QUANTITY], 'remove' => ['nullable', 'string', 'max:40']]);
        $quantities = array_map('intval', $data['quantity'] ?? []);
        if (isset($data['remove'])) {
            $quantities[$data['remove']] = 0;
        }
        (new Cart($request->session()))->change($quantities);

        return redirect()->route('shop.cart');
    }

    public function checkout(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $cart = new Cart($request->session());
        $lines = $cart->lines();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['cart' => 'Your cart is empty.']);
        }
        $products = $lines->pluck('product');
        $posts = $products->contains(fn (Product $p) => $p->isPosted());
        $data = $request->validate([
            'currency' => ['required', 'string', Rule::in(Shop::currencies($products))],
            'email' => ['required', 'string', 'max:255', 'email:rfc,filter'],
        ] + ($posts ? Customers::rules() : []), ['country.in' => 'We do not deliver to this country.'], Customers::NAMES + ['email' => 'email address']);
        $delivery = $posts ? Customers::clean($data) : null;
        $zone = $delivery === null ? null : Shop::zone($delivery['country']);
        $currency = Shop::chargeCurrency($data['currency'], $products, $zone);
        if ($currency === null) {
            throw ValidationException::withMessages(['country' => 'We do not deliver there in this currency. Choose another currency.']);
        }
        // Without a payment nothing stops someone sending receipts to a stranger's address, so those are counted.
        $free = $products->every(fn (Product $p) => (int) $p->priceIn($currency) === 0) && ($zone === null || (int) Shop::deliveryFee($zone, $currency) === 0);
        if ($free && ! RateLimiter::attempt('shop-free:'.app(CommentGuard::class)->emailHash($data['email']), 5, fn () => true, 3600)) {
            throw ValidationException::withMessages(['email' => 'Too many orders for this address. Try again in an hour.']);
        }
        $order = $this->shop->order($lines, $data['currency'], $data['email'], $delivery, $cart->visitor(), $cart->heldOrder());
        $reader = $request->session()->get('reader_hash');
        if ($delivery !== null && is_string($reader) && $request->boolean('keep_address') && Customers::ready()) {
            // The order is made already; an address that could not be kept must not stop it.
            $kept = rescue(fn () => $this->customers->keep($reader, $delivery), false);
            if (! $kept) {
                $request->session()->flash('address', 'Your account keeps '.CustomerAddress::MOST.' addresses at most, so this one was not kept. Your order has it.');
            }
        }
        // The cart is emptied when the payment page opens, so nothing is lost if it does not.
        if ($order->isPaid()) {
            $cart->clear();
        } else {
            $request->session()->put('shop.cart_order', $order->uuid);
        }

        return redirect()->route('shop.order', $order->uuid);
    }

    public function order(ShopOrder $order): Response
    {
        return $this->page('shop.order', ['order' => $order->load(Tables::ready('designs') ? ['items.product', 'items.artwork'] : ['items.product']), 'payUrl' => $this->shop->payUrl($order)]);
    }

    /** The customer's own design in this order, as they approved it. */
    public function design(ShopOrder $order, ShopOrderItem $item, string $side): BinaryFileResponse
    {
        $artwork = $item->order_id === $order->id ? $item->artwork : null;
        abort_unless($artwork !== null && in_array($side, $artwork->sides(), true) && Storage::disk('local')->exists($artwork->picturePath($side)), 404);

        return response()->file(Storage::disk('local')->path($artwork->picturePath($side)), ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** On to Paystack's own page. A redirect of a link, so no form of ours posts to another site. */
    public function pay(Request $request, ShopOrder $order, PaystackGateway $paystack): RedirectResponse
    {
        abort_unless(Shop::enabled() && $order->provider === PaystackGateway::KEY && $paystack->isActive(), 404);
        $back = redirect()->route('shop.order', $order->uuid);
        if (! $order->canBePaid()) {
            return $back;
        }
        // A browser that opens links ahead of the reader must not take pieces from others.
        abort_if(str_contains((string) $request->header('Sec-Purpose', (string) $request->header('Purpose')), 'prefetch'), 503);
        $cart = new Cart($request->session());
        try {
            $problem = $this->shop->hold($order, $cart->heldOrder() === $order->id ? null : $cart->heldOrder(), $this->mayKeep($request, $order));
            if ($problem !== null) {
                return $back->with('payment', $problem);
            }
            $cart->hold($order);
            $page = $this->shop->checkout($order);
            if ($request->session()->get('shop.cart_order') === $order->uuid) {
                $cart->clear();
                $request->session()->forget('shop.cart_order');
            }

            return redirect()->away($page);
        } catch (Throwable $e) {
            report($e);

            return $back->with('payment', 'The payment page did not open. Nothing was charged. Please try again. If it still does not open, go back to your cart and order again.');
        }
    }

    /** Nobody can keep the shop empty without paying. Many people share one connection, so past the limit nobody is refused. */
    private function mayKeep(Request $request, ShopOrder $order): bool
    {
        $keys = ['shop-hold:'.hash('sha256', (string) $request->ip()), 'shop-hold:'.$order->email_hash];
        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, ShopCheckout::HOLDS_PER_VISITOR)) {
                return false;
            }
        }
        foreach ($keys as $key) {
            RateLimiter::hit($key, ShopCheckout::HOLD_HOURS * 3600);
        }

        return true;
    }

    /** Back from Paystack. The address proves nothing: Paystack is asked. */
    public function paid(ShopOrder $order, PaystackGateway $paystack): RedirectResponse
    {
        abort_unless($order->provider === PaystackGateway::KEY && $paystack->isActive(), 404);
        try {
            $paid = $this->shop->confirm($order);
        } catch (Throwable $e) {
            report($e);
            $paid = false;
        }
        $to = redirect()->route('shop.order', $order->uuid);

        return $paid ? $to : $to->with('payment', 'Your payment is not confirmed yet. If you paid, do not pay again: we keep checking, and email you as soon as it is confirmed.');
    }

    /** The buyer's file: only from a paid order, never from a public address. */
    public function download(ShopOrder $order, ShopOrderItem $item): BinaryFileResponse
    {
        $product = $item->order_id === $order->id && $order->isPaid() ? $item->product : null;
        abort_if($product?->file_path === null || ! Storage::disk('local')->exists($product->file_path), 404);

        return response()->download(Storage::disk('local')->path($product->file_path), $product->file_name, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The pretend checkout: local and testing only. */
    public function practice(ShopOrder $order): Response
    {
        abort_unless(Members::isPractice() && $order->provider === 'practice', 404);

        return $this->page('shop.practice', ['order' => $order]);
    }

    public function practicePay(ShopOrder $order): RedirectResponse
    {
        abort_unless(Members::isPractice() && $order->provider === 'practice', 404);
        $this->shop->markPaid($order, 'practice-'.$order->uuid);
        (new Cart(session()->driver()))->clear();

        return redirect()->route('shop.order', $order->uuid);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store');
    }
}
