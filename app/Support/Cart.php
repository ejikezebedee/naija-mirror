<?php

namespace App\Support;

use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopOrder;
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

    private const KEY = 'shop.cart';

    /** Kept apart: a version of the site from before the design studio must never take an own design for a plain shirt. */
    private const DESIGNS = 'shop.cart_designs';

    private const VISITOR = 'shop.visitor';

    /** The order whose pieces are held for this visitor while they pay. */
    private const HELD = 'shop.held_order';

    public function __construct(private readonly Session $session) {}

    /** @return Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}> only what can still be bought; "later" of them come later */
    public function lines(): Collection
    {
        $kept = $this->kept();
        $products = Product::query()->onSale()->with('media')->whereKey(array_column($kept, 'product'))->get()->keyBy('id');
        $designs = array_filter(array_column($kept, 'artwork'));
        $designs = $designs !== [] && Product::studioIsOpen() ? OrderArtwork::query()->whereIn('uuid', $designs)->where('owner', Studio::owner($this->session))->get()->keyBy('uuid')->all() : [];
        $lines = $taken = $rooms = [];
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
            $same = self::key($product, $option);
            $rooms[$same] ??= $product->room($option, $this->heldOrder());
            $quantity = min((int) $line['quantity'], ($product->isPosted() ? self::MAX_QUANTITY : 1) - ($taken[$same] ?? 0), array_sum($rooms[$same]) - ($taken[$same] ?? 0));
            if ($quantity > 0) {
                $taken[$same] = ($taken[$same] ?? 0) + $quantity;
                $later = min($quantity, max(0, $taken[$same] - $rooms[$same]['now']));
                $lines[(string) $key] = ['product' => $product, 'option' => $option, 'quantity' => $quantity, 'artwork' => $artwork, 'later' => $later];
            }
        }

        return collect($lines);
    }

    /** Remembers for which order pieces are held now. */
    public function hold(ShopOrder $order): void
    {
        $this->session->put(self::HELD, $order->id);
    }

    public function heldOrder(): ?int
    {
        return Stock::hasBook() && is_int($order = $this->session->get(self::HELD)) ? $order : null;
    }

    /** How many of this line are in the cart now. */
    public function count(Product $product, ?string $option, ?OrderArtwork $artwork = null): int
    {
        return (int) ($this->kept()[self::key($product, $option, $artwork)]['quantity'] ?? 0);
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
        $lines[self::key($product, $option, $artwork)] = ['product' => $product->id, 'option' => $option, 'quantity' => $quantity] + ($artwork === null ? [] : ['artwork' => $artwork->uuid]);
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
        $this->session->forget([self::KEY, self::DESIGNS]);
    }

    /** @return array<string, array{product: int, option: ?string, quantity: int, artwork?: string}> */
    private function kept(): array
    {
        return (array) $this->session->get(self::KEY, []) + (array) $this->session->get(self::DESIGNS, []);
    }

    /** @param  array<string, array{product: int, option: ?string, quantity: int, artwork?: string}>  $lines */
    private function keep(array $lines): void
    {
        $this->session->put(self::KEY, array_filter($lines, fn (array $line) => ! isset($line['artwork'])));
        $this->session->put(self::DESIGNS, array_filter($lines, fn (array $line) => isset($line['artwork'])));
    }

    /** A plain key: sizes may hold any character, and the key is a form field name. */
    private static function key(Product $product, ?string $option, ?OrderArtwork $artwork = null): string
    {
        return $product->id.'-'.substr(sha1((string) $option), 0, 10).($artwork === null ? '' : '-'.substr(sha1($artwork->uuid), 0, 12));
    }
}
