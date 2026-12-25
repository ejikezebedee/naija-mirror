<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;

/** The products this browser opened, newest first. Only in its own session: nothing is stored about the visitor, and it goes with the session. */
final class LookedAt
{
    private const KEY = 'shop.looked';

    private const MOST = 9;

    public function __construct(private readonly Session $session) {}

    public function add(string $slug): void
    {
        $this->session->put(self::KEY, array_slice(array_values(array_unique([$slug, ...(array) $this->session->get(self::KEY, [])])), 0, self::MOST));
    }

    /**
     * @param  list<int>  $except
     * @return Collection<int, Product>
     */
    public function products(array $except = [], int $most = 4): Collection
    {
        $slugs = (array) $this->session->get(self::KEY, []);
        if ($slugs === [] || ! ShopSwitch::Looked->isOn()) {
            return collect();
        }

        return Product::query()->onSale()->with('media')->whereIn('slug', $slugs)->whereKeyNot($except)->get()->sortBy(fn (Product $p) => array_search($p->slug, $slugs, true))->take($most)->values();
    }

    public function forget(): void
    {
        $this->session->forget(self::KEY);
    }
}
