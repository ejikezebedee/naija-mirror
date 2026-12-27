<?php

namespace App\Http\Controllers\Public;

use App\Models\CustomerAddress;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ProductRecall;
use App\Models\ShopDiscount;
use App\Http\Controllers\Admin\ShopDocumentController;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Services\Shop\Finance\Documents;
use App\Models\ShopOrderItem;
use App\Models\ShopPartner;
use App\Services\Comments\CommentGuard;
use App\Services\Membership\PaystackGateway;
use App\Services\Newsletter\Subscriptions;
use App\Services\Shop\Customers;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Quote;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\Shipping\States;
use App\Services\Shop\Shipping\Zones;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Totals;
use App\Services\Studio\Studio;
use App\Support\Cart;
use App\Support\DownloadWish;
use App\Support\Members;
use App\Support\Shop;
use App\Support\ShopSwitch;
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
    public function __construct(private readonly ShopCheckout $shop, private readonly Customers $customers, private readonly Totals $totals, private readonly Subscriptions $newsletter) {}

    public function show(Request $request): Response
    {
        abort_unless(Shop::enabled(), 404);
        $cart = new Cart($request->session());
        // Told once; then the cart is what the page shows.
        $changed = $cart->hasChanged();
        if ($changed) {
            $cart->tidy();
        }
        $lines = $cart->lines();
        $products = $lines->pluck('product');
        $posts = $products->contains(fn (Product $p) => $p->isPosted());
        $currencies = Shop::currencies($products);
        $link = $request->session()->get(ShopPartner::SESSION);
        $choices = $cart->choices() + ['link' => $link];
        $reader = $request->session()->get('reader_hash');
        $buyer = is_string($reader) ? $reader : null;
        $grams = Load::grams($lines);
        $usual = $posts && $buyer !== null ? ($this->customers->addresses($buyer)->first()->address ?? []) : [];
        $countries = $posts ? Shop::countries() : (Shop::taxes() !== [] ? Shop::allCountries() : []);
        // Where nothing is sent to any country, buyers can only collect.
        $spots = $posts ? Zones::points() : [];
        $collect = $spots === [] ? null : (isset($spots[$choices['collect'] ?? '']) ? $choices['collect'] : ($countries === [] ? array_key_first($spots) : null));
        $own = $posts && $collect === null && Zones::all() !== [];
        $place = $own ? ($choices['place'] ?? ['country' => $usual['country'] ?? '', 'region' => $usual['region'] ?? '']) : ['country' => '', 'region' => ''];
        $at = $own && $place['country'] !== '' ? Shop::zone($place['country'], $place['region']) : null;
        // A place with its own price shows only that one; otherwise the usual two, as in a shop without zones.
        $zones = ! $posts ? [] : ($collect !== null ? [$collect] : ($at !== null && ! Shop::isUsual($at) ? [$at] : [Shop::HOME, Shop::ABROAD]));
        $has = $buyer === null ? 0 : Loyalty::available($buyer);
        $points = ($choices['points'] ?? false) ? $has : 0;
        $charged = array_values(array_unique(array_filter(array_map(fn (string $code) => Shop::chargeCurrency($code, $products), $currencies))));
        [$quotes, $abroad] = [[], []];
        foreach ($currencies as $code) {
            $quotes[$code] = [];
            foreach ($zones ?: [null] as $zone) {
                $currency = Shop::chargeCurrency($code, $products, $zone, $grams);
                if ($currency !== null) {
                    // The usual two say themselves which part of the world they are.
                    $country = $zone === null || Shop::isUsual($zone) ? null : ($collect !== null ? $spots[$collect]['country'] : $place['country']);
                    $quotes[$code][(string) $zone] = $this->totals->of($lines, $currency, $zone, $choices, $buyer, array_filter([$cart->heldOrder()]), $points, $country, $buyer);
                    if ($zone !== null && Shop::isAbroad($zone) && $currency === 'NGN') {
                        $abroad[$code] = $this->inWorldMoney($quotes[$code][$zone], $code, $zone, $lines, $choices, $buyer, array_filter([$cart->heldOrder()]), $points, $country);
                    }
                }
            }
        }
        $wrapIn = $charged;
        // A code from a link that takes nothing off is not shown as if it did.
        $code = $choices['code'] ?? null;
        if ($code !== null && $code === $link && collect($quotes)->flatten()->doesntContain(fn (Quote $q) => collect($q->counted)->contains(fn (array $one) => $one[0]->code === $code))) {
            $choices['code'] = null;
        }

        return $this->page('shop.cart', ['unpaid' => $cart->unpaid(), 'lines' => $lines, 'most' => $cart->most($lines), 'changed' => $changed, 'currencies' => $currencies, 'posts' => $posts,
            'countries' => $countries, 'spots' => $spots, 'collect' => $collect, 'own' => $own, 'place' => $place, 'nowhere' => $at !== null && ! Shop::isUsual($at) && Shop::charged($at, $products, $grams) === [], 'grams' => $grams,
            'signedIn' => $buyer !== null && Customers::ready(), 'usual' => $usual,
            'saved' => $cart->saved(), 'choices' => $choices, 'points' => $has >= max(1, Loyalty::least()) && array_filter(array_map(Loyalty::worth(...), $charged)) !== [] ? $has : 0, 'quotes' => $quotes, 'abroad' => $abroad, 'codes' => ShopDiscount::ready() && ShopSwitch::Discounts->isOn() && ShopDiscount::query()->on()->whereNotNull('code')->exists(),
            'methods' => collect($zones)->mapWithKeys(fn (string $zone) => [$zone => Shop::methods($zone, Shop::charged($zone, $products, $grams), $grams)])->all(),
            'wraps' => $posts && $wrapIn !== [] && ! in_array(null, array_map(Shop::wrapPrice(...), $wrapIn), true),
            'free' => $currencies !== [] && collect($quotes)->flatten()->isNotEmpty() && collect($quotes)->flatten()->every(fn (Quote $q) => $q->total() === 0)]);
    }

    /**
     * What a parcel abroad costs in dollars or euros, from the owner's own prices, to read beside the naira that is charged.
     * Null when it would not be the same order: a price, delivery way, discount or gift wrapping that only exists in naira.
     *
     * @param  \Illuminate\Support\Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?\App\Models\OrderArtwork, later: int}>  $lines
     * @param  array{method?: array<string, string>, wrap?: bool, code?: ?string, points?: bool, link?: ?string}  $choices
     * @param  list<int>  $except
     */
    private function inWorldMoney(Quote $charged, string $chosen, string $zone, \Illuminate\Support\Collection $lines, array $choices, ?string $buyer, array $except, int $points, ?string $country): ?Quote
    {
        foreach (array_unique([$chosen, 'USD', 'EUR']) as $currency) {
            if ($currency === 'NGN' || ! $this->totals->reads($lines, $charged->currency, $currency, $zone, $choices) || $lines->contains(fn (array $line) => $line['product']->priceIn($currency) === null)) {
                continue;
            }
            $quote = $this->totals->of($lines, $currency, $zone, $choices, $buyer, $except, $points, $country, $buyer);
            if (($quote->delivery === 0) === ($charged->delivery === 0) && $quote->method === $charged->method && $quote->discountIds() === $charged->discountIds() && ($quote->points === 0) === ($charged->points === 0) && ($quote->wrap === null) === ($charged->wrap === null)) {
                return $quote;
            }
        }

        return null;
    }

    public function add(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $data = $request->validate(['product' => ['required', 'integer'], 'option' => ['nullable', 'string', 'max:40'], 'artwork' => ['nullable', 'string', 'max:40'], 'quantity' => ['nullable', 'integer', 'min:1', 'max:'.Cart::MAX_QUANTITY], 'save' => ['nullable', 'boolean']]);
        $product = Product::query()->onSale()->find($data['product']);
        $cart = new Cart($request->session());
        if ($request->boolean('save')) {
            if ($product === null) {
                throw ValidationException::withMessages(['product' => 'This is no longer in the shop.']);
            }
            $option = $data['option'] ?? null;
            $cart->save($product, $product->hasOption($option) ? $option : null);

            return redirect()->route('shop.cart')->with('kept', $product->name.' is saved for later.');
        }
        $artwork = null;
        if ($product !== null && isset($data['artwork'])) {
            $artwork = Studio::approved($request->session(), $data['artwork']);
            if ($artwork === null || ! $artwork->fits($product)) {
                throw ValidationException::withMessages(['artwork' => 'Open your design and approve it again.']);
            }
            $product = $product->withDesign(count($artwork->sides()));
        }

        $done = $this->put($cart, $product, $data['option'] ?? null, $artwork, (int) ($data['quantity'] ?? 1));

        return $request->boolean('drawer') && ShopSwitch::Quick->isOn() ? redirect()->route('shop.cart.drawer') : $done;
    }

    /** The cart that slides in on the shop's pages. It only shows; a change goes through update() like on the cart page. */
    public function drawer(Request $request): Response|RedirectResponse
    {
        abort_unless(Shop::enabled() && ShopSwitch::Quick->isOn(), 404);
        if (! $request->ajax()) {
            return redirect()->route('shop.cart');
        }
        $cart = new Cart($request->session());
        $lines = $cart->lines();
        $currencies = Shop::currencies($lines->pluck('product'));
        $sums = array_map(fn (string $code): int => (int) $lines->sum(fn (array $line) => $line['quantity'] * (int) $line['product']->priceIn($code)), array_combine($currencies, $currencies));

        return $this->page('shop.drawer', ['lines' => $lines, 'currencies' => $currencies, 'sums' => $sums, 'changed' => $cart->hasChanged()]);
    }

    /** Takes something back from "Saved for later", or forgets it. */
    public function saved(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'do' => ['required', Rule::in(['move', 'remove'])]]);
        $cart = new Cart($request->session());
        $line = $cart->saved()->get($data['key']);
        $done = redirect()->route('shop.cart');
        if ($data['do'] === 'move' && $line !== null) {
            $done = $this->put($cart, $line['product'], $line['option'], null, 1);
        }
        $cart->forgetSaved($data['key']);

        return $done;
    }

    private function put(Cart $cart, ?Product $product, ?string $option, ?OrderArtwork $artwork, int $more): RedirectResponse
    {
        if ($product === null || $product->state() !== Product::ON_SITE) {
            throw ValidationException::withMessages(['product' => 'This cannot be bought now.']);
        }
        if (! $product->hasOption($option)) {
            throw ValidationException::withMessages(['option' => 'Choose a size.']);
        }
        $before = $cart->count($product, $option, $artwork);
        $taken = $cart->taken($product, $option);
        $most = $product->most($option, $cart->heldOrder());
        if ($taken + $more > $most && ($product->isPosted() || $before === 0)) {
            throw ValidationException::withMessages(['quantity' => $most === 0 ? ($product->leftOf($option) === 0 ? 'This size is sold out.' : 'Someone is paying for the last one now. Try again in half an hour.') : "You can take {$most} at most.".($taken > 0 ? " You have {$taken} in your cart." : '')]);
        }
        if ($before === 0 && $cart->isFull()) {
            throw ValidationException::withMessages(['product' => 'Your cart is full. Pay for these first.']);
        }
        $cart->put($product, $option, min($before + $more, $most), $artwork);

        return redirect()->route('shop.cart')->with('added', $product->name);
    }

    /** Numbers, sizes, what is taken out, and what the buyer chose at the checkout. */
    public function update(Request $request): RedirectResponse
    {
        abort_unless(Shop::enabled(), 404);
        $data = $request->validate(['quantity' => ['nullable', 'array', 'max:'.Cart::MAX_LINES], 'quantity.*' => ['required', 'integer', 'min:0', 'max:'.Cart::MAX_QUANTITY], 'remove' => ['nullable', 'string', 'max:40'],
            'option' => ['nullable', 'array', 'max:'.Cart::MAX_LINES], 'option.*' => ['required', 'string', 'max:40'], 'later' => ['nullable', 'string', 'max:40']] + self::choiceRules());
        $cart = new Cart($request->session());
        // Without JavaScript the whole form comes along, with the place that was chosen before.
        if (isset($data['collect']) && ! $request->boolean('choices')) {
            if ($data['collect'] !== 'home' && ! isset(Zones::points()[$data['collect']])) {
                throw ValidationException::withMessages(['collect' => 'You cannot collect it there any more. Choose again.']);
            }
            $cart->choose(['collect' => $data['collect'] === 'home' ? null : $data['collect']] + $cart->choices());

            return redirect()->route('shop.cart');
        }
        if ($request->boolean('choices')) {
            $code = ShopDiscount::plain($data['code'] ?? null);
            $cart->choose(['method' => $data['method'] ?? [], 'wrap' => $request->boolean('wrap'), 'points' => $request->boolean('points'), 'code' => null] + self::place($data) + $cart->choices());
            $this->checkCode($request, $cart, $code);
            $cart->choose(['code' => $code] + $cart->choices());

            // Without JavaScript the whole form came along: a half-written address stays.
            return redirect()->route('shop.cart')->withInput($request->except(['_token', '_method', 'code']));
        }
        $quantities = array_map('intval', $data['quantity'] ?? []);
        if (isset($data['remove'])) {
            $quantities[$data['remove']] = 0;
        }
        $said = redirect()->route('shop.cart');
        $lines = $cart->lines();
        if (isset($data['later']) && ($line = $lines->get($data['later'])) !== null && $line['artwork'] === null) {
            $cart->save($line['product'], $line['option']);
            $quantities[$data['later']] = 0;
            $said->with('kept', $line['product']->name.' is saved for later.');
        }
        $cart->change($quantities);
        $sizes = [];
        foreach ($data['option'] ?? [] as $key => $option) {
            $line = $lines->get($key);
            if ($line === null || ($quantities[$key] ?? 1) === 0 || $line['option'] === null || $line['option'] === (string) $option) {
                continue;
            }
            if (! $line['product']->hasOption((string) $option)) {
                throw ValidationException::withMessages(['option' => 'Choose a size.']);
            }
            if ($line['product']->most((string) $option, $cart->heldOrder()) === 0) {
                throw ValidationException::withMessages(['option' => 'Size '.$option.' of '.$line['product']->name.' cannot be bought now.']);
            }
            $sizes[(string) $key] = ['product' => $line['product'], 'option' => (string) $option, 'artwork' => $line['artwork']];
        }
        if ($sizes !== []) {
            $cart->resize($sizes);
        }

        return $said;
    }

    /** @return array<string, list<mixed>> */
    private static function choiceRules(): array
    {
        return ['method' => ['nullable', 'array:'.implode(',', Shop::zones())], 'method.*' => ['nullable', 'string', 'max:12'], 'wrap' => ['nullable', 'boolean'], 'points' => ['nullable', 'boolean'], 'code' => ['nullable', 'string', 'max:50'],
            'collect' => ['nullable', 'string', 'max:14'], 'country' => ['nullable', 'string', 'max:2'], 'region' => ['nullable', 'string', 'max:120']];
    }

    /**
     * The country and state somebody chose, kept only while a price depends on them.
     *
     * @param  array<string, mixed>  $data
     * @return array{place?: array{country: string, region: string}}
     */
    private static function place(array $data): array
    {
        return Zones::all() === [] || ! isset($data['country']) ? [] : ['place' => ['country' => $data['country'], 'region' => trim((string) ($data['region'] ?? ''))]];
    }

    /** Says that a code is wrong, and stops somebody who tries one after the other. Many people share one connection, so it alone may try more. */
    private function checkCode(Request $request, Cart $cart, ?string $code): void
    {
        // A code that came with a link was not typed, so it never stops anybody; Totals leaves it out when it does not fit.
        if ($code === null || $code === $request->session()->get(ShopPartner::SESSION) || ! ShopDiscount::ready() || ! ShopSwitch::Discounts->isOn()) {
            return;
        }
        $keys = ['shop-code:'.hash('sha256', $cart->visitor()) => 20, 'shop-code:'.hash('sha256', (string) $request->ip()) => 100];
        if (collect($keys)->contains(fn (int $most, string $key) => RateLimiter::tooManyAttempts($key, $most))) {
            throw ValidationException::withMessages(['code' => 'Too many codes were tried. Wait ten minutes.']);
        }
        if ($this->totals->byCode($code)?->runs() !== true) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, 600);
            }
            throw ValidationException::withMessages(['code' => 'The code '.$code.' is not valid.']);
        }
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
        // Asked first, because the other questions depend on it.
        $request->validate(['collect' => self::choiceRules()['collect']]);
        $point = $posts ? Zones::points()[(string) $request->input('collect', '')] ?? null : null;
        if ($point === null && $request->filled('collect')) {
            throw ValidationException::withMessages(['collect' => 'You cannot collect it there any more. Choose again.']);
        }
        $line = ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'];
        $address = 'required_with:billing.street,billing.city,billing.region,billing.postcode,billing.country';
        $data = $request->validate([
            'currency' => ['required', 'string', Rule::in(Shop::currencies($products))],
            'email' => ['required', 'string', 'max:255', 'email:rfc,filter'],
            'gift_message' => ['nullable', 'string', 'max:300'],
            'billing' => ['nullable', 'array:company,tax_number,street,city,region,postcode,country'], 'billing.company' => $line, 'billing.tax_number' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9 .\/-]+$/'],
            'billing.street' => [$address, ...$line], 'billing.city' => [$address, ...$line], 'billing.region' => $line, 'billing.postcode' => $line, 'billing.country' => [$address, 'nullable', Rule::in(array_keys(Shop::allCountries()))],
        ] + ($posts ? ($point === null ? Customers::rules($request->input('country')) : array_intersect_key(Customers::rules(), ['name' => 1, 'phone' => 1])) : (Shop::taxes() !== [] ? ['country' => ['required', 'string', Rule::in(array_keys(Shop::allCountries()))]] : [])) + self::choiceRules(),
            ['country.in' => 'We do not deliver to this country.', 'billing.*.required_with' => 'Fill in the :attribute of the bill, or leave its whole address empty.', 'billing.tax_number.regex' => 'A tax number has only letters and numbers.'],
            Customers::NAMES + ['email' => 'email address', 'billing.street' => 'street', 'billing.city' => 'city', 'billing.country' => 'country', 'gift_message' => 'message']);
        $wish = DownloadWish::asks($products) ? DownloadWish::said($request->input('downloads')) ?? throw ValidationException::withMessages(['downloads' => 'Tick that you want your download right after you pay. Without that we cannot sell it to you here.']) : null;
        $delivery = $posts ? Customers::clean($point === null ? $data : ['name' => $data['name'], 'phone' => $data['phone'], 'country' => $point['country']]) : null;
        if ($point === null && $delivery !== null && $delivery['country'] === 'NG' && Zones::hasStates() && States::code($delivery['region']) === null) {
            throw ValidationException::withMessages(['region' => 'Write your state, for example Enugu. The delivery price depends on it.']);
        }
        $zone = $delivery === null ? null : ($point === null ? Shop::zone($delivery['country'], $delivery['region']) : (string) $data['collect']);
        $grams = Load::grams($lines);
        $currency = Shop::chargeCurrency($data['currency'], $products, $zone, $grams);
        if ($currency === null) {
            $closed = $zone !== null && $point === null && ! Shop::delivers($zone);
            throw ValidationException::withMessages([$closed && $delivery['country'] === 'NG' ? 'region' : 'country' => $closed ? 'We do not deliver there.' : 'We do not deliver there in this currency. Choose another currency.']);
        }
        $method = $zone === null ? 'standard' : ($data['method'][$zone] ?? 'standard');
        if ($method !== 'standard' && ! isset(Shop::offers((string) $zone, $currency, $products, $grams)[$method])) {
            throw ValidationException::withMessages(['method' => 'This way to deliver is no longer offered. Choose again.']);
        }
        $choices = ['method' => $data['method'] ?? [], 'wrap' => $request->boolean('wrap'), 'points' => $request->boolean('points'), 'code' => ShopDiscount::plain($data['code'] ?? null)] + self::place($data) + ['collect' => $point === null ? null : $zone];
        $this->checkCode($request, $cart, $choices['code']);
        $cart->choose($choices);
        $gifts = $posts && Shop::wrapPrice($currency) !== null;
        $billing = array_filter(array_map(fn ($value) => trim((string) $value), $data['billing'] ?? []));
        if (isset($billing['tax_number'])) {
            $billing['tax_number'] = mb_strtoupper((string) preg_replace('/\s+/', '', $billing['tax_number']));
        }
        // Without a payment nothing stops someone sending receipts to a stranger's address, so those are counted.
        $buyer = app(CommentGuard::class)->emailHash($data['email']);
        $reader = $request->session()->get('reader_hash');
        if ($choices['points'] && $reader !== $buyer) {
            throw ValidationException::withMessages(['email' => is_string($reader) ? 'Your points count only with the email address of your account. Write that address, or do not use points.' : 'Sign in to use your points.']);
        }
        $choices['link'] = $request->session()->get(ShopPartner::SESSION);
        $account = is_string($reader) ? $reader : null;
        $free = $this->totals->of($lines, $currency, $zone, $choices, $buyer, array_filter([$cart->heldOrder()]), $choices['points'] ? Loyalty::available($buyer) : 0, $delivery['country'] ?? null, $account)->total() === 0;
        if ($free && ! RateLimiter::attempt('shop-free:'.$buyer, 5, fn () => true, 3600)) {
            throw ValidationException::withMessages(['email' => 'Too many orders for this address. Try again in an hour.']);
        }
        $order = $this->shop->order($lines, $data['currency'], $data['email'], $delivery, $cart->visitor(), $cart->heldOrder(), ['choices' => $choices,
            'gift_message' => $gifts ? ($data['gift_message'] ?? null) : null, 'billing' => $billing ?: null, 'country' => $data['country'] ?? null,
            'account' => $account, 'partner' => $request->session()->get(ShopPartner::SESSION), 'language' => is_string($said = $request->input('language')) ? $said : null] + ($wish === null ? [] : ['wish' => $wish]));
        if ($request->boolean('news') && RateLimiter::attempt('shop-news:'.hash('sha256', (string) $request->ip()), 5, fn () => true, 3600)) {
            // The order is made already; the newsletter must not stop it.
            rescue(fn () => $this->newsletter->ask($data['email']));
        }
        if ($delivery !== null && $point === null && is_string($reader) && $request->boolean('keep_address') && Customers::ready()) {
            // The order is made already; an address that could not be kept must not stop it.
            $kept = rescue(fn () => $this->customers->keep($reader, $delivery), false);
            if (! $kept) {
                $request->session()->flash('address', 'Your account keeps '.CustomerAddress::MOST.' addresses at most, so this one was not kept. Your order has it.');
            }
        }
        // The cart is emptied when the payment page opens, so nothing is lost if it does not.
        if ($order->isPaid()) {
            $cart->ordered($order);
        } else {
            $request->session()->put('shop.cart_order', $order->uuid);
        }

        return redirect()->route('shop.order', $order->uuid);
    }

    public function order(ShopOrder $order): Response
    {
        return $this->page('shop.order', ['recalls' => rescue(fn () => ProductRecall::ofOrder($order), []), 'order' => $order->load(Tables::ready('designs') ? ['items.product', 'items.artwork'] : ['items.product']), 'payUrl' => $this->shop->payUrl($order), 'papers' => rescue(fn () => app(Documents::class)->of($order), collect())]);
    }

    /** A receipt or invoice, to read or print. */
    public function paper(Request $request, ShopOrder $order, ShopDocument $document): Response
    {
        $this->mayOpen($request, $order, $document);

        return ShopDocumentController::page($document, route('shop.order', $order->uuid), route('shop.order.paper.pdf', [$order->uuid, $document->uuid]));
    }

    public function paperPdf(Request $request, ShopOrder $order, ShopDocument $document): Response|RedirectResponse
    {
        $this->mayOpen($request, $order, $document);

        return ShopDocumentController::file($document, route('shop.order.paper', [$order->uuid, $document->uuid]));
    }

    /** The order's link opens its papers as long as the order keeps its address. After that only the buyer, signed in. */
    private function mayOpen(Request $request, ShopOrder $order, ShopDocument $paper): void
    {
        abort_unless($paper->order_id === $order->id, 404);
        if ($order->paid_at === null || $order->paid_at->lt(now()->subMonthsNoOverflow(Documents::BY_LINK))) {
            $reader = $request->session()->get('reader_hash');
            abort_if(! is_string($reader), redirect()->route('reader'));
            abort_unless(hash_equals($order->email_hash, $reader), 404);
        }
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
                $cart->ordered($order);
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
    public function download(Request $request, ShopOrder $order, ShopOrderItem $item): BinaryFileResponse|RedirectResponse
    {
        return ShopFileController::send($request, $order, $item) ?? redirect()->route('shop.order', $order->uuid);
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
        (new Cart(session()->driver()))->ordered($order);

        return redirect()->route('shop.order', $order->uuid);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store');
    }
}
