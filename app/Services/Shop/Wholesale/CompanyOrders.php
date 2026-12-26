<?php

namespace App\Services\Shop\Wholesale;

use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\ShopCompanyOrder;
use App\Models\ShopCompanyPerson;
use App\Models\ShopOrder;
use App\Models\ShopPriceList;
use App\Models\ShopPriceListLine;
use App\Models\ShopQuote;
use App\Models\ShopQuoteLine;
use App\Services\Membership\PaystackRefused;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\ShopCheckout;
use App\Support\Money;
use App\Support\Shop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orders of companies. The price of a piece is the one the owner typed: in the company's list for that many pieces, or in an
 * offer. Everything after that is the usual checkout: stock, delivery price, payment, receipt and invoice.
 *
 * @phpstan-type Picked list<array{product: Product, option: ?string, quantity: int}>
 */
final class CompanyOrders
{
    public function __construct(private readonly ShopCheckout $shop) {}

    /** What a company can ask a price for: everything sent by post that is on show here. @return Collection<int, Product> by id */
    public static function products(): Collection
    {
        return Product::query()->onSale()->whereNull('buy_url')->get()->filter(fn (Product $p) => $p->isPosted())->keyBy('id');
    }

    /**
     * The owner's price for this many pieces of a product, all sizes together.
     *
     * @param  Collection<int, ShopPriceListLine>  $steps  of this product in this currency
     */
    public static function step(Collection $steps, int $quantity): ?ShopPriceListLine
    {
        return $steps->where('from_quantity', '<=', $quantity)->sortByDesc('from_quantity')->first();
    }

    /**
     * @param  Picked  $picked
     * @param  array<string, string>  $delivery
     */
    public function fromList(ShopCompanyPerson $person, array $picked, string $currency, array $delivery, ?string $number, string $visitor, ?string $language = null): ShopOrder
    {
        $list = $person->company->priceList ?? throw ValidationException::withMessages(['pieces' => 'There is no price list for you yet.']);
        $prices = $this->prices($list, $picked, $currency);
        $sum = array_sum(array_map(fn (array $one) => $one['quantity'] * $prices[$one['product']->id], $picked));
        $least = $list->least[$currency] ?? null;
        if ($least !== null && $sum < $least) {
            throw ValidationException::withMessages(['pieces' => 'The smallest order is '.Money::label($least, $currency).'. Yours is '.Money::label($sum, $currency).'.']);
        }

        return $this->place($person, array_map(fn (array $one) => $one + ['unit' => $prices[$one['product']->id]], $picked), $currency, $delivery, $number, $visitor, ['language' => $language]);
    }

    /**
     * @param  Picked  $picked
     * @return array<int, int> by product
     */
    private function prices(ShopPriceList $list, array $picked, string $currency): array
    {
        $many = $prices = [];
        foreach ($picked as $one) {
            $many[$one['product']->id] = ($many[$one['product']->id] ?? 0) + $one['quantity'];
        }
        foreach ($picked as ['product' => $product]) {
            $all = $list->lines->where('product_id', $product->id);
            $steps = $all->where('currency', $currency);
            if ($steps->isEmpty()) {
                throw ValidationException::withMessages($all->isEmpty() ? ['pieces' => 'You have no price for '.$product->name.' yet. Ask us for one.'] : ['currency' => 'There is no price in this currency for '.$product->name.'.']);
            }
            $step = self::step($steps, $many[$product->id]);
            if ($step === null) {
                throw ValidationException::withMessages(['pieces' => $product->name.': '.$steps->min('from_quantity').' pieces or more.']);
            }
            $prices[$product->id] = $step->unit_minor;
        }

        return $prices;
    }

    /** @param  array<string, string>  $delivery */
    public function fromQuote(ShopCompanyPerson $person, ShopQuote $quote, array $delivery, ?string $number, string $visitor, ?string $language = null): ShopOrder
    {
        // Two people at one moment: the offer is ordered once.
        return Cache::lock('shop:quote:'.$quote->id, 60)->block(20, function () use ($person, $quote, $delivery, $number, $visitor, $language): ShopOrder {
            $quote->refresh()->load('lines', 'order');
            if ($quote->order !== null && ($quote->live() !== null || $this->wasPaid($quote->order))) {
                return $quote->order;
            }
            if (! $quote->canBeOrdered()) {
                throw ValidationException::withMessages(['quote' => $quote->status === ShopQuote::OFFERED ? 'This offer is over. Ask us for a new one.' : 'There is no offer to order yet.']);
            }
            $sold = self::products();
            $picked = [];
            foreach ($quote->lines as $line) {
                $product = $sold->get((int) $line->product_id);
                if ($product === null || $line->unit_minor === null) {
                    throw ValidationException::withMessages(['quote' => $line->name.' is not sold any more. Ask us for a new offer.']);
                }
                $picked[] = ['product' => $product, 'option' => $line->option, 'quantity' => $line->quantity, 'unit' => $line->unit_minor];
            }
            $order = $this->place($person, $picked, $quote->currency, $delivery, $number, $visitor, ['language' => $language, 'offer' => $quote->id]);
            $quote->update(['status' => ShopQuote::ORDERED, 'order_id' => $order->id]);

            return $order;
        });
    }

    /** Before a second order for the same offer: a slow payment of the first one may have arrived without a word to us. */
    private function wasPaid(ShopOrder $order): bool
    {
        if ($order->checkout_url === null) {
            // Its payment page never opened.
            return false;
        }
        try {
            return $this->shop->confirm($order);
        } catch (Throwable $e) {
            if ($e instanceof PaystackRefused && $e->isClear()) {
                // An answer too: they know of no such payment.
                return false;
            }
            report($e);
            throw ValidationException::withMessages(['quote' => 'We cannot see now whether your first order was paid. Try again in a few minutes.']);
        }
    }

    /**
     * @param  list<array{product: Product, option: ?string, quantity: int, unit: int}>  $picked
     * @param  array<string, string>  $delivery
     * @param  array{language: ?string, offer?: int}  $more
     */
    private function place(ShopCompanyPerson $person, array $picked, string $currency, array $delivery, ?string $number, string $visitor, array $more): ShopOrder
    {
        /** @var Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}> $lines */
        $lines = collect();
        foreach ($picked as $one) {
            // A copy with the company's price. It is only counted with and never saved.
            $product = clone $one['product'];
            $product->forceFill(['price_minor' => $one['unit'], 'currency' => $currency, 'other_prices' => null]);
            $label = $product->name.($one['option'] === null ? '' : ', '.$one['option']);
            if ($one['unit'] < 1 || $product->state() !== Product::ON_SITE || ! $product->hasOption($one['option'])) {
                throw ValidationException::withMessages(['pieces' => $label.' is not sold now.']);
            }
            $now = $product->room($one['option'])['now'];
            if ($now < $one['quantity']) {
                throw ValidationException::withMessages(['pieces' => $label.': '.($now === 0 ? 'none is left now.' : 'only '.$now.' left now.')]);
            }
            $lines->put($product->id.'-'.$one['option'], ['product' => $product, 'option' => $one['option'], 'quantity' => $one['quantity'], 'artwork' => null, 'later' => 0]);
        }
        $zone = Shop::zone($delivery['country'], $delivery['region'] ?? null);
        if (Shop::chargeCurrency($currency, $lines->pluck('product'), $zone, Load::grams($lines)) !== $currency) {
            throw ValidationException::withMessages(['currency' => 'We cannot deliver there or take a payment in this currency now. Choose another currency, or contact us.']);
        }
        $order = $this->shop->order($lines, $currency, $person->email, $delivery, $visitor, null, ['choices' => ['company' => true], 'billing' => $person->company->billing(), 'number' => $number] + $more);
        ShopCompanyOrder::query()->updateOrCreate(['order_id' => $order->id], ['company_id' => $person->company_id, 'person_id' => $person->id, 'po_number' => $number]);

        return $order;
    }
}
