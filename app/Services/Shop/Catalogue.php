<?php

namespace App\Services\Shop;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductParcel;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** What the office needs to keep the products complete: what is missing, and what goes together. */
final class Catalogue
{
    /** Products the owner may choose to go with one. */
    public const MOST_RELATED = 8;

    private static bool $ready = false;

    /** False while a release is under way and the columns are not there yet. */
    public static function ready(): bool
    {
        return self::$ready = self::$ready || (Product::hasCatalogue() && Schema::hasColumn('products', 'wants'));
    }

    public static function open(): bool
    {
        return self::ready() && ShopSwitch::Catalogue->isOn();
    }

    /**
     * The owner's choice first, then its own collection, then its own kind, then the shop's own order.
     *
     * @param  Collection<int, Product>  $others  everything else on show
     * @return Collection<int, Product>
     */
    public static function goesWith(Product $product, Collection $others): Collection
    {
        $chosen = self::open() ? array_flip($product->related ?? []) : [];

        return $others->sortBy(fn (Product $p) => $chosen[$p->id]
            ?? self::MOST_RELATED + ($product->collection_id !== null && $p->collection_id === $product->collection_id ? 0 : ($p->type === $product->type ? 1 : 2)))->take(4)->values();
    }

    /**
     * Every product that is not archived and has a gap. Which facts a product needs is the owner's to know: this only says what is empty.
     *
     * @return Collection<int, array{product: Product, stops: list<string>, waits: list<string>, more: list<string>}>
     */
    public function gaps(): Collection
    {
        $products = Product::query()->whereNull('archived_at')->orderBy('position')->orderByDesc('id')->get();
        $parcels = Tables::ready('product_parcels') ? ProductParcel::query()->whereIn('product_id', $products->modelKeys())->get()->keyBy('product_id') : null;

        return $products->map(fn (Product $p) => ['product' => $p, 'stops' => $p->missing(), 'waits' => $p->waitsFor(), 'more' => $this->empty($p, $parcels)])
            ->filter(fn (array $row) => $row['stops'] !== [] || $row['waits'] !== [] || $row['more'] !== [])->values();
    }

    /**
     * @param  Collection<int, ProductParcel>|null  $parcels  by product, null while parcels are not there yet
     * @return list<string>
     */
    private function empty(Product $p, ?Collection $parcels): array
    {
        $seen = $p->gallery();
        $shirt = $p->type === ProductType::Clothing;
        $parcel = $parcels?->get($p->id);

        return array_keys(array_filter([
            'picture of the front' => ! $seen->has('front'),
            'picture of the back' => $shirt && ! $seen->has('back'),
            'short line' => ! filled($p->summary),
            'text about it' => ! filled($p->description),
            'code' => ! filled($p->sku),
            'colour' => $shirt && ! filled($p->colour),
            'sizes' => $shirt && ! $p->options,
            'size guide' => $shirt && ! $p->size_guide,
            'material' => $shirt && ! filled($p->specs['material'] ?? null),
            'washing and care' => $shirt && ! filled($p->specs['care'] ?? null),
            'who makes it' => $shirt && ! filled($p->specs['maker'] ?? null),
            'where it is made' => $shirt && ! filled($p->specs['origin'] ?? null),
            'its weight' => $parcels !== null && $p->isPosted() && $parcel?->weight_grams === null,
            'what customs ask' => $parcels !== null && $p->isPosted() && (! filled($parcel?->customs_name) || ! filled($parcel->hs_code) || ! filled($parcel->origin_country)),
        ]));
    }
}
