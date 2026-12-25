<?php

namespace App\Services\Shop;

use App\Jobs\MakePrintFiles;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\CustomerBasket;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopDiscount;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockHold;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Membership\PaystackGateway;
use App\Support\Shop;
use App\Support\ShopSwitch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Throwable;

/** The one place shop orders are written. An order counts as paid only after this server asked the payment company. */
final class ShopCheckout
{
    /** Tells the shop's payments from memberships ("nm-") on the same account. */
    private const REFERENCE = 'nms-';

    public const FREE = 'free';

    /** How long pieces are kept for somebody who is on the payment page. */
    public const HOLD_MINUTES = 30;

    /** How often pieces are kept for one visitor, and for one email address, in HOLD_HOURS. Then they still pay, unkept. */
    public const HOLDS_PER_VISITOR = 5;

    public const HOLD_HOURS = 6;

    /** In the order's own words, so whoever packs it always reads it. */
    public const OWN = ', own design';

    public function __construct(private readonly PaystackGateway $paystack, private readonly CommentGuard $guard, private readonly ContentCache $cache, private readonly Stock $stock, private readonly Totals $totals) {}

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
     * @param  array{choices?: array{method?: array<string, string>, wrap?: bool, code?: ?string}, gift_message?: ?string, billing?: ?array<string, string>, country?: ?string}  $more
     */
    public function order(Collection $lines, string $chosen, string $email, ?array $delivery, string $visitor, ?int $before = null, array $more = []): ShopOrder
    {
        return Cache::lock('shop:order:'.hash('sha256', $visitor), 60)->block(20, fn (): ShopOrder => $this->place($lines, $chosen, $email, $delivery, $visitor, $before, $more));
    }

    /**
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork, later: int}>  $lines
     * @param  array<string, string>|null  $delivery
     * @param  array{choices?: array{method?: array<string, string>, wrap?: bool, code?: ?string}, gift_message?: ?string, billing?: ?array<string, string>, country?: ?string}  $more
     */
    private function place(Collection $lines, string $chosen, string $email, ?array $delivery, string $visitor, ?int $before, array $more): ShopOrder
    {
        $notes = $this->laterNotes($lines, $before);
        $products = $lines->pluck('product');
        $zone = $delivery === null ? null : Shop::zone($delivery['country']);
        $currency = Shop::chargeCurrency($chosen, $products, $zone);
        if ($currency === null || $lines->isEmpty()) {
            throw new LogicException('This cart cannot be paid.');
        }
        $buyer = $this->guard->emailHash($email);
        $quote = $this->totals->of($lines, $currency, $zone, $more['choices'] ?? [], $buyer, array_filter([$before]));
        $extra = Shop::keepsMore() ? $this->extra($quote, $delivery['country'] ?? $more['country'] ?? null, $more) : [];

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
        // Only now: a second press on a finished free order must not find its own code used up.
        $quote->check();
        if ($same !== null && $same->provider !== self::FREE) {
            // The same cart can cost something else by now, when a discount or a delivery price changed.
            $costs = ['delivery_minor' => $quote->delivery, 'amount_minor' => $quote->total()] + array_diff_key($extra, ['gift_message' => 1, 'billing' => 1]);
            if ($same->only(array_keys($costs)) == $costs && $same->canBePaid() && ! ($same->checkout_url === null && $same->events()->where('event', 'pay_failed')->exists())) {
                // Not one whose payment page failed to open: Paystack may know its number already and refuse it for ever.
                return $same;
            }
        }

        $order = DB::transaction(function () use ($lines, $currency, $quote, $extra, $buyer, $before, $email, $delivery, $fingerprint, $notes): ShopOrder {
            // Nothing is paid for a free order, so the limit of its discount is held here and not at the payment page.
            if ($quote->total() === 0 && $quote->discount !== null) {
                $discount = ShopDiscount::query()->whereKey($quote->discount->id)->lockForUpdate()->first();
                if ($discount === null || ! $discount->runs() || $discount->isUsedUp($buyer, array_filter([$before]))) {
                    throw ValidationException::withMessages(['code' => 'The discount '.$quote->discount->label().' is no longer valid.']);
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

        return ['discount_id' => $quote->discount?->id, 'discount_name' => $quote->discount?->label(), 'discount_minor' => $quote->off, 'delivery_method' => $quote->method, 'delivery_days' => $quote->days,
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

    /** Paystack's page for this order. One order has one transaction, so opening it twice can never charge twice. */
    public function checkout(ShopOrder $order): string
    {
        return Cache::lock('shop:checkout:'.$order->id, 60)->block(20, function () use ($order): string {
            if ($order->refresh()->checkout_url === null) {
                try {
                    $url = $this->paystack->start(['email' => mb_strtolower($order->email), 'amount' => $order->amount_minor,
                        'currency' => $order->currency, 'reference' => self::REFERENCE.$order->uuid, 'callback_url' => route('shop.paid', $order->uuid)]);
                } catch (Throwable $e) {
                    $order->note('pay_failed');
                    throw $e;
                }
                $order->update(['checkout_url' => $url]);
                $order->note('pay_opened');
            }

            return (string) $order->checkout_url;
        });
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

        try {
            DB::transaction(function () use ($order, $before, $items, $gone, $keep): void {
                // Both orders first, and in one go: a payment that comes in for the earlier one never waits crosswise.
                $orders = ShopOrder::query()->whereKey(array_filter([$order->id, $before]))->orderBy('id')->lockForUpdate()->get();
                if ($orders->find($order->id)?->canBePaid() !== true) {
                    throw new \DomainException($gone);
                }
                // Always before the products, and asked after them: only then does this look at the newest orders.
                $discount = $order->discount_id === null ? null : ShopDiscount::query()->whereKey($order->discount_id)->lockForUpdate()->first();
                $products = $this->lockProducts($items);
                if ($order->discount_id !== null && ($discount === null || ! ShopSwitch::Discounts->isOn() || ! $discount->runs() || $discount->isUsedUp($order->email_hash, array_filter([$order->id, $before])))) {
                    throw new \DomainException('The discount '.$order->discount_name.' is no longer valid. Nothing was charged. Please order again from your cart.');
                }
                if ($before !== null) {
                    $this->free($before);
                    if (Shop::keepsMore()) {
                        ShopOrder::query()->whereKey($before)->where('status', ShopOrder::PENDING)->update(['discount_until' => null]);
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
                if ($discount !== null) {
                    ShopOrder::query()->whereKey($order->id)->update(['discount_until' => now()->addMinutes(self::HOLD_MINUTES)]);
                }
                if (! $keep) {
                    return;
                }
                $this->free($order->id);
                foreach (ShopSwitch::Holds->isOn() ? $holds : [] as $hold) {
                    StockHold::query()->create($hold + ['order_id' => $order->id, 'until' => now()->addMinutes(self::HOLD_MINUTES)]);
                }
            }, 3);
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
        $reference = self::REFERENCE.$order->uuid;
        if ($this->paystack->verified($reference, $order->amount_minor, $order->currency) === null) {
            return false;
        }
        $this->markPaid($order, $reference);

        return true;
    }

    /** Paystack reported a payment with one of the shop's references. */
    public function charged(string $reference): void
    {
        $order = ShopOrder::query()->where('provider', PaystackGateway::KEY)->where('uuid', Str::after($reference, self::REFERENCE))->first();
        if ($order === null) {
            // Money without an order must be seen: the failed job shows it to the newsroom's technical checks.
            throw new RuntimeException('Paystack reports a payment for a shop order that does not exist: '.$reference);
        }
        if ($order->status === ShopOrder::PENDING && ! $this->confirm($order)) {
            throw new RuntimeException('A shop payment is not confirmed yet.');
        }
    }

    /** Counts once however often it is called: the order is locked and only a pending one is paid. */
    public function markPaid(ShopOrder $order, string $reference): void
    {
        // Read before the transaction, for they never change: inside it the first reads must be the locks (Stock::record()).
        $items = $order->items()->orderBy('product_id')->orderBy('id')->get();
        $paid = DB::transaction(function () use ($order, $reference, $items): bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ShopOrder::PENDING) {
                return false;
            }
            $oversold = false;
            $products = $this->lockProducts($items);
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
            $locked->update(['status' => ShopOrder::PAID, 'provider_reference' => $reference, 'paid_at' => now(), 'oversold' => $oversold]);
            $locked->note('paid');
            if ($oversold) {
                $locked->note('short');
            }

            return true;
        }, 3);
        $order->refresh();
        if (! $paid) {
            return;
        }
        // After the payment is recorded: a failed email never undoes it, and resendReceipts() tries again.
        $this->cache->bump();
        rescue(fn () => $this->makePrintFiles($items));
        $this->sendReceipt($order);
        $to = Setting::get('shop.notify_email') ?? Setting::get('notifications.enquiries_email');
        if (is_string($to)) {
            $this->mail($to, new ShopOrderAlert($order));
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
        $products = $this->lockProducts($items);
        foreach ($items as $item) {
            $product = $products->get($item->product_id);
            $left = $product?->options ? $product->options[(string) $item->option] ?? null : $product?->stock;
            if ($product === null || ! $product->hasOption($item->option) || $left === null || ($by = $change($item)) === 0) {
                continue;
            }
            $this->stock->record($product, 'correction');
            $product->setLeft($item->option, max(0, $left + $by));
            $this->stock->record($product, $reason, $order, $user);
        }
    }

    /**
     * The parcel is on its way. The buyer is told once; a later change only corrects the tracking number.
     *
     * @return bool|null false when the email did not leave; null when nothing was done, because there is nothing to send
     */
    public function markSent(ShopOrder $order, ?string $tracking, ?User $user = null): ?bool
    {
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
        $items = $putBack && Stock::hasBook() ? $order->items()->orderBy('product_id')->orderBy('id')->get() : collect();
        $done = DB::transaction(function () use ($order, $user, $items): bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPaid()) {
                return false;
            }
            $locked->update(['status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
            $locked->note('refunded', $user);
            if ($items->isNotEmpty()) {
                $this->changeStock($locked, $items, 'refund', fn (ShopOrderItem $item) => $item->product?->isPosted() ? $item->quantity - $item->owed : 0, $user);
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

    public function resendReceipts(): void
    {
        ShopOrder::query()->where('status', ShopOrder::PAID)->whereNull('receipt_sent_at')->whereBetween('paid_at', [now()->subDays(7), now()->subMinutes(10)])
            ->limit(100)->get()->each(fn (ShopOrder $order) => $this->sendReceipt($order));
    }

    /** What the privacy page promises: unpaid orders go after 30 days, names and addresses 13 months after payment. */
    public function prune(): void
    {
        foreach (ShopOrder::query()->where('status', ShopOrder::PENDING)->where('created_at', '<', now()->subDays(30))->lazyById(100) as $order) {
            try {
                // Paystack is asked one last time; an order with a payment that does not match is kept.
                if ($order->checkout_url === null || ! $this->confirm($order)) {
                    $order->delete();
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        ShopOrder::query()->whereNotNull('delivery')->where('paid_at', '<', now()->subMonthsNoOverflow(13))->update(['delivery' => null]);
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
