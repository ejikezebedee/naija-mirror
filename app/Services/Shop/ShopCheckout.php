<?php

namespace App\Services\Shop;

use App\Jobs\MakePrintFiles;
use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\OrderArtwork;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\User;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Membership\PaystackGateway;
use App\Support\Shop;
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

    /** In the order's own words, so whoever packs it always reads it. */
    public const OWN = ', own design';

    public function __construct(private readonly PaystackGateway $paystack, private readonly CommentGuard $guard, private readonly ContentCache $cache, private readonly Stock $stock) {}

    public static function owns(string $reference): bool
    {
        return str_starts_with($reference, self::REFERENCE);
    }

    /**
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork}>  $lines
     * @param  array<string, string>|null  $delivery  name, address and country, when something is sent by post
     * @param  string  $visitor  Cart::visitor(). The same visitor sending the same cart again gets the same order;
     *                           nobody else ever does, because an order's page gives its downloads.
     */
    public function order(Collection $lines, string $chosen, string $email, ?array $delivery, string $visitor): ShopOrder
    {
        return Cache::lock('shop:order:'.hash('sha256', $visitor), 60)->block(20, fn (): ShopOrder => $this->place($lines, $chosen, $email, $delivery, $visitor));
    }

    /**
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int, artwork: ?OrderArtwork}>  $lines
     * @param  array<string, string>|null  $delivery
     */
    private function place(Collection $lines, string $chosen, string $email, ?array $delivery, string $visitor): ShopOrder
    {
        $products = $lines->pluck('product');
        $zone = $delivery === null ? null : Shop::zone($delivery['country']);
        $currency = Shop::chargeCurrency($chosen, $products, $zone);
        if ($currency === null || $lines->isEmpty()) {
            throw new LogicException('This cart cannot be paid.');
        }
        $items = (int) $lines->sum(fn (array $line) => (int) $line['product']->priceIn($currency) * $line['quantity']);
        $fee = $zone === null ? 0 : (int) Shop::deliveryFee($zone, $currency);

        $fingerprint = null;
        if (Stock::ready()) {
            $cart = $lines->map(fn (array $line) => [$line['product']->id, $line['option'], $line['quantity'], $line['product']->name, $line['product']->priceIn($currency), ...(isset($line['artwork']) ? [$line['artwork']->uuid] : [])])->values()->all();
            $fingerprint = hash_hmac('sha256', (string) json_encode([$visitor, $cart, $currency, $fee, trim($email), $delivery, Shop::gateway()?->key()]), (string) config('app.key'));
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
            } elseif ($same?->canBePaid() && ! ($same->checkout_url === null && $same->events()->where('event', 'pay_failed')->exists())) {
                // Not one whose payment page failed to open: Paystack may know its number already and refuse it for ever.
                return $same;
            }
        }

        $order = DB::transaction(function () use ($lines, $currency, $items, $fee, $email, $delivery, $fingerprint): ShopOrder {
            // Held until the order is written, so nothing deletes an approved design meanwhile (Studio::deleteArtwork).
            $designs = $lines->pluck('artwork')->filter()->pluck('id')->unique()->sort();
            if ($designs->isNotEmpty() && OrderArtwork::query()->whereKey($designs->values()->all())->lockForUpdate()->count() < $designs->count()) {
                throw ValidationException::withMessages(['cart' => 'One of your designs is no longer here. Open it and approve it again.']);
            }
            $order = ShopOrder::query()->create(($fingerprint === null ? [] : ['fingerprint' => $fingerprint]) + ['uuid' => (string) Str::uuid(), 'currency' => $currency, 'items_minor' => $items, 'delivery_minor' => $fee,
                'amount_minor' => $items + $fee, 'email' => trim($email), 'email_hash' => $this->guard->emailHash($email), 'needs_delivery' => $delivery !== null,
                'delivery' => $delivery, 'provider' => $items + $fee === 0 ? self::FREE : (Shop::gateway()?->key() ?? throw new LogicException('No payment company is connected.'))]);
            // In the order in which markPaid() locks them, so an order and a payment never wait for each other.
            foreach ($lines->sortBy(fn (array $line) => $line['product']->id) as $line) {
                $code = $fingerprint === null ? [] : ['sku' => $line['product']->variants()->where('option', (string) $line['option'])->value('sku')];
                $code += isset($line['artwork']) ? ['artwork_id' => $line['artwork']->id] : [];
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

    /** Whether everything in an unpaid order is still there to sell. */
    public function inStock(ShopOrder $order): bool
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
            $products = Product::query()->whereKey($items->pluck('product_id')->filter()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                if ($product === null) {
                    $oversold = true;

                    continue;
                }
                $this->stock->record($product, 'correction');
                $oversold = ! $product->takeFromStock($item->option, $item->quantity) || $oversold;
                $this->stock->record($product, 'sale', $locked);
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
     * The parcel is on its way. The buyer is told once; a later change only corrects the tracking number.
     *
     * @return bool|null false when the email did not leave; null when nothing was done, because there is nothing to send
     */
    public function markSent(ShopOrder $order, ?string $tracking, ?User $user = null): ?bool
    {
        $event = DB::transaction(function () use ($order, $tracking, $user): ?string {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPaid() || ! $locked->needs_delivery) {
                return null;
            }
            $event = $locked->toSend() ? 'sent' : 'tracking';
            $changed = $event === 'sent' || $locked->tracking !== $tracking;
            $locked->update(['sent_at' => $locked->sent_at ?? now(), 'tracking' => $tracking]);
            if ($changed) {
                $locked->note($event, $user);
            }

            return $event;
        });
        $order->refresh();

        return match ($event) {
            'sent' => $this->mail($order->email, new ShopOrderSent($order)),
            'tracking' => true,
            default => null,
        };
    }

    /** The owner gave the money back at Paystack. Only a paid order can be refunded, and only once. */
    public function markRefunded(ShopOrder $order, ?User $user): bool
    {
        $done = DB::transaction(function () use ($order, $user): bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isPaid()) {
                return false;
            }
            $locked->update(['status' => ShopOrder::REFUNDED, 'refunded_at' => now()]);
            $locked->note('refunded', $user);

            return true;
        });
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
