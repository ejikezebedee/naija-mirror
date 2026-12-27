<?php

namespace App\Services\Shop;

use App\Models\Media;
use App\Models\Product;
use App\Models\ProductRecall;
use App\Support\Money;
use App\Support\Rooms;
use App\Support\ShareImage;
use Illuminate\Support\Collection;

/** What other sites show of a product: its picture in a link preview, and Google's shopping list. Only what the product's page says too. */
final class ProductListing
{
    /**
     * The product's own picture for a link preview, or null for the site's card.
     *
     * @param  Collection<string, Media>  $pictures  Product::gallery(), which the page has read already
     */
    public static function shareImage(Product $product, Collection $pictures): ?ShareImage
    {
        $url = $pictures->first()?->url(1200);
        $type = $url === null ? null : ShareImage::rasterType($url);
        if ($url === null || $type === null) {
            return null;
        }
        $made = collect($pictures->first()->variants ?? [])->first(fn (array $v) => str_ends_with((string) parse_url($url, PHP_URL_PATH), $v['path']));

        return new ShareImage($url, $made['width'] ?? null, $made['height'] ?? null, $type, $product->name.($product->isDesign() ? ' (design preview)' : ''));
    }

    /**
     * The list for Google at /shop/feed.xml, at each product's first price.
     *
     * @return list<array<string, string>>
     */
    public static function lines(): array
    {
        $lines = [];
        foreach (Rooms::products() as $product) {
            if (self::why($product, $product->currency) === null) {
                array_push($lines, ...self::of($product, $product->currency));
            }
        }

        return $lines;
    }

    /** Why another site cannot show it, for the owner; null when it can. A drawing of a design is not a real photo. */
    public static function why(Product $product, string $currency): ?string
    {
        return match (true) {
            $product->state() === Product::ELSEWHERE => 'It is sold on another site',
            count(ProductRecall::unsafe($product)) === count($product->options ?: ['']) => 'There is a safety notice about it',
            ! $product->isPosted() => 'It is a download',
            (int) $product->priceIn($currency) <= 0 => 'It has no price in '.(Money::WORLD[$currency] ?? $currency),
            ! in_array($product->state(), [Product::ON_SITE, Product::SOLD_OUT], true) => 'It is not ready to be sold',
            $product->isDesign() => 'The picture shows only a design, not a real photo',
            $product->gallery()->first()?->url(1200) === null => 'It has no real photo',
            // Others want a day for that, and the site never promises one.
            collect(array_keys($product->options ?: ['' => 0]))->every(fn (int|string $size) => $product->comesLater((string) $size)) => 'All of it comes later',
            default => null,
        };
    }

    /**
     * One line for each size, for a product where why() says nothing. A size that comes later, or that a safety notice is about, is left out.
     *
     * @return list<array<string, string>>
     */
    public static function of(Product $product, string $currency): array
    {
        $lines = [];
        $picture = $product->gallery()->values();
        $id = $product->sku ?? 'NM-'.$product->id;
        $unsafe = ProductRecall::unsafe($product);
        foreach (array_keys($product->options ?: ['' => 0]) as $size) {
            $size = (string) $size;
            if ($product->comesLater($size) || in_array($size, $unsafe, true)) {
                continue;
            }
            $lines[] = ['id' => mb_substr($size === '' ? $id : $id.'-'.$size, 0, 50)] + array_filter(['item_group_id' => $size === '' ? '' : mb_substr($id, 0, 50), 'title' => mb_substr($product->name, 0, 150),
                'description' => mb_substr(trim((string) ($product->summary ?? $product->description)) ?: $product->name, 0, 5000), 'link' => $product->url(),
                'image_link' => (string) $picture->first()?->url(1200), 'additional_image_link' => (string) $picture->get(1)?->url(1200),
                'price' => number_format((int) $product->priceIn($currency) / 100, 2, '.', '').' '.$currency, 'availability' => $product->leftOf($size) === 0 ? 'out_of_stock' : 'in_stock',
                'condition' => 'new', 'brand' => (string) config('app.name'), 'gtin' => $size === '' ? (string) $product->barcode : '', 'color' => (string) $product->colour, 'size' => $size], fn (string $value) => $value !== '');
        }

        return $lines;
    }
}
