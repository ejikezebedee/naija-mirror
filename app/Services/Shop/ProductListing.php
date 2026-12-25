<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Support\Rooms;
use App\Support\ShareImage;

/** What other sites show of a product: its picture in a link preview, and Google's shopping list. Only what the product's page says too. */
final class ProductListing
{
    /** The product's own picture for a link preview, or null for the site's card. */
    public static function shareImage(Product $product): ?ShareImage
    {
        $url = $product->gallery()->first()?->url(1200);
        $type = $url === null ? null : ShareImage::rasterType($url);
        if ($url === null || $type === null) {
            return null;
        }
        $made = collect($product->gallery()->first()->variants ?? [])->first(fn (array $v) => str_ends_with((string) parse_url($url, PHP_URL_PATH), $v['path']));

        return new ShareImage($url, $made['width'] ?? null, $made['height'] ?? null, $type, $product->name.($product->isDesign() ? ' (design preview)' : ''));
    }

    /**
     * One line for each size. Left out: what has no real photo (a drawing of a design is not one), no price, is sold on
     * another site, is a download, or comes later (Google wants a day for that, and the site never promises one).
     *
     * @return list<array<string, string>>
     */
    public static function lines(): array
    {
        $lines = [];
        foreach (Rooms::products() as $product) {
            $picture = $product->isDesign() || ! $product->isPosted() || (int) $product->price_minor <= 0 || ! in_array($product->state(), [Product::ON_SITE, Product::SOLD_OUT], true) ? null : $product->gallery()->values();
            if ($picture === null || $picture->first()?->url(1200) === null) {
                continue;
            }
            $id = $product->sku ?? 'NM-'.$product->id;
            foreach (array_keys($product->options ?: ['' => 0]) as $size) {
                $size = (string) $size;
                if ($product->comesLater($size)) {
                    continue;
                }
                $lines[] = array_filter(['id' => mb_substr($size === '' ? $id : $id.'-'.$size, 0, 50), 'item_group_id' => $size === '' ? '' : mb_substr($id, 0, 50), 'title' => mb_substr($product->name, 0, 150),
                    'description' => mb_substr(trim((string) ($product->summary ?? $product->description)) ?: $product->name, 0, 5000), 'link' => $product->url(),
                    'image_link' => (string) $picture->first()->url(1200), 'additional_image_link' => (string) $picture->get(1)?->url(1200),
                    'price' => number_format($product->price_minor / 100, 2, '.', '').' '.$product->currency, 'availability' => $product->leftOf($size) === 0 ? 'out_of_stock' : 'in_stock',
                    'condition' => 'new', 'brand' => (string) config('app.name'), 'gtin' => $size === '' ? (string) $product->barcode : '', 'color' => (string) $product->colour, 'size' => $size], fn (string $value) => $value !== '');
            }
        }

        return $lines;
    }
}
