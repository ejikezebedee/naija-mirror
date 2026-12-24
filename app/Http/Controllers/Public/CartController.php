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
use App\Support\Cart;
use App\Support\Members;
use App\Support\Shop;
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
        $lines = (new Cart($request->session()))->lines();
        $products = $lines->pluck('product');
        $posts = $products->contains(fn (Product $p) => $p->isPosted());

        return $this->page('shop.cart', ['lines' => $lines, 'currencies' => Shop::currencies($products), 'posts' => $posts, 'countries' => $posts ? Shop::countries() : [],
            'signedIn' => is_string($reader = $request->session()->get('reader_hash')) && Customers::ready(),
            'usual' => $posts && is_string($reader) ? ($this->customers->addresses($reader)->first()->address ?? []) : []]);
    }

    public function add(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $data = $request->validate(['product' => ['required', 'integer'], 'option' => ['nullable', 'string', 'max:40'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:'.Cart::MAX_QUANTITY]]);
        $product = Product::query()->onSale()->find($data['product']);
        if ($product === null || $product->state() !== Product::ON_SITE) {
            throw ValidationException::withMessages(['product' => 'This cannot be bought now.']);
        }
        $option = $data['option'] ?? null;
        if (! $product->hasOption($option)) {
            throw ValidationException::withMessages(['option' => 'Choose a size.']);
        }
        $cart = new Cart($request->session());
        $before = $cart->count($product, $option);
        $most = $product->most($option);
        $quantity = $before + (int) ($data['quantity'] ?? 1);
        if ($quantity > $most && ($product->isPosted() || $before === 0)) {
            throw ValidationException::withMessages(['quantity' => $most === 0 ? 'This size is sold out.' : "You can take {$most} at most.".($before > 0 ? " You have {$before} in your cart." : '')]);
        }
        if ($before === 0 && $cart->isFull()) {
            throw ValidationException::withMessages(['product' => 'Your cart is full. Pay for these first.']);
        }
        $cart->put($product, $option, min($quantity, $most));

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
        if (Shop::chargeCurrency($data['currency'], $products, $delivery === null ? null : Shop::zone($delivery['country'])) === null) {
            throw ValidationException::withMessages(['country' => 'We do not deliver there in this currency. Choose another currency.']);
        }
        // Without a payment nothing stops someone sending receipts to a stranger's address, so those are counted.
        if ($products->every(fn (Product $p) => $p->isFree()) && ! RateLimiter::attempt('shop-free:'.app(CommentGuard::class)->emailHash($data['email']), 5, fn () => true, 3600)) {
            throw ValidationException::withMessages(['email' => 'Too many orders for this address. Try again in an hour.']);
        }
        $order = $this->shop->order($lines, $data['currency'], $data['email'], $delivery, $cart->visitor());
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
        return $this->page('shop.order', ['order' => $order->load('items.product'), 'payUrl' => $this->shop->payUrl($order)]);
    }

    /** On to Paystack's own page. A redirect of a link, so no form of ours posts to another site. */
    public function pay(Request $request, ShopOrder $order, PaystackGateway $paystack): RedirectResponse
    {
        abort_unless(Shop::enabled() && $order->provider === PaystackGateway::KEY && $paystack->isActive(), 404);
        $back = redirect()->route('shop.order', $order->uuid);
        if (! $order->canBePaid()) {
            return $back;
        }
        if (! $this->shop->inStock($order)) {
            return $back->with('payment', 'Something in this order is no longer available. Nothing was charged. Please start a new order.');
        }
        try {
            $page = $this->shop->checkout($order);
            if ($request->session()->get('shop.cart_order') === $order->uuid) {
                (new Cart($request->session()))->clear();
                $request->session()->forget('shop.cart_order');
            }

            return redirect()->away($page);
        } catch (Throwable $e) {
            report($e);

            return $back->with('payment', 'The payment page did not open. Nothing was charged. Please try again. If it still does not open, go back to your cart and order again.');
        }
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
