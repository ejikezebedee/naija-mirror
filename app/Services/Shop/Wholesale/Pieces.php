<?php

namespace App\Services\Shop\Wholesale;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** How many of each size a company wrote down. A box is found by its product and size, never by its place on the page. */
final class Pieces
{
    public const MOST = 10000;

    public const RULES = ['pieces' => ['nullable', 'array', 'max:500'], 'pieces.*' => ['array', 'max:100'], 'pieces.*.*' => ['nullable', 'integer', 'min:0', 'max:'.self::MOST]];

    public const SAYS = ['pieces.*.*.*' => 'Write whole numbers, '.self::MOST.' at most.'];

    /** A size can have any letters, a name in a form cannot. */
    public static function key(string $size): string
    {
        return 's'.substr(sha1($size), 0, 10);
    }

    /** @return list<string> the sizes, or one empty word for a product without sizes */
    public static function sizes(Product $product): array
    {
        return array_map(strval(...), array_keys($product->options ?: ['' => 0]));
    }

    /**
     * @param  array<mixed>  $typed
     * @param  Collection<int, Product>  $products  what may be asked for, by id
     * @return list<array{product: Product, option: ?string, quantity: int}>
     */
    public static function read(array $typed, Collection $products): array
    {
        $picked = [];
        foreach ($typed as $id => $boxes) {
            foreach ((array) $boxes as $key => $many) {
                if ((int) $many === 0) {
                    continue;
                }
                $product = $products->get((int) $id);
                $size = $product === null ? null : collect(self::sizes($product))->first(fn (string $size) => self::key($size) === (string) $key);
                if ($product === null || $size === null) {
                    throw ValidationException::withMessages(['pieces' => 'Something you chose is not sold any more. Load the page again.']);
                }
                $picked[] = ['product' => $product, 'option' => $product->options ? $size : null, 'quantity' => (int) $many];
            }
        }
        if ($picked === []) {
            throw ValidationException::withMessages(['pieces' => 'Write how many pieces you want.']);
        }

        return $picked;
    }
}
