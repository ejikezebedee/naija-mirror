<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** The buyer's cart, kept in their session: only which products, sizes and how many. Prices are always read fresh. */
final class Cart
{
    public const MAX_LINES = 20;

    public const MAX_QUANTITY = 20;

    private const KEY = 'shop.cart';

    private const VISITOR = 'shop.visitor';

    public function __construct(private readonly Session $session) {}

    /** @return Collection<string, array{product: Product, option: ?string, quantity: int}> only what can still be bought */
    public function lines(): Collection
    {
        $kept = (array) $this->session->get(self::KEY, []);
        $products = Product::query()->onSale()->with('media')->whereKey(array_column($kept, 'product'))->get()->keyBy('id');
        $lines = [];
        foreach ($kept as $key => $line) {
            $product = $products->get($line['product']);
            $option = $line['option'] === null ? null : (string) $line['option'];
            if ($product === null || $product->state() !== Product::ON_SITE || ! $product->hasOption($option)) {
                continue;
            }
            $quantity = min((int) $line['quantity'], $product->most($option));
            if ($quantity > 0) {
                $lines[(string) $key] = ['product' => $product, 'option' => $option, 'quantity' => $quantity];
            }
        }

        return collect($lines);
    }

    /** How many of this line are in the cart now. */
    public function count(Product $product, ?string $option): int
    {
        return (int) ($this->session->get(self::KEY, [])[self::key($product, $option)]['quantity'] ?? 0);
    }

    /** Everything in the cart that can still be bought. */
    public function size(): int
    {
        return (int) $this->lines()->sum('quantity');
    }

    public function isFull(): bool
    {
        return count((array) $this->session->get(self::KEY, [])) >= self::MAX_LINES;
    }

    public function put(Product $product, ?string $option, int $quantity): void
    {
        $lines = (array) $this->session->get(self::KEY, []);
        $lines[self::key($product, $option)] = ['product' => $product->id, 'option' => $option, 'quantity' => $quantity];
        $this->session->put(self::KEY, $lines);
        // Made now and not at the checkout, so two presses at the same moment already share it.
        $this->visitor();
    }

    /** @param  array<string, int>  $quantities  by line; zero takes the line out */
    public function change(array $quantities): void
    {
        $lines = (array) $this->session->get(self::KEY, []);
        foreach ($quantities as $key => $quantity) {
            if (isset($lines[$key])) {
                $lines[$key]['quantity'] = $quantity;
            }
        }
        $this->session->put(self::KEY, array_filter($lines, fn (array $line) => $line['quantity'] > 0));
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
        $this->session->forget(self::KEY);
    }

    /** A plain key: sizes may hold any character, and the key is a form field name. */
    private static function key(Product $product, ?string $option): string
    {
        return $product->id.'-'.substr(sha1((string) $option), 0, 10);
    }
}
