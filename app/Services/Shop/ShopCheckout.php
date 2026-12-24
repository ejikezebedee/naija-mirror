<?php

namespace App\Services\Shop;

use App\Mail\ShopOrderAlert;
use App\Mail\ShopOrderSent;
use App\Mail\ShopReceipt;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Services\Membership\PaystackGateway;
use App\Support\Shop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/** The one place shop orders are written. An order counts as paid only after this server asked the payment company. */
final class ShopCheckout
{
    /** Tells the shop's payments from memberships ("nm-") on the same account. */
    private const REFERENCE = 'nms-';

    public const FREE = 'free';

    public function __construct(private readonly PaystackGateway $paystack, private readonly CommentGuard $guard, private readonly ContentCache $cache) {}

    public static function owns(string $reference): bool
    {
        return str_starts_with($reference, self::REFERENCE);
    }

    /**
     * @param  Collection<string, array{product: Product, option: ?string, quantity: int}>  $lines
     * @param  array<string, string>|null  $delivery  name, address and country, when something is sent by post
     */
    public function order(Collection $lines, string $chosen, string $email, ?array $delivery): ShopOrder
    {
        $products = $lines->pluck('product');
        $zone = $delivery === null ? null : Shop::zone($delivery['country']);
        $currency = Shop::chargeCurrency($chosen, $products, $zone);
        if ($currency === null || $lines->isEmpty()) {
            throw new LogicException('This cart cannot be paid.');
        }
        $items = (int) $lines->sum(fn (array $line) => (int) $line['product']->priceIn($currency) * $line['quantity']);
        $fee = $zone === null ? 0 : (int) Shop::deliveryFee($zone, $currency);

        $order = DB::transaction(function () use ($lines, $currency, $items, $fee, $email, $delivery): ShopOrder {
            $order = ShopOrder::query()->create(['uuid' => (string) Str::uuid(), 'currency' => $currency, 'items_minor' => $items, 'delivery_minor' => $fee,
                'amount_minor' => $items + $fee, 'email' => trim($email), 'email_hash' => $this->guard->emailHash($email), 'needs_delivery' => $delivery !== null,
                'delivery' => $delivery, 'provider' => $items + $fee === 0 ? self::FREE : (Shop::gateway()?->key() ?? throw new LogicException('No payment company is connected.'))]);
            foreach ($lines as $line) {
                $order->items()->create(['product_id' => $line['product']->id, 'name' => $line['product']->name, 'option' => $line['option'],
                    'quantity' => $line['quantity'], 'unit_minor' => (int) $line['product']->priceIn($currency)]);
            }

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
                $order->update(['checkout_url' => $this->paystack->start(['email' => mb_strtolower($order->email), 'amount' => $order->amount_minor,
                    'currency' => $order->currency, 'reference' => self::REFERENCE.$order->uuid, 'callback_url' => route('shop.paid', $order->uuid)])]);
            }

            return (string) $order->checkout_url;
        });
    }

    /** Whether everything in an unpaid order is still there to sell. */
    public function inStock(ShopOrder $order): bool
    {
        return $order->items()->with('product')->get()->every(fn (ShopOrderItem $item) => $item->product !== null && $item->product->published
            && $item->product->hasOption($item->option) && $item->product->most($item->option) >= $item->quantity);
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
        $paid = DB::transaction(function () use ($order, $reference): bool {
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== ShopOrder::PENDING) {
                return false;
            }
            $oversold = false;
            $items = $locked->items()->orderBy('product_id')->orderBy('id')->get();
            $products = Product::query()->whereKey($items->pluck('product_id')->filter()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $oversold = ($product === null || ! $product->takeFromStock($item->option, $item->quantity)) || $oversold;
            }
            $locked->update(['status' => ShopOrder::PAID, 'provider_reference' => $reference, 'paid_at' => now(), 'oversold' => $oversold]);

            return true;
        });
        $order->refresh();
        if (! $paid) {
            return;
        }
        // After the payment is recorded: a failed email never undoes it, and resendReceipts() tries again.
        $this->cache->bump();
        $this->sendReceipt($order);
        $to = Setting::get('shop.notify_email') ?? Setting::get('notifications.enquiries_email');
        if (is_string($to)) {
            $this->mail($to, new ShopOrderAlert($order));
        }
    }

    /** The parcel is on its way. The buyer is told once; a later change only corrects the tracking number. */
    public function markSent(ShopOrder $order, ?string $tracking): bool
    {
        $first = $order->toSend();
        if (! $first && ($order->sent_at === null || ! $order->isPaid())) {
            return false;
        }
        $order->update(['sent_at' => $order->sent_at ?? now(), 'tracking' => $tracking]);

        return ! $first || $this->mail($order->email, new ShopOrderSent($order));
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
