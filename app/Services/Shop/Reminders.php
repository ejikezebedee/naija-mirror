<?php

namespace App\Services\Shop;

use App\Mail\BasketLeft;
use App\Models\BasketReminder;
use App\Models\CustomerBasket;
use App\Models\NewsletterSubscriber;
use App\Models\Product;
use App\Models\ShopOrder;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** One email about a cart nobody touched for a day. Never a second for the same cart, never two in a week. */
final class Reminders
{
    private const AFTER_HOURS = 24;

    private const NOT_AFTER_DAYS = 7;

    private const PER_RUN = 200;

    public function send(): int
    {
        if (! BasketReminder::open()) {
            return 0;
        }
        $sent = 0;
        $baskets = CustomerBasket::query()->whereBetween('updated_at', [now()->subDays(self::NOT_AFTER_DAYS), now()->subHours(self::AFTER_HOURS)])
            ->whereIn('email_hash', BasketReminder::query()->where(fn ($q) => $q->whereNull('reminded_at')->orWhere('reminded_at', '<', now()->subDays(self::NOT_AFTER_DAYS)))->select('email_hash'))
            ->orderBy('id')->limit(self::PER_RUN)->get();
        foreach ($baskets as $basket) {
            $reminder = BasketReminder::of($basket->email_hash);
            $names = $this->names($basket);
            if ($reminder === null || $names === [] || $this->isDone($basket, $reminder)) {
                continue;
            }
            // Written down first: better no email than two.
            $mine = BasketReminder::query()->whereKey($reminder->id)->where(fn ($q) => $reminder->reminded_at === null ? $q->whereNull('reminded_at') : $q->where('reminded_at', $reminder->reminded_at))->update(['reminded_at' => now()]);
            if ($mine !== 1) {
                continue;
            }
            try {
                Mail::to($reminder->email)->send(new BasketLeft($reminder, $names));
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /** Bought meanwhile, told already, or no emails from us wanted any more. */
    private function isDone(CustomerBasket $basket, BasketReminder $reminder): bool
    {
        return $reminder->reminded_at?->gte($basket->updated_at)
            || ShopOrder::query()->where('email_hash', $basket->email_hash)->where('status', '!=', ShopOrder::PENDING)->where('created_at', '>=', $basket->updated_at)->exists()
            || NewsletterSubscriber::query()->where('email', $reminder->email)->where('status', 'unsubscribed')->where('unsubscribed_at', '>', $reminder->consented_at)->exists();
    }

    /** @return list<string> what is in the cart and can still be bought */
    private function names(CustomerBasket $basket): array
    {
        $products = Product::query()->onSale()->whereKey(array_column($basket->lines, 'product'))->get()->keyBy('id');
        $names = [];
        foreach ($basket->lines as $line) {
            $product = $products->get($line['product']);
            if ($product !== null && $product->state() === Product::ON_SITE && $product->hasOption($line['option']) && ($product->leftOf($line['option']) !== 0 || $product->comesLater($line['option']))) {
                $names[] = $product->name.($line['option'] === null ? '' : ', '.$line['option']).($line['quantity'] > 1 ? ' × '.$line['quantity'] : '');
            }
        }

        return $names;
    }
}
