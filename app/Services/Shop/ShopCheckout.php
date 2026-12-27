<?php

namespace App\Services\Shop;

use App\Jobs\MakePrintFiles;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\CustomerBasket;
use App\Models\OrderArtwork;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockHold;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Membership\PaystackGateway;
use App\Services\Shop\Files\FileRights;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\Payments\Companies;
use App\Services\Shop\Shipping\Load;
use App\Services\Shop\Returns\Claims;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\Shipping\Zones;
use App\Services\Shop\Suppliers\Supply;
use App\Support\Phrases;
use App\Support\Shop;
use App\Support\ShopOffice;
use App\Support\ShopSwitch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

/** The one place shop orders are written. An order counts as paid only after this server asked the payment company. */
final class ShopCheckout
{
    private const REFERENCE = Attempts::REFERENCE;

    public const FREE = 'free';

    /** How long pieces are kept for somebody who is on the payment page. */
    public const HOLD_MINUTES = 30;

    /** How often pieces are kept for one visitor, and for one email address, in HOLD_HOURS. Then they still pay, unkept. */
    public const HOLDS_PER_VISITOR = 5;

    public const HOLD_HOURS = 6;

    /** In the order's own words, so whoever packs it always reads it. */
    public const OWN = ', own design';

    public function __construct(private readonly PaystackGateway $paystack, private readonly CommentGuard $guard, private readonly ContentCache $cache, private readonly Stock $stock, private readonly Totals $totals, private readonly Attempts $attempts, private readonly Parcels $parcels) {}

    public static function owns(string $reference): bool
    {
        return str_starts_with($reference, self::REFERENCE);
    }

    /**
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>  $lines
     * @param  array<string, string>|null  $delivery  name, address and country, when something is sent by post
     * @param  string  $visitor  Cart::visitor(). The same visitor sending the same cart again gets the same order;
     *                           nobody else ever does, because an order's page gives its downloads.
     * @param  int|null  $before  the same visitor's earlier order, whose pieces are held for them
     * @param  array{choices?: array{method?: array<string, string>, wrap?: bool, code?: ?string, points?: bool, link?: ?string, place?: array{country: string, region: string}, collect?: ?string, company?: bool}, gift_message?: ?string, billing?: ?array<string, string>, country?: ?string, account?: ?string, partner?: ?string, language?: ?string, wish?: string, number?: ?string, offer?: int}  $more  a company's own number and its offer only tell two orders apart
     */
    public function order(Collection $lines, string $chosen, string $email, ?array $delivery, string $visitor, ?int $before = null, array $more = []): ShopOrder
    {
        return Cache::lock('shop:order:'.hash('sha256', $visitor), 60)->block(20, fn (): ShopOrder => $this->place($lines, $chosen, $email, $delivery, $visitor, $before, $more));
    }

    /**
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>  $lines
     * @param  array<string, string>|null  $delivery
     * @param  array{choices?: array{method?: array<string, string>, wrap?: bool, code?: ?string, points?: bool, link?: ?string, place?: array{country: string, region: string}, collect?: ?string, company?: bool}, gift_message?: ?string, billing?: ?array<string, string>, country?: ?string, account?: ?string, partner?: ?string, language?: ?string, wish?: string, number?: ?string, offer?: int}  $more
     */
    private function place(Collection $lines, string $chosen, string $email, ?array $delivery, string $visitor, ?int $before, array $more): ShopOrder
    {
        $notes = $this->laterNotes($lines, $before);
        $products = $lines->pluck('product');
        $point = Zones::points()[$more['choices']['collect'] ?? ''] ?? null;
        if ($delivery !== null && isset($more['choices']['collect']) && $point === null) {
            throw ValidationException::withMessages(['collect' => 'You cannot collect it there any more. Choose again.']);
        }
        $zone = $delivery === null ? null : ($point === null ? Shop::zone($delivery['country'], $delivery['region'] ?? null) : $more['choices']['collect']);
        if ($delivery !== null && ($no = $products->first(fn (Product $p) => $p->isPosted() && $p->said()?->goesTo($delivery['country']) === false)) !== null) {
            throw ValidationException::withMessages(['country' => 'We do not send '.$no->name.' to this country. Take it out of your cart, or choose another address.']);
        }
        $currency = Shop::chargeCurrency($chosen, $products, $zone, Load::grams($lines));
        if ($currency === null || $lines->isEmpty()) {
            throw new LogicException('This cart cannot be paid.');
        }
        $buyer = $this->guard->emailHash($email);

        $fingerprint = $same = null;
        if (Stock::ready()) {
            $cart = $lines->map(fn (array $line) => [$line['product']->id, $line['option'], $line['quantity'], $line['product']->name, $line['product']->priceIn($currency), ...(isset($line['artwork']) ? [$line['artwork']->uuid] : [])])->values()->all();
            $cart = $notes === [] ? $cart : [$cart, array_values($notes)];
            $fingerprint = hash_hmac('sha256', (string) json_encode([$visitor, $cart, $currency, trim($email), $delivery, Shop::gateway()?->key(), $more]), (string) config('app.key'));
            $same = ShopOrder::query()->where('fingerprint', $fingerprint)->latest('id')->first();
            if ($same?->provider === self::FREE) {
                // It is finished at once, so for a moment the finished one also counts as "the same".
                if ($same->canBePaid()) {
                    $this->markPaid($same, self::FREE.'-'.$same->uuid);

                    return $same;
                }
                if ($same->isPaid() && $same->created_at->gt(now()->subMinutes(2))) {
                    return $same;
                }
            }
        }
        // Only now: a second press on a finished free order must not find its own code used up, nor one on an open order its own points.
        $own = $same?->canBePaid() && ! $this->attempts->isOver($same) ? $same->id : null;
        // Only the account whose address this is can pay with its points.
        $points = ($more['choices']['points'] ?? false) && ($more['account'] ?? null) === $buyer;
        $can = $points ? Loyalty::available($buyer, $own) : 0;
        if ($points && $can === 0 && Loyalty::held($buyer)) {
            throw ValidationException::withMessages(['points' => 'Your points are kept for another order whose payment page you opened. Pay for that one, or order without points. If its payment fails, you get them back.']);
        }
        $quote = $this->totals->of($lines, $currency, $zone, $more['choices'] ?? [], $buyer, array_filter([$before]), $can, $delivery['country'] ?? null, $more['account'] ?? null, $own);
        $extra = Shop::keepsMore() ? $this->extra($quote, $delivery['country'] ?? $more['country'] ?? null, $more) + Promises::columns($quote, $more, $buyer) : [];
        $extra += $delivery === null || $point === null ? [] : ['pickup' => ['name' => $point['name'], 'address' => $point['address'], 'hours' => $point['hours']]];
        // Written only for a language our emails know, so nothing else asks the table about it.
        $extra += in_array($more['language'] ?? null, Phrases::MAIL, true) && Schema::hasColumn('shop_orders', 'language') ? ['language' => $more['language']] : [];
        $extra += isset($more['wish']) ? ['download_wish' => $more['wish'], 'download_wish_at' => now()] : [];
        $quote->check();
        if ($same !== null && $same->provider !== self::FREE) {
            // The same cart can cost something else by now, when a discount or a delivery price changed.
            $costs = ['delivery_minor' => $quote->delivery, 'amount_minor' => $quote->total()] + array_diff_key($extra, ['gift_message' => 1, 'billing' => 1, 'language' => 1, 'download_wish' => 1, 'download_wish_at' => 1]);
            if ($same->only(array_keys($costs)) == $costs && $same->canBePaid() && ! $this->attempts->isOver($same) && ! ($same->checkout_url === null && $same->events()->where('event', 'pay_failed')->exists())) {
                // Not one whose payment page failed to open: Paystack may know its number already and refuse it for ever.
                return $same;
            }
        }

        $order = DB::transaction(function () use ($lines, $currency, $quote, $extra, $buyer, $before, $email, $delivery, $fingerprint, $notes): ShopOrder {
            // Nothing is paid for a free order, so the limit of its discounts is held here and not at the payment page.
            if ($quote->total() === 0 && ($quote->counted !== [] || $quote->points > 0)) {
                $locked = Promises::lock($quote->discountIds(), $quote->points > 0 ? $buyer : null);
                if (($elsewhere = Promises::elsewhere($locked, $buyer)) !== null) {
                    throw ValidationException::withMessages(['code' => $elsewhere]);
                }
                if (! Promises::good($locked, $quote->discountIds(), $buyer, array_filter([$before]), $quote->points)) {
                    throw ValidationException::withMessages(['code' => 'The discount '.($extra['discount_name'] ?? 'with your points').' is no longer valid.']);
                }
                $extra['discount_until'] = now()->addMinutes(self::HOLD_MINUTES);
            }
            // Held until the order is written, so nothing deletes an approved design meanwhile (Studio::deleteArtwork).
            $designs = $lines->pluck('artwork')->filter()->pluck('id')->unique()->sort();
            if ($designs->isNotEmpty() && OrderArtwork::query()->whereKey($designs->values()->all())->lockForUpdate()->count() < $designs->count()) {
                throw ValidationException::withMessages(['cart' => 'One of your designs is no longer here. Open it and approve it again.']);
            }
            $order = ShopOrder::query()->create(($fingerprint === null ? [] : ['fingerprint' => $fingerprint]) + $extra + ['uuid' => (string) Str::uuid(), 'currency' => $currency, 'items_minor' => $quote->items, 'delivery_minor' => $quote->delivery,
                'amount_minor' => $quote->total(), 'email' => trim($email), 'email_hash' => $buyer, 'needs_delivery' => $delivery !== null,
                'delivery' => $delivery, 'provider' => $quote->total() === 0 ? self::FREE : (Shop::gateway()?->key() ?? throw new LogicException('No payment company is connected.'))]);
            // In the order in which markPaid() locks them, so an order and a payment never wait for each other.
            foreach ($lines->sortBy(fn (array $line) => $line['product']->id) as $key => $line) {
                $code = $fingerprint === null ? [] : ['sku' => $line['product']->variants()->where('option', (string) $line['option'])->value('sku')];
                $code += isset($line['artwork']) ? ['artwork_id' => $line['artwork']->id] : [];
                $code += isset($notes[$key]) ? ['later_note' => $notes[$key]] : [];
                $order->items()->create($code + ['product_id' => $line['product']->id, 'name' => $line['product']->name.(isset($line['artwork']) ? self::OWN : ''), 'option' => $line['option'],
                    'quantity' => $line['quantity'], 'unit_minor' => (int) $line['product']->priceIn($currency)]);
            }
            app(FileRights::class)->promise($order);
            Promises::write($order, $quote);
            if ($quote->total() === 0 && $quote->points > 0) {
                Loyalty::hold($order);
            }
            $order->note('placed');

            return $order;
        });
        if ($order->provider === self::FREE) {
            $this->markPaid($order, self::FREE.'-'.$order->uuid);
        }

        return $order;
    }

    /**
     * What an order keeps besides its products and the delivery price.
     *
     * @param  array{gift_message?: ?string, billing?: ?array<string, string>}  $more
     * @return array<string, mixed>
     */
    private function extra(Quote $quote, ?string $country, array $more): array
    {
        $rate = Shop::taxes()[$country ?? ''] ?? null;

        // A free order sends its receipt at once to an address nobody checked, so no text of the sender goes with it.
        $billing = $quote->total() === 0 ? null : ($more['billing'] ?? null);

        return ['discount_id' => $quote->discount?->id, 'discount_name' => $quote->counted === [] ? null : mb_substr(collect($quote->counted)->map(fn (array $one) => $one[0]->label())->join(' + '), 0, 80), 'discount_minor' => $quote->off, 'delivery_method' => $quote->method, 'delivery_days' => $quote->days,
            'wrap_minor' => $quote->wrap, 'gift_message' => $more['gift_message'] ?? null, 'billing' => $billing,
            'tax_minor' => $rate === null ? null : Totals::taxIn($quote->total(), $rate), 'tax_rate' => $rate, 'tax_country' => $rate === null ? null : $country];
    }

    /**
     * What the buyer reads about lines that are not all there now, by line. It stays with the order.
     *
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>  $lines
     * @return array<string, string>
     */
    private function laterNotes(Collection $lines, ?int $before): array
    {
        $notes = $used = [];
        foreach ($lines as $key => $line) {
            $later = $line['product']->later();
            $same = $line['product']->id.'-'.$line['option'];
            $used[$same] = ($used[$same] ?? 0) + $line['quantity'];
            if ($later !== null && $used[$same] > $line['product']->room($line['option'], $before)['now']) {
                $notes[(string) $key] = Product::LATER[$later['kind']].': '.$later['note'];
            }
        }

        return $notes;
    }

    /** Where the buyer goes to pay, or null when this order cannot be paid now. */
    public function payUrl(ShopOrder $order): ?string
    {
        if (! $order->canBePaid() || ! Shop::enabled() || Shop::gateway()?->key() !== $order->provider) {
            return null;
        }

        return $order->provider === PaystackGateway::KEY ? route('shop.pay', $order->uuid)
            : URL::temporarySignedRoute('shop.practice', now()->addHours(2), ['order' => $order->uuid]);
    }

    /**
     * Paystack's page for this order. Opening it twice gives the same payment, so it can never charge twice. Only after
     * Paystack says that payment failed does the buyer get a new one (Attempts).
     */
    public function checkout(ShopOrder $order): string
    {
        return Cache::lock('shop:checkout:'.$order->id, 60)->block(20, function () use ($order): string {
            $order->refresh();
            if (Attempts::ready()) {
                // Asking takes a moment, in which a notice can pay the order: so it is read again, before and after a page opens.
                $declined = $this->areDeclined($order);
                $there = route('shop.order', $order->uuid);
                if (! $order->refresh()->canBePaid()) {
                    return $there;
                }
                try {
                    $page = $this->attempts->page($order, $declined, fn (string $event) => $order->note($event));
                } catch (Throwable $e) {
                    // Nobody has the address of a page, or every page they have failed. So nobody can pay there.
                    if ($declined || $this->attempts->shown($order)->isEmpty()) {
                        rescue(fn () => $this->close($order));
                    }
                    throw $e;
                }

                return $order->fresh()?->canBePaid() === true ? $page : $there;
            }
            if ($order->checkout_url === null) {
                try {
                    $url = $this->paystack->start(['email' => mb_strtolower($order->email), 'amount' => $order->amount_minor,
                        'currency' => $order->currency, 'reference' => self::REFERENCE.$order->uuid, 'callback_url' => route('shop.paid', $order->uuid)]);
                } catch (Throwable $e) {
                    $order->note('pay_failed');
                    // Nobody has the address of a page, so nobody can pay there.
                    rescue(fn () => $this->close($order));
                    throw $e;
                }
                $order->update(['checkout_url' => $url]);
                $order->note('pay_opened');
            }

            return (string) $order->checkout_url;
        });
    }

    /**
     * Asks about the pages the buyer saw, before another one opens. True only when each of them is declined by an answer that
     * came just now: what was written down earlier does not count, because the buyer can still pay on an old page. A payment
     * that is found is recorded.
     */
    private function areDeclined(ShopOrder $order): bool
    {
        $shown = $this->attempts->shown($order);
        foreach ($shown as $try) {
            try {
                if ($this->attempts->ask($try)) {
                    $this->markPaid($order, $try->reference);

                    return false;
                }
            } catch (Throwable) {
                // Kept with the payment (PaymentAttempt::PROBLEMS) and asked again every hour.
                return false;
            }
            if ($try->state !== PaymentAttempt::FAILED) {
                return false;
            }
        }

        return $shown->isNotEmpty();
    }

    /**
     * Keeps the pieces of an order for the buyer while they pay, so nobody else pays for the same ones.
     *
     * @param  int|null  $before  the same visitor's earlier order: what was held for it is free again
     * @param  bool  $keep  false for a visitor who had too many pieces kept already
     * @return string|null why it cannot be paid now, in words for the buyer
     */
    public function hold(ShopOrder $order, ?int $before = null, bool $keep = true): ?string
    {
        $gone = 'Something in this order is no longer available. Nothing was charged. Please start a new order.';
        if (! Stock::hasBook()) {
            return $this->inStock($order) ? null : $gone;
        }
        // Read before the transaction, for they never change: inside it the first reads must be the locks (Stock::record()).
        $items = $order->items()->orderBy('product_id')->orderBy('id')->get();
        $promised = Promises::of($order);
        $counts = $promised !== [] || $order->points_used > 0;

        try {
            $hold = fn () => DB::transaction(function () use ($order, $before, $items, $promised, $counts, $gone, $keep): void {
                // Both orders first, and in one go: a payment that comes in for the earlier one never waits crosswise.
                $orders = ShopOrder::query()->whereKey(array_filter([$order->id, $before]))->orderBy('id')->lockForUpdate()->get();
                if ($orders->find($order->id)?->canBePaid() !== true) {
                    throw new \DomainException($gone);
                }
                // Always before the products, and asked after them: only then does this look at the newest orders.
                $locked = Promises::lock($promised, $order->points_used > 0 ? $order->email_hash : null);
                $products = $this->lockProducts($items);
                if (($elsewhere = Promises::elsewhere($locked, $order->email_hash, $order->id)) !== null) {
                    throw new \DomainException($elsewhere);
                }
                if (! Promises::good($locked, $promised, $order->email_hash, array_filter([$order->id, $before]), (int) $order->points_used, $order->id)) {
                    throw new \DomainException('The discount '.($order->discount_name ?? 'with your points').' is no longer valid. Nothing was charged. Please order again from your cart.');
                }
                if ($before !== null) {
                    $this->free($before);
                    if (Shop::keepsMore()) {
                        // Frees a code with a limit for all buyers. What is for one order of a buyer, and points, stay with the earlier order: it can still be paid.
                        ShopOrder::query()->whereKey($before)->where('status', ShopOrder::PENDING)->whereNotNull('checkout_url')->update(['discount_until' => null]);
                    }
                }
                $holds = [];
                // A plain shirt and an own design of the same size are two lines of one stock.
                foreach ($items->groupBy(fn (ShopOrderItem $item) => $item->product_id.'-'.$item->option) as $same) {
                    /** @var ShopOrderItem $item */
                    $item = $same->first();
                    $product = $products->get($item->product_id);
                    if ($product === null || ! $product->published || ! $product->hasOption($item->option)) {
                        throw new \DomainException($gone);
                    }
                    $quantity = (int) $same->sum('quantity');
                    $room = $product->room($item->option, $order->id);
                    $short = max(0, $quantity - $room['now']);
                    // Only a buyer who read that it comes later may pay for a later piece.
                    if ($short > 0 && ($short > $room['later'] || $same->every(fn (ShopOrderItem $one) => $one->later_note === null))) {
                        throw new \DomainException((int) $product->leftOf($item->option) >= $quantity
                            ? 'Someone else is paying for the last one now. Nothing was charged. Try again in half an hour: if they do not pay, it is yours.' : $gone);
                    }
                    $holds[] = ['product_id' => $product->id, 'option' => (string) $item->option, 'quantity' => $quantity - $short, 'later' => $short];
                }
                // Counted even when no pieces are kept: otherwise a code could be used without limit.
                if ($counts) {
                    ShopOrder::query()->whereKey($order->id)->update(['discount_until' => now()->addMinutes(self::HOLD_MINUTES)] + (Loyalty::ready() ? ['pay_closed_at' => null] : []));
                }
                if ($order->points_used > 0) {
                    Loyalty::hold($order);
                }
                if (! $keep) {
                    return;
                }
                $this->free($order->id);
                foreach (ShopSwitch::Holds->isOn() ? $holds : [] as $hold) {
                    StockHold::query()->create($hold + ['order_id' => $order->id, 'until' => now()->addMinutes(self::HOLD_MINUTES)]);
                }
            }, 3);
            // One after the other for each buyer, so two orders with different first-order discounts see each other.
            $counts ? Cache::lock('shop:buyer:'.$order->email_hash, 60)->block(20, $hold) : $hold();
        } catch (\DomainException $no) {
            // Everything is as it was, also what was held for the order before.
            return $no->getMessage();
        }

        return null;
    }

    /**
     * By their own numbers: a delete that finds nothing would lock a gap in the table, and two buyers of different things
     * could then stop each other.
     */
    private function free(int $order): void
    {
        $held = StockHold::query()->where('order_id', $order)->pluck('id')->all();
        if ($held !== []) {
            StockHold::query()->whereKey($held)->delete();
        }
    }

    /**
     * Always in the same order, so two orders never wait for each other.
     *
     * @param  Collection<int, ShopOrderItem>  $items
     * @return Collection<int, Product>
     */
    private function lockProducts(Collection $items): Collection
    {
        return Product::query()->whereKey($items->pluck('product_id')->filter()->unique()->values()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** Whether everything in an unpaid order is still there to sell. */
    private function inStock(ShopOrder $order): bool
    {
        // A plain shirt and an own design of the same size are two lines of one stock.
        return $order->items()->with('product')->get()->groupBy(fn (ShopOrderItem $item) => $item->product_id.'-'.$item->option)->every(function (Collection $same): bool {
            $item = $same->first();

            return $item?->product !== null && $item->product->published && $item->product->hasOption($item->option)
                && $item->product->most($item->option) >= $same->sum('quantity');
        });
    }

    /** Asks Paystack whether this order was paid, and records it. Safe to call any number of times. */
    public function confirm(ShopOrder $order): bool
    {
        if ($order->status !== ShopOrder::PENDING) {
            return $order->isPaid();
        }
        if (Attempts::ready()) {
            $problem = null;
            foreach ($this->attempts->toAsk($order) as $try) {
                try {
                    if ($this->attempts->ask($try)) {
                        $this->markPaid($order, $try->reference);

                        return true;
                    }
                } catch (Throwable $e) {
                    // One without an answer must not hide another that was paid.
                    $problem ??= $e;
                }
            }

            if ($problem !== null) {
                throw $problem;
            }
            // Not in the first half hour: the buyer may be trying again, on the same page or on a new one. Without new tries it is over now.
            if (($order->discount_until?->isFuture() !== true || $this->attempts->isOver($order)) && $this->attempts->haveFailed($order)) {
                $this->close($order, 'pay_closed');
            }

            return false;
        }
        $reference = self::REFERENCE.$order->uuid;
        if ($this->paystack->verified($reference, $order->amount_minor, $order->currency) === null) {
            // Not in the first half hour: the buyer may be trying again with another card on the same page.
            if ($this->paystack->cannotSucceed($reference) && $order->discount_until?->isFuture() !== true) {
                $this->close($order, 'pay_closed');
            }

            return false;
        }
        $this->markPaid($order, $reference);

        return true;
    }

    /**
     * This payment cannot succeed: its points go back to the buyer, and a discount for one order can be used for another one.
     * If it is paid after all, markPaid() takes the points again or tells the staff that they are gone.
     */
    private function close(ShopOrder $order, ?string $event = null): void
    {
        if (! Loyalty::ready() || ($order->discount_id === null && $order->points_used === 0)) {
            return;
        }
        DB::transaction(function () use ($order, $event): void {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->first();
            if ($locked?->status !== ShopOrder::PENDING || $locked->pay_closed_at !== null) {
                return;
            }
            Loyalty::release($locked);
            $locked->update(['discount_until' => null, 'pay_closed_at' => now()]);
            if ($event !== null) {
                $locked->note($event);
            }
        }, 3);
    }

    /** Orders whose payment page never opened, because the server stopped between keeping the points and opening it. */
    public function closeUnopened(): void
    {
        if (Loyalty::ready()) {
            ShopOrder::query()->where('status', ShopOrder::PENDING)->whereNull('checkout_url')->whereNull('pay_closed_at')->where('discount_until', '<=', now())->lazyById(100)->each(fn (ShopOrder $order) => $this->close($order));
        }
    }

    /** Paystack reported a payment with one of the shop's references. */
    public function charged(string $reference): void
    {
        if (Attempts::ready()) {
            $try = $this->attempts->find(PaystackGateway::KEY, $reference)
                ?? throw new RuntimeException('Paystack reports a payment for a shop order that does not exist: '.PaystackGateway::named($reference));
            if (! $try->hasMoney() && ! $this->settle($try)) {
                throw new RuntimeException('A shop payment is not confirmed yet.');
            }

            return;
        }
        $order = ShopOrder::query()->where('provider', PaystackGateway::KEY)->where('uuid', Str::after($reference, self::REFERENCE))->first();
        if ($order === null) {
            // Money without an order must be seen: the failed job shows it to the newsroom's technical checks.
            throw new RuntimeException('Paystack reports a payment for a shop order that does not exist: '.PaystackGateway::named($reference));
        }
        if ($order->status === ShopOrder::PENDING && ! $this->confirm($order)) {
            throw new RuntimeException('A shop payment is not confirmed yet.');
        }
    }

    /** Asks about this one payment and records it: it pays the order, or it came on top of one that did. */
    public function settle(PaymentAttempt $try): bool
    {
        if (! $this->attempts->ask($try)) {
            return false;
        }
        $this->markPaid($try->order, $try->reference);

        return true;
    }

    /**
     * Payments left open when their order was paid another way: if one is paid after all, somebody has to give it back. They are
     * looked at for so many days, and after a long outage also for so many days after we heard that the order was paid.
     *
     * @return int how many got no answer
     */
    public function lookForExtra(int $days): int
    {
        $failed = 0;
        $tries = PaymentAttempt::query()->with('order')->whereIn('state', [PaymentAttempt::OPEN, PaymentAttempt::FAILED])->whereNotNull('page')->where('created_at', '<=', now()->subMinutes(5))
            ->whereHas('order', fn ($q) => $q->where('status', '!=', ShopOrder::PENDING))
            ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays($days))->orWhereHas('order', fn ($q) => $q->where('paid_at', '>=', now()->subDays($days))));
        foreach ($tries->lazyById(100) as $try) {
            try {
                if (Companies::of($try->provider)?->isActive()) {
                    $this->settle($try);
                }
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed;
    }

    /** Counts once however often it is called: the order is locked and only a pending one is paid. */
    public function markPaid(ShopOrder $order, string $reference): void
    {
        // Read before the transaction, for they never change: inside it the first reads must be the locks (Stock::record()).
        $items = $order->items()->orderBy('product_id')->orderBy('id')->get();
        // The office made a replacement itself.
        $tell = ShopOffice::email() !== null && $order->replaces() === null;
        $due = $tell && self::remembersOffice() ? ['office_due_at' => now()] : [];
        $extra = false;
        $paid = DB::transaction(function () use ($order, $reference, $items, $due, &$extra): bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ShopOrder::PENDING) {
                $extra = Attempts::ready() && $this->attempts->extra($locked, $reference);
                if ($extra) {
                    $locked->note('paid_twice');
                }

                return false;
            }
            $oversold = $gone = false;
            // The customer first, then the products, as in hold().
            Promises::lock([], $locked->points_used > 0 ? $locked->email_hash : null);
            $products = $this->lockProducts($items);
            if ($locked->points_used > 0) {
                History::write(function () use ($locked, &$gone): void {
                    $gone = ! Loyalty::take($locked);
                });
            }
            $own = Stock::hasBook() ? StockHold::query()->where('order_id', $order->id)->where('until', '>', now())->get()->mapWithKeys(fn (StockHold $h) => [$h->product_id.'-'.$h->option => $h->quantity])->all() : [];
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                if ($product === null) {
                    $oversold = true;

                    continue;
                }
                $this->stock->record($product, 'correction');
                $missing = $this->take($product, $item, $locked, $own);
                $oversold = $oversold || ($missing > 0 && $item->later_note === null);
                $this->stock->record($product, 'sale', $locked);
            }
            if (Stock::hasBook()) {
                $this->free($order->id);
            }
            if (Attempts::ready() && Companies::of($locked->provider) !== null) {
                $this->attempts->paid($locked, $reference);
            }
            $locked->update(['status' => ShopOrder::PAID, 'provider_reference' => $reference, 'paid_at' => now(), 'oversold' => $oversold] + ($gone ? ['points_short' => true] : []) + $due);
            $locked->note('paid');
            if ($gone) {
                $locked->note('points_gone');
            }
            if ($oversold) {
                $locked->note('short');
            }

            return true;
        }, 3);
        $order->refresh();
        if ($extra) {
            $this->attempts->alert($order, 'This order was paid twice. Open it and give the second payment back.');
        }
        if (! $paid) {
            return;
        }
        // After the payment is recorded: a failed email never undoes it, and resendReceipts() tries again.
        $this->cache->bump();
        rescue(fn () => $this->makePrintFiles($items));
        rescue(fn () => $this->sendReceipt($order));
        if ($tell) {
            rescue(fn () => $this->tellOffice($order));
        }
    }

    /** False between the start of a new release and its database change: the office is then told once, as before. */
    private static function remembersOffice(): bool
    {
        return Schema::hasColumn('shop_orders', 'office_told_at');
    }

    private function tellOffice(ShopOrder $order): void
    {
        $to = ShopOffice::email();
        if ($to !== null && $this->mail($to, new ShopOrderAlert($order)) && $order->office_due_at !== null) {
            $order->update(['office_told_at' => now()]);
        }
    }

    /**
     * Takes a paid line from the stock. Pieces held for others or owed to them stay; what is then missing is owed to this
     * buyer, and new stock goes to them first.
     *
     * @param  array<string, int>  $own  what is still held for this order, by size
     */
    private function take(Product $product, ShopOrderItem $item, ShopOrder $order, array &$own): int
    {
        $wanted = $item->quantity;
        $key = $product->id.'-'.$item->option;
        if (Stock::hasBook() && $product->hasOption($item->option) && ($left = $product->options ? $product->options[(string) $item->option] : $product->stock) !== null) {
            $promised = Stock::promised($product->id, (string) $item->option, $order->id);
            $wanted = min($wanted, max(0, $left - $promised['held'] - $promised['owed'], min($left, $own[$key] ?? 0)));
        }
        $missing = $item->quantity - $wanted + $product->takeFromStock($item->option, $wanted);
        $own[$key] = max(0, ($own[$key] ?? 0) - $wanted);
        if ($missing > 0 && Stock::hasBook() && $product->isPosted()) {
            ShopOrderItem::query()->whereKey($item->id)->update(['owed' => $missing]);
        }

        return $missing;
    }

    /**
     * Puts pieces of an order into the stock or takes them out. The order is locked already.
     *
     * @param  Collection<int, ShopOrderItem>  $items  read before the transaction
     * @param  callable(ShopOrderItem): int  $change
     */
    private function changeStock(ShopOrder $order, Collection $items, string $reason, callable $change, ?User $user): void
    {
        $this->stock->change($order, $items, $reason, $change, $user);
    }

    /**
     * The parcel is on its way. The buyer is told once; a later change only corrects the tracking number.
     *
     * @return bool|null false when the email did not leave; null when nothing was done, because there is nothing to send
     */
    public function markSent(ShopOrder $order, ?string $tracking, ?User $user = null): ?bool
    {
        if (Parcels::ready()) {
            return $this->parcels->sendRest($order, $tracking, $user);
        }
        $owed = Stock::hasBook() ? $order->items()->where('owed', '>', 0)->orderBy('product_id')->orderBy('id')->get() : collect();
        $event = DB::transaction(function () use ($order, $tracking, $user, $owed): ?string {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPaid() || ! $locked->needs_delivery) {
                return null;
            }
            $event = $locked->toSend() ? 'sent' : 'tracking';
            $changed = $event === 'sent' || $locked->tracking !== $tracking;
            if ($event === 'sent' && $owed->isNotEmpty()) {
                // These were not there when the buyer paid; they leave the stock now.
                $this->changeStock($locked, $owed, 'owed', fn (ShopOrderItem $item) => -$item->owed, $user);
                ShopOrderItem::query()->whereKey($owed->pluck('id')->all())->update(['owed' => 0]);
            }
            $locked->update(['sent_at' => $locked->sent_at ?? now(), 'tracking' => $tracking]);
            if ($changed) {
                $locked->note($event, $user);
            }

            return $event;
        }, 3);
        $order->refresh();

        return match ($event) {
            'sent' => $this->mail($order->email, new ShopOrderSent($order)),
            'tracking' => true,
            default => null,
        };
    }

    /** The owner gave the money back at Paystack. Only a paid order can be refunded, and only once. */
    public function markRefunded(ShopOrder $order, ?User $user, bool $putBack = false): bool
    {
        $done = DB::transaction(function () use ($order, $user, $putBack): bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPaid()) {
                return false;
            }
            $items = $putBack && Stock::hasBook() ? $locked->items()->orderBy('product_id')->orderBy('id')->lockForUpdate()->get() : collect();
            if ($items->isNotEmpty()) {
                // Orders, returns, products: the points of the order are read as soon as its status changes, see Stock::record().
                Claims::lock($locked);
                Product::query()->whereKey($items->pluck('product_id')->filter()->unique()->all())->orderBy('id')->lockForUpdate()->get();
            }
            $locked->update(['status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
            $locked->note('refunded', $user);
            if ($items->isNotEmpty()) {
                $out = Parcels::ready() ? $this->parcels->takeBack($locked) : null;
                $this->changeStock($locked, $items, 'refund', fn (ShopOrderItem $item) => $item->product?->isPosted() ? ($out === null ? $item->quantity - $item->owed : $out[$item->id] ?? 0) : 0, $user);
            }

            return true;
        }, 3);
        if ($done) {
            $this->cache->bump();
        }
        $order->refresh();

        return $done;
    }

    /** @param  iterable<ShopOrderItem>  $items  of paid orders; files that are there already are not made again */
    private function makePrintFiles(iterable $items): void
    {
        $ids = collect($items)->pluck('artwork_id')->filter()->unique();
        foreach ($ids->isEmpty() ? [] : OrderArtwork::query()->whereKey($ids->all())->get() as $artwork) {
            if (! $artwork->hasPrints() && ! $artwork->hasFailed()) {
                MakePrintFiles::dispatch($artwork->id);
            }
        }
    }

    /** Print files that did not get made, for parcels that still have to be sent. */
    public function remakePrintFiles(): void
    {
        ShopOrderItem::query()->whereNotNull('artwork_id')->whereIn('order_id', ShopOrder::query()->where('status', ShopOrder::PAID)->whereNull('sent_at')->select('id'))
            ->chunkById(200, fn (Collection $items) => $this->makePrintFiles($items));
    }

    /** Staff ask for the files of one order again after they failed. */
    public function retryPrintFiles(ShopOrder $order): void
    {
        $items = $order->items()->whereNotNull('artwork_id')->with('artwork')->get();
        foreach ($items as $item) {
            if ($item->artwork?->hasFailed()) {
                Storage::disk('local')->delete($item->artwork->failedPath());
            }
        }
        $this->makePrintFiles($items);
    }

    /**
     * Emails about paid orders that did not leave: the buyer's receipt and the notice to the office.
     *
     * @return int how many orders could not be read; one of them never stops the others
     */
    public function resendReceipts(): int
    {
        $late = fn () => ShopOrder::query()->where('status', ShopOrder::PAID)->whereBetween('paid_at', [now()->subDays(7), now()->subMinutes(10)])->limit(100);
        $failed = $this->again($late(), 'receipt_sent_at', fn (ShopOrder $order) => $this->sendReceipt($order));
        if (self::remembersOffice()) {
            $failed += $this->again($late()->whereNotNull('office_due_at'), 'office_told_at', fn (ShopOrder $order) => $this->tellOffice($order));
        }

        return $failed;
    }

    /**
     * One after the other for each order, and read again first: two checks at the same time send an email only once.
     *
     * @param  Builder<ShopOrder>  $orders
     * @param  string  $sent  the column that says when the email left
     * @param  callable(ShopOrder): mixed  $send
     */
    private function again(Builder $orders, string $sent, callable $send): int
    {
        $failed = 0;
        foreach ($orders->whereNull($sent)->get() as $order) {
            try {
                Cache::lock('shop:emails:'.$order->id, 120)->get(fn () => $order->refresh()->getAttribute($sent) === null ? $send($order) : null);
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed;
    }

    /** What the privacy page promises: unpaid orders go after 30 days, names and addresses 13 months after payment. */
    public function prune(): void
    {
        foreach (ShopOrder::query()->where('status', ShopOrder::PENDING)->where('created_at', '<', now()->subDays(30))->lazyById(100) as $order) {
            try {
                // Paystack is asked one last time; an order with a payment that does not match is kept.
                if ($order->checkout_url === null || ! $this->confirm($order)) {
                    DB::transaction(function () use ($order): void {
                        if (ShopOrder::query()->whereKey($order->id)->lockForUpdate()->first()?->status === ShopOrder::PENDING) {
                            if (Loyalty::ready()) {
                                Loyalty::release($order);
                            }
                            $order->delete();
                        }
                    }, 3);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        ShopOrder::query()->whereNotNull('delivery')->where('paid_at', '<', now()->subMonthsNoOverflow(13))->update(['delivery' => null, 'tracking' => null]);
        Returns::pruneAddresses();
        $this->parcels->prune();
        Supply::prune();
        if (Shop::keepsMore()) {
            ShopOrder::query()->where(fn ($q) => $q->whereNotNull('gift_message')->orWhereNotNull('billing'))->where('paid_at', '<', now()->subMonthsNoOverflow(13))->update(['gift_message' => null, 'billing' => null]);
            CustomerBasket::query()->where('updated_at', '<', now()->subDays(CustomerBasket::KEPT))->delete();
        }
    }

    public function sendReceipt(ShopOrder $order): bool
    {
        $sent = $this->mail($order->email, new ShopReceipt($order));
        if ($sent) {
            $order->update(['receipt_sent_at' => now()]);
            $order->note('receipt');
        }

        return $sent;
    }

    private function mail(string $to, \Illuminate\Mail\Mailable $message): bool
    {
        try {
            Mail::to($to)->send($message);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
