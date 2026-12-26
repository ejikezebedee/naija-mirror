<?php

namespace App\Services\Shop\Channels;

use App\Models\Product;
use App\Models\ShopChannel;
use App\Models\ShopChannelProduct;
use App\Services\Shop\ProductListing;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Rooms;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Support\Collection;

/** Files for other sites. This never connects to one, signs up anywhere or sends anything: it only answers whoever has the address. */
final class Channels
{
    public static function ready(): bool
    {
        return Tables::ready('shop_channel_products');
    }

    public static function isOn(): bool
    {
        return self::ready() && ShopSwitch::Channels->isOn() && Rooms::shopEnabled();
    }

    /** The one the owner set up, or a new one that is off and not saved yet. */
    public static function of(ChannelKind $kind): ShopChannel
    {
        return ShopChannel::query()->with('changes')->where('key', $kind->value)->first() ?? new ShopChannel(['key' => $kind, 'token' => ShopChannel::newToken(), 'currency' => array_key_first(Money::WORLD)]);
    }

    /**
     * Every product on show: its lines in the file, or why it has none.
     *
     * @return Collection<int, array{product: Product, change: ShopChannelProduct|null, why: string|null, lines: list<array<string, string>>}>
     */
    public static function products(ShopChannel $channel): Collection
    {
        /** @var array<int, ShopChannelProduct> $changes */
        $changes = $channel->exists ? $channel->changes->keyBy('product_id')->all() : [];
        $seen = [];

        // Oldest first: when two have the same number, the one that had it first keeps it.
        return Rooms::products()->sortBy('id')->values()->map(function (Product $product) use ($channel, $changes, &$seen): array {
            $change = $changes[$product->id] ?? null;
            $why = $change?->left_out === true ? 'You left it out' : ProductListing::why($product, $channel->currency);
            $lines = $why === null ? ProductListing::of($product, $channel->currency) : [];
            // Two things with one number would become one thing over there.
            if (array_intersect(array_column($lines, 'id'), $seen) !== []) {
                [$why, $lines] = ['Another product has the same number (SKU)', []];
            }
            array_push($seen, ...array_column($lines, 'id'));
            $own = array_filter(['title' => $change->title ?? '', 'description' => $change->description ?? ''], fn (string $words) => $words !== '');

            return ['product' => $product, 'change' => $change, 'why' => $why, 'lines' => array_map(fn (array $line) => $own + $line, $lines)];
        });
    }

    /** @return list<array<string, string>> */
    public static function lines(ShopChannel $channel): array
    {
        return array_values(self::products($channel)->flatMap(fn (array $one) => $one['lines'])->all());
    }

    /**
     * @param  list<array<string, string>>  $lines
     * @param  bool  $person  somebody opens it, so nothing in it may run as a formula in a spreadsheet program
     */
    public static function csv(ChannelKind $kind, array $lines, bool $person): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        fputcsv($out, array_values($kind->columns()), ',', '"', '');
        foreach ($lines as $line) {
            $line['availability'] = str_replace('_', ' ', $line['availability']);
            // One line of the file for each size, also when a description has several.
            $cells = array_map(fn (string $fact) => trim((string) preg_replace('/\s+/u', ' ', $line[$fact] ?? '')), array_keys($kind->columns()));
            // Not for a program at its own address: it runs no formula, and the extra quote would become part of the product's name there.
            fputcsv($out, $person ? array_map(Csv::safe(...), $cells) : $cells, ',', '"', '');
        }
        rewind($out);
        $file = (string) stream_get_contents($out);
        fclose($out);

        return $file;
    }
}
