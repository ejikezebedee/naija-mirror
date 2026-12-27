<?php

namespace App\Services\Shop;

use App\Models\Product;
use App\Models\ShopDiscount;
use App\Support\Money;
use App\Support\Shop;
use App\Support\ShopSwitch;
use Illuminate\Support\Collection;

/**
 * The owner's running discounts that count by themselves, told to buyers with every condition. One with a code is never
 * shown: the owner decides who gets it. App\Services\Shop\Totals alone works out what an order costs.
 */
final class Offers
{
    /** @return Collection<int, ShopDiscount> the ones that began last first */
    public static function running(): Collection
    {
        if (! ShopSwitch::Offers->isOn() || ! ShopSwitch::Discounts->isOn() || ! ShopDiscount::ready() || ! Shop::enabled()) {
            return collect();
        }

        return ShopDiscount::query()->on()->whereNull('code')->latest('id')->get()->filter(fn (ShopDiscount $d) => $d->runs() && ! $d->isUsedUp(null))->values();
    }

    /**
     * @param  iterable<Product>  $products
     * @return array<int, list<ShopDiscount>> by product id; free products have none, and free delivery is not about a product
     */
    public static function of(iterable $products): array
    {
        $running = self::running()->where('kind', '!=', 'delivery');
        $of = [];
        foreach ($running->isEmpty() ? [] : $products as $product) {
            $mine = $product->isFree() || $product->stateShown() !== Product::ON_SITE ? [] : $running->filter(fn (ShopDiscount $d) => $d->isFor($product))->values()->all();
            if ($mine !== []) {
                $of[$product->id] = $mine;
            }
        }

        return $of;
    }

    /** @return list<string> what it takes off, then everything it asks for */
    public static function sentences(ShopDiscount $offer): array
    {
        $what = match ($offer->kind) {
            'percent' => $offer->percent.'% less',
            'amount' => collect($offer->amounts)->map(fn (int $minor, string $code) => Money::label($minor, $code))->join(' or ').' less',
            'delivery' => 'Free usual delivery',
            'buy_get' => 'Buy '.$offer->buy_pieces.' and get '.$offer->get_pieces.($offer->percent === null || $offer->percent === 100 ? ' free' : ' for '.$offer->percent.'% less'),
        };
        $asks = array_filter([
            $offer->min_pieces ? 'From '.$offer->min_pieces.' pieces.' : null,
            $offer->minimum ? 'For orders from '.collect($offer->minimum)->map(fn (int $minor, string $code) => Money::label($minor, $code))->join(' or ').'.' : null,
            $offer->zone === null ? null : ($offer->zone === ShopDiscount::HOME ? 'Only for delivery in Nigeria.' : 'Only for delivery to other countries.'),
            $offer->first_order ? 'Only for your first order.' : null,
            $offer->once ? 'Once for each customer.' : null,
            $offer->products === null && $offer->collections === null ? null : 'For some products only.',
            $offer->ends_at === null ? null : 'Until '.$offer->ends_at->copy()->setTimezone(config('site.display_timezone'))->format('j F Y').'.',
        ]);

        return [$what.'.', ...array_values($asks)];
    }
}
