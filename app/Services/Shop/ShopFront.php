<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ProductCollection;
use App\Models\Setting;
use App\Support\ShopSwitch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The top of the shop: the owner's banner and featured products (a setting, so it has a history), then rows the site
 * fills in from what is true: the newest products, and what sold most. Those two wait until the shop has enough to
 * show; in a small shop they would only repeat the list below them.
 */
final class ShopFront
{
    public const KEY = 'shop.front';

    /** Products on show before the site adds rows of its own. */
    private const ENOUGH = 8;

    private const ROW = 4;

    /** Bestsellers are counted over this many days. */
    private const DAYS = 90;

    public function __construct(private readonly ShopFigures $figures) {}

    /** @return array{featured: list<int>, banner: array<string, string|null>|null} what the owner chose */
    public static function chosen(): array
    {
        $kept = Setting::get(self::KEY, []);

        return ['featured' => array_values(array_map('intval', $kept['featured'] ?? [])), 'banner' => $kept['banner'] ?? null];
    }

    /**
     * @param  Collection<int, Product>  $products  everything on show, in the shop's own order
     * @return array{banner: array{title: string, text: string|null, url: string|null}|null, featured: Collection<int, Product>, arrivals: Collection<int, Product>, best: Collection<int, Product>, week: Collection<int, Product>}
     */
    public function rows(Collection $products): array
    {
        $chosen = self::chosen();
        $enough = $products->count() >= self::ENOUGH;
        // A featured product stands above already.
        $rest = $products->whereNotIn('id', $chosen['featured']);
        $sold = $enough && ShopSwitch::Bestsellers->isOn() ? $this->figures->mostSold(now()->subDays(self::DAYS)) : [];
        $best = collect($sold)->map(fn (int $id) => $rest->firstWhere('id', $id))->filter()->take(self::ROW)->values();

        $best = $best->count() === self::ROW ? $best : $products->take(0);
        // Only what does not stand above already, so a small shop is not told the same twice.
        $week = $enough && ShopSwitch::Discover->isOn() ? collect($this->figures->mostSold(now()->subDays(7)))->map(fn (int $id) => $rest->whereNotIn('id', $best->pluck('id'))->firstWhere('id', $id))->filter()->take(self::ROW)->values() : collect();

        return [
            'banner' => $this->banner($chosen['banner'], $products),
            'featured' => $products->whereIn('id', $chosen['featured'])->values(),
            'arrivals' => $enough && ShopSwitch::Arrivals->isOn() ? $rest->sortByDesc('id')->take(self::ROW)->values() : $products->take(0),
            'best' => $best,
            'week' => $week->count() === self::ROW ? $week : $products->take(0),
        ];
    }

    /**
     * @param  array<string, string|null>|null  $banner
     * @param  Collection<int, Product>  $products
     * @return array{title: string, text: string|null, url: string|null}|null
     */
    private function banner(?array $banner, Collection $products): ?array
    {
        if ($banner === null || ($banner['title'] ?? '') === ''
            || (isset($banner['from']) && Carbon::parse($banner['from'], 'UTC')->isFuture())
            || (isset($banner['until']) && Carbon::parse($banner['until'], 'UTC')->isPast())) {
            return null;
        }
        [$kind, $id] = explode(':', $banner['to'] ?? '') + ['', '0'];
        $url = match ($kind) {
            'product' => $products->firstWhere('id', (int) $id)?->url(),
            // A collection without a product on show has no page.
            'collection' => $products->contains('collection_id', (int) $id) ? ProductCollection::query()->find((int) $id)?->url() : null,
            default => null,
        };

        return ['title' => (string) $banner['title'], 'text' => $banner['text'] ?? null, 'url' => $url];
    }
}
