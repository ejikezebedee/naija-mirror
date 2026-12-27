<?php

namespace App\Support;

use App\Models\CustomerBasket;
use App\Models\Design;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Stock;
use App\Services\Studio\Studio;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The buyer's cart, kept in their session: only which products, sizes, approved designs and how many. Prices are always read fresh. */
final class Cart
{
    public const MAX_LINES = 20;

    public const MAX_QUANTITY = 20;

    public const MAX_SAVED = 50;

    /** Saved products that fit into the visitor's cookie beside a full cart. */
    private const PACKED = 20;

    private const KEY = 'shop.cart';

    /** Kept apart: a version of the site from before the design studio must never take an own design for a plain shirt. */
    private const DESIGNS = 'shop.cart_designs';

    /** Products kept for later, by line. */
    private const SAVED = 'shop.saved';

    /** What the buyer chose at the checkout: how it is delivered, wrapping, and a code. */
    private const CHOICES = 'shop.choices';

    /** The account this session's cart belongs to. */
    private const ACCOUNT = 'shop.cart_account';

    private bool $followed = false;

    private const VISITOR = 'shop.visitor';

    /** The order whose pieces are held for this visitor while they pay. */
    private const HELD = 'shop.held_order';

    /** The held order when its pieces are out of the cart already, so what is added after it stays. */
    private const TAKEN = 'shop.taken_order';

    /** Orders of this visit whose payment page was opened. */
    private const OPENED = 'shop.opened_orders';

    public function __construct(private readonly Session $session) {}

    /** @return Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}> only what can still be bought; "later" of them come later */
    public function lines(): Collection
    {
        $kept = $this->kept();
        $products = Product::query()->onSale()->with('media')->whereKey(array_column($kept, 'product'))->get()->keyBy('id');
        $designs = array_filter(array_column($kept, 'artwork'));
        $designs = $designs !== [] && Product::studioIsOpen() ? OrderArtwork::query()->whereIn('uuid', $designs)->where('owner', Studio::owner($this->session))->get()->keyBy('uuid')->all() : [];
        $lines = $taken = $rooms = [];
        $promised = Stock::promisedOf($products->modelKeys(), $this->heldOrder());
        foreach ($kept as $key => $line) {
            $product = $products->get($line['product']);
            $option = $line['option'] === null ? null : (string) $line['option'];
            $artwork = null;
            if ($product !== null && isset($line['artwork'])) {
                $artwork = $designs[$line['artwork']] ?? null;
                if ($artwork === null || ! $artwork->fits($product)) {
                    continue;
                }
                $product = $product->withDesign(count($artwork->sides()));
            }
            if ($product === null || $product->state() !== Product::ON_SITE || ! $product->hasOption($option)) {
                continue;
            }
            // Lines of the same size share what is left of it.
            $same = self::key($product->id, $option);
            $rooms[$same] ??= $product->room($option, $this->heldOrder(), $promised($product->id, $option));
            $quantity = min((int) $line['quantity'], ($product->isPosted() ? self::MAX_QUANTITY : 1) - ($taken[$same] ?? 0), array_sum($rooms[$same]) - ($taken[$same] ?? 0));
            if ($quantity > 0) {
                $taken[$same] = ($taken[$same] ?? 0) + $quantity;
                $later = min($quantity, max(0, $taken[$same] - $rooms[$same]['now']));
                $lines[(string) $key] = ['product' => $product, 'option' => $option, 'quantity' => $quantity, 'artwork' => $artwork, 'later' => $later];
            }
        }

        return collect($lines);
    }

    /**
     * The most this buyer can take of each line.
     *
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>  $lines
     * @return array<string, int> by line
     */
    public function most(Collection $lines): array
    {
        $promised = Stock::promisedOf($lines->map(fn (array $line) => $line['product']->id)->unique()->values()->all(), $this->heldOrder());

        return $lines->map(fn (array $line) => $line['product']->most($line['option'], $this->heldOrder(), $promised($line['product']->id, $line['option'])))->all();
    }

    /** @return Collection<string, array{product: Product, option: ?string}> what was saved for later and is still in the shop */
    public function saved(): Collection
    {
        $this->follow();
        $saved = (array) $this->session->get(self::SAVED, []);
        $products = Product::query()->onSale()->with('media')->whereKey(array_column($saved, 'product'))->get()->keyBy('id');

        $lines = [];
        foreach ($saved as $key => $line) {
            $product = $products->get($line['product']);
            if ($product !== null) {
                $lines[(string) $key] = ['product' => $product, 'option' => $line['option'] === null ? null : (string) $line['option']];
            }
        }

        return collect($lines);
    }

    public function save(Product $product, ?string $option): void
    {
        $this->follow();
        $saved = (array) $this->session->get(self::SAVED, []);
        $saved[self::key($product->id, $option)] = ['product' => $product->id, 'option' => $option];
        $this->session->put(self::SAVED, array_slice($saved, -self::MAX_SAVED, null, true));
        $this->remember();
    }

    public function forgetSaved(string $key): void
    {
        $this->follow();
        $this->session->put(self::SAVED, array_diff_key((array) $this->session->get(self::SAVED, []), [$key => true]));
        $this->remember();
    }

    /**
     * Other sizes of some lines, all at once, so two sizes can change places. The same size twice is one line.
     *
     * @param  array<string, array{product: Product, option: string, artwork: ?OrderArtwork}>  $changes  by line
     */
    public function resize(array $changes): void
    {
        $lines = [];
        foreach ($this->kept() as $key => $line) {
            $to = $changes[$key] ?? null;
            if ($to !== null) {
                [$key, $line['option']] = [self::key($to['product']->id, $to['option'], $to['artwork']?->uuid), $to['option']];
            }
            $lines[$key] = ['quantity' => min(self::MAX_QUANTITY, $line['quantity'] + ($lines[$key]['quantity'] ?? 0))] + $line;
        }
        $this->keep($lines);
    }

    /** Makes the cart what lines() shows. What is still in the shop but cannot be bought now is saved for later. */
    public function tidy(): void
    {
        $shown = $this->lines();
        $lines = [];
        $saved = (array) $this->session->get(self::SAVED, []);
        $designs = OrderArtwork::query()->whereIn('uuid', array_filter(array_column($this->kept(), 'artwork')))->where('owner', Studio::owner($this->session))->pluck('uuid')->all();
        $inShop = Product::query()->onSale()->whereKey(array_column($this->kept(), 'product'))->pluck('id')->all();
        foreach ($this->kept() as $key => $line) {
            if ($shown->has($key)) {
                $lines[$key] = ['quantity' => $shown[$key]['quantity']] + $line;
            } elseif (isset($line['artwork'])) {
                // A design that is still kept comes back when the studio or its product does.
                if (in_array($line['artwork'], $designs, true)) {
                    $lines[$key] = $line;
                }
            } elseif (in_array($line['product'], $inShop, true)) {
                $saved[$key] = ['product' => $line['product'], 'option' => $line['option']];
            }
        }
        $this->session->put(self::SAVED, array_slice($saved, -self::MAX_SAVED, null, true));
        $this->keep($lines);
    }

    /** Takes out what this order has. What was added since then, maybe on another device, stays. */
    public function ordered(ShopOrder $order): void
    {
        $lines = $this->kept();
        /** @var ShopOrderItem $item */
        foreach ($order->items()->get() as $item) {
            $design = $item->artwork_id ? $item->artwork?->uuid : null;
            $key = self::key((int) $item->product_id, $item->option, $design);
            if (isset($lines[$key])) {
                $lines[$key]['quantity'] -= $item->quantity;
            }
        }
        $this->keep(array_filter($lines, fn (array $line) => $line['quantity'] > 0));
        $this->session->forget(self::CHOICES);
        $this->session->put(self::TAKEN, $order->id);
    }

    /** @return array{method?: array<string, string>, wrap?: bool, code?: ?string, points?: bool, place?: array{country: string, region: string}, collect?: ?string} */
    public function choices(): array
    {
        return (array) $this->session->get(self::CHOICES, []);
    }

    /** @param  array{method?: array<string, string>, wrap?: bool, code?: ?string, points?: bool, place?: array{country: string, region: string}, collect?: ?string}  $choices */
    public function choose(array $choices): void
    {
        $this->session->put(self::CHOICES, $choices);
    }

    /** Remembers for which order pieces are held now. */
    public function hold(ShopOrder $order): void
    {
        $this->session->put(self::HELD, $order->id);
        $this->session->put(self::OPENED, array_slice(array_values(array_unique([...(array) $this->session->get(self::OPENED, []), $order->id])), -10));
    }

    /** An order of this visit that is not paid and has a discount or points, which another order cannot have meanwhile. */
    public function unpaid(): ?ShopOrder
    {
        $ids = (array) $this->session->get(self::OPENED, []);

        return $ids === [] || ! Loyalty::ready() ? null : ShopOrder::query()->whereKey($ids)->where('status', ShopOrder::PENDING)->whereNull('pay_closed_at')->where('created_at', '>', now()->subDay())
            ->where(fn ($q) => $q->where('points_used', '>', 0)->orWhereNotNull('discount_id'))->latest('id')->first();
    }

    public function heldOrder(): ?int
    {
        return Stock::hasBook() && is_int($order = $this->session->get(self::HELD)) ? $order : null;
    }

    /** How many of this line are in the cart now. */
    public function count(Product $product, ?string $option, ?OrderArtwork $artwork = null): int
    {
        return (int) ($this->kept()[self::key($product->id, $option, $artwork?->uuid)]['quantity'] ?? 0);
    }

    /** How many of this size are in the cart now, whatever is printed on them. */
    public function taken(Product $product, ?string $option): int
    {
        $same = array_filter($this->kept(), fn (array $line) => $line['product'] === $product->id && $line['option'] === $option);

        return (int) array_sum(array_column($same, 'quantity'));
    }

    /** Everything in the cart that can still be bought. */
    public function size(): int
    {
        return (int) $this->lines()->sum('quantity');
    }

    /** Whether something in the cart can no longer be bought, or fewer of it. */
    public function hasChanged(): bool
    {
        return $this->size() < array_sum(array_column($this->kept(), 'quantity'));
    }

    public function isFull(): bool
    {
        return count($this->kept()) >= self::MAX_LINES;
    }

    public function put(Product $product, ?string $option, int $quantity, ?OrderArtwork $artwork = null): void
    {
        $lines = $this->kept();
        $lines[self::key($product->id, $option, $artwork?->uuid)] = ['product' => $product->id, 'option' => $option, 'quantity' => $quantity] + ($artwork === null ? [] : ['artwork' => $artwork->uuid]);
        $this->keep($lines);
        // Made now and not at the checkout, so two presses at the same moment already share it.
        $this->visitor();
    }

    /** @param  array<string, int>  $quantities  by line; zero takes the line out */
    public function change(array $quantities): void
    {
        $lines = $this->kept();
        foreach ($quantities as $key => $quantity) {
            if (isset($lines[$key])) {
                $lines[$key]['quantity'] = $quantity;
            }
        }
        $this->keep(array_filter($lines, fn (array $line) => $line['quantity'] > 0));
    }

    /** A private marker of this visitor's cart. Unlike the session's own number it stays the same after signing in. */
    public function visitor(): string
    {
        if (! is_string($this->session->get(self::VISITOR))) {
            $this->session->put(self::VISITOR, Str::random(40));
        }

        return (string) $this->session->get(self::VISITOR);
    }

    public function clear(): void
    {
        $this->follow();
        $this->session->forget([self::KEY, self::DESIGNS, self::CHOICES]);
        $this->remember();
    }

    /**
     * Takes everything of the shop out of a session whose customer is no longer signed in, whichever way that ended: the next
     * person at this computer is somebody else. What belongs to the account stays with the account.
     */
    public static function leave(Session $session): void
    {
        $session->forget([self::KEY, self::DESIGNS, self::SAVED, self::CHOICES, self::ACCOUNT, self::VISITOR, self::HELD, self::TAKEN, self::OPENED]);
        (new LookedAt($session))->forget();
    }

    /** What the visitor's browser keeps, so their cart outlives the session (App\Http\Middleware\KeepCart); null for nothing. */
    public function pack(): ?string
    {
        // First of all: a cart of an account that is signed out must never get into the browser.
        $this->follow();
        if ($this->account() !== null) {
            return null;
        }
        $lines = array_values((array) $this->session->get(self::KEY, []) + (array) $this->session->get(self::DESIGNS, []));
        $saved = array_values((array) $this->session->get(self::SAVED, []));
        $visitor = $this->session->get(self::VISITOR);
        if ($lines === [] && $saved === [] && (! is_string($visitor) || ! Product::studioIsOpen() || ! Design::query()->where('owner', Studio::visitorOwner($visitor))->exists())) {
            return null;
        }

        return (string) json_encode(['lines' => array_map(fn (array $l) => [$l['product'], $l['option'], $l['quantity'], $l['artwork'] ?? null], $lines),
            // A browser keeps 4 kB for a cookie. The newest saved ones are at the end.
            'saved' => array_map(fn (array $l) => [$l['product'], $l['option']], array_slice($saved, -self::PACKED)),
            'visitor' => $visitor, 'order' => $held = $this->session->get(self::HELD), 'taken' => $held !== null && $held === $this->session->get(self::TAKEN)]);
    }

    /** Puts back what the browser kept, once, into a session that knows nothing yet. What was paid for meanwhile stays out. */
    public function unpack(string $kept): void
    {
        $kept = json_decode($kept, true);
        if (! is_array($kept) || $this->session->has(self::VISITOR) || $this->session->has(self::SAVED)) {
            return;
        }
        $text = fn (mixed $value): ?string => is_string($value) || is_int($value) ? (string) $value : null;
        $lines = $saved = [];
        foreach (array_slice((array) ($kept['lines'] ?? []), 0, self::MAX_LINES) as $line) {
            if (is_array($line) && is_int($line[0] ?? null) && is_int($line[2] ?? null) && $line[2] > 0) {
                [$option, $artwork] = [$text($line[1] ?? null), $text($line[3] ?? null)];
                $lines[self::key($line[0], $option, $artwork)] = ['product' => $line[0], 'option' => $option, 'quantity' => $line[2]] + ($artwork === null ? [] : ['artwork' => $artwork]);
            }
        }
        foreach (array_slice((array) ($kept['saved'] ?? []), 0, self::MAX_SAVED) as $line) {
            if (is_array($line) && is_int($line[0] ?? null)) {
                $option = $text($line[1] ?? null);
                $saved[self::key($line[0], $option)] = ['product' => $line[0], 'option' => $option];
            }
        }
        $this->fill($lines, $saved);
        if (is_string($kept['visitor'] ?? null)) {
            $this->session->put(self::VISITOR, $kept['visitor']);
        }
        $order = is_int($kept['order'] ?? null) && Tables::ready('shop_orders') ? ShopOrder::query()->find($kept['order']) : null;
        $taken = ($kept['taken'] ?? false) === true;
        if ($order?->status === ShopOrder::PENDING) {
            $this->hold($order);
            if ($taken) {
                $this->session->put(self::TAKEN, $order->id);
            }
        } elseif ($order !== null && ! $taken) {
            $this->ordered($order);
        }
    }

    /** The account whose cart this is, or null while carts live in the session only. */
    private function account(): ?string
    {
        $reader = $this->session->get('reader_hash');

        return is_string($reader) ? $reader : null;
    }

    private static function inAccounts(): bool
    {
        return Tables::ready('customer_baskets') && ShopSwitch::Baskets->isOn();
    }

    /**
     * Brings the session's cart in line with the account's, once a request. The account's row is the truth, so every device
     * shows the same. What was in the cart before signing in is added; signing out leaves nothing behind in the browser.
     */
    private function follow(): void
    {
        if ($this->followed) {
            return;
        }
        $this->followed = true;
        $of = $this->session->get(self::ACCOUNT);
        if (! self::inAccounts()) {
            $this->session->forget(self::ACCOUNT);

            return;
        }
        $reader = $this->account();
        if ($of !== null && $of !== $reader) {
            $this->session->forget([self::KEY, self::DESIGNS, self::SAVED, self::CHOICES, self::ACCOUNT, self::HELD]);
        }
        if ($reader === null) {
            return;
        }
        $basket = CustomerBasket::query()->where('email_hash', $reader)->first();
        if ($of === $reader) {
            if ($basket !== null) {
                $this->fill($basket->lines, $basket->saved);
            }

            return;
        }
        $lines = $basket->lines ?? [];
        foreach ((array) $this->session->get(self::KEY, []) + (array) $this->session->get(self::DESIGNS, []) as $key => $line) {
            if (isset($lines[$key]) || count($lines) < self::MAX_LINES) {
                $lines[$key] = ['quantity' => max($line['quantity'], $lines[$key]['quantity'] ?? 0)] + $line;
            }
        }
        $this->fill($lines, array_slice(($basket->saved ?? []) + (array) $this->session->get(self::SAVED, []), 0, self::MAX_SAVED, true));
        $this->session->put(self::ACCOUNT, $reader);
        if ($lines !== [] || $this->session->get(self::SAVED) !== []) {
            $this->remember();
        }
    }

    /**
     * @param  array<string, array{product: int, option: ?string, quantity: int, artwork?: string}>  $lines
     * @param  array<string, array{product: int, option: ?string}>  $saved
     */
    private function fill(array $lines, array $saved): void
    {
        $this->session->put(self::KEY, array_filter($lines, fn (array $line) => ! isset($line['artwork'])));
        $this->session->put(self::DESIGNS, array_filter($lines, fn (array $line) => isset($line['artwork'])));
        $this->session->put(self::SAVED, $saved);
    }

    /** Writes the cart into the account it belongs to. */
    private function remember(): void
    {
        $reader = $this->account();
        if ($reader !== null && self::inAccounts() && $this->session->get(self::ACCOUNT) === $reader) {
            CustomerBasket::query()->updateOrCreate(['email_hash' => $reader], ['lines' => (array) $this->session->get(self::KEY, []) + (array) $this->session->get(self::DESIGNS, []), 'saved' => (array) $this->session->get(self::SAVED, [])]);
        }
    }

    /** @return array<string, array{product: int, option: ?string, quantity: int, artwork?: string}> */
    private function kept(): array
    {
        $this->follow();

        return (array) $this->session->get(self::KEY, []) + (array) $this->session->get(self::DESIGNS, []);
    }

    /** @param  array<string, array{product: int, option: ?string, quantity: int, artwork?: string}>  $lines */
    private function keep(array $lines): void
    {
        $this->session->put(self::KEY, array_filter($lines, fn (array $line) => ! isset($line['artwork'])));
        $this->session->put(self::DESIGNS, array_filter($lines, fn (array $line) => isset($line['artwork'])));
        $this->remember();
    }

    /** A plain key: sizes may hold any character, and the key is a form field name. */
    private static function key(int $product, ?string $option, ?string $design = null): string
    {
        return $product.'-'.substr(sha1((string) $option), 0, 10).($design === null ? '' : '-'.substr(sha1($design), 0, 12));
    }
}
