<?php

namespace App\Services\Shop\Files;

use App\Mail\ShopFileNews;
use App\Models\Product;
use App\Models\ProductFileRule;
use App\Models\ProductVersion;
use App\Models\ShopFileDownload;
use App\Models\ShopFileRight;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\ShopReturnItem;
use App\Services\Shop\History;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Returns\Worth;
use App\Support\ShopSwitch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Who may download what they bought. Only a paid order opens a file. The owner's limits are copied when somebody orders;
 * orders from before that have none. A refund closes the file by itself.
 */
final class FileRights
{
    /** A download that broke off and goes on within this time is the same one. */
    public const SAME_MINUTES = 30;

    /** How often one counted download may start again or go on. After that it counts as the next one. */
    public const GOES_ON = 10;

    /** How long a link for another device works. */
    public const LINK_HOURS = 24;

    public function __construct(private readonly Versions $versions) {}

    public static function ready(): bool
    {
        return Versions::ready();
    }

    /** Whether the owner's limits count. */
    public static function isOn(): bool
    {
        return self::ready() && ShopSwitch::Files->isOn();
    }

    /** What new buyers of this product are promised; null when there is nothing to say. */
    public static function rule(Product $product): ?ProductFileRule
    {
        return self::isOn() && ! $product->isPosted() ? ProductFileRule::query()->where('product_id', $product->id)->first() : null;
    }

    /** Called while an order is written: what the owner's rules say now is what this buyer gets. */
    public function promise(ShopOrder $order): void
    {
        if (! self::isOn()) {
            return;
        }
        History::write(function () use ($order): void {
            foreach ($order->items()->with('product')->get() as $item) {
                if ($item->product !== null && ! $item->product->isPosted()) {
                    $this->write($item, ProductFileRule::query()->where('product_id', $item->product_id)->first());
                }
            }
        });
    }

    /** @return array<string, mixed>|null what is kept about one bought file, for the copy of the buyer's data */
    public static function exported(ShopOrderItem $item): ?array
    {
        $right = self::ready() ? ShopFileRight::query()->with('version')->where('order_item_id', $item->id)->first() : null;
        $taken = ! self::ready() ? collect() : ShopFileDownload::query()->with('version')->where('order_item_id', $item->id)->orderBy('id')->get();

        return $right === null && $taken->isEmpty() ? null : ['version' => $right?->version?->number, 'downloads_allowed' => $right?->most === null ? null : $right->most + $right->extra, 'days_allowed' => $right?->days, 'longer_until' => $right?->longer_until?->toAtomString(),
            'stopped' => $right?->stopped_at?->toAtomString(), 'licence' => $right?->licence, 'email_about_new_versions' => $right->tell ?? false,
            'downloaded' => $taken->map(fn (ShopFileDownload $d) => ['on' => $d->created_at->toAtomString(), 'version' => $d->version?->number, 'from_a_link_for_another_device' => $d->by_link])->all()];
    }

    /** The buyer's right, made without limits when the order is older than the rules. */
    public function right(ShopOrderItem $item): ShopFileRight
    {
        return ShopFileRight::query()->where('order_item_id', $item->id)->first() ?? $this->write($item, null);
    }

    private function write(ShopOrderItem $item, ?ProductFileRule $rule): ShopFileRight
    {
        return ShopFileRight::query()->createOrFirst(['order_item_id' => $item->id], ['uuid' => (string) Str::uuid(), 'version_id' => $item->product === null ? null : $this->versions->current($item->product)?->id]
            + ($rule === null ? [] : $rule->only(['most', 'days', 'licence', 'updates'])));
    }

    /** What the buyer of this line can do now; null when it is no file or the order is not paid. */
    public function of(ShopOrder $order, ShopOrderItem $item): ?FileAccess
    {
        $product = $item->order_id === $order->id && $order->isPaid() ? $item->product : null;
        if ($product === null || ($product->file_path === null && ! self::ready()) || $product->isPosted()) {
            return null;
        }
        $file = $product->file_path === null ? null : ['file_path' => $product->file_path, 'file_name' => (string) $product->file_name, 'file_size' => (int) $product->file_size];
        if (! self::ready()) {
            return new FileAccess($file, null, null, 0, null, null, null, null);
        }
        $right = ShopFileRight::query()->with('version')->where('order_item_id', $item->id)->first();
        $version = $this->versions->current($product);
        if ($right?->updates === false && $right->version !== null) {
            $version = $right->version;
            $file = ['file_path' => $version->file_path, 'file_name' => $version->file_name, 'file_size' => $version->file_size];
        }
        if ($file === null) {
            return null;
        }
        $taken = ShopFileDownload::query()->where('order_item_id', $item->id)->toBase()->selectRaw('COUNT(*) AS many, MAX(created_at) AS last')->first();
        $limits = $right !== null && self::isOn();
        $most = $limits && $right->most !== null ? $right->most + $right->extra : null;
        $until = $limits && $right->days !== null && $order->paid_at !== null ? $order->paid_at->copy()->addDays($right->days) : null;
        if ($until !== null && $right->longer_until?->gt($until)) {
            $until = $right->longer_until;
        }
        $many = (int) ($taken->many ?? 0);

        return new FileAccess($file, $version, $right, $many, isset($taken->last) ? Carbon::parse($taken->last) : null, $most, $until, match (true) {
            $right?->stopped_at !== null => FileAccess::STOPPED,
            self::paidBack($item) => FileAccess::RETURNED,
            $until?->isPast() === true => FileAccess::OVER,
            $most !== null && $many >= $most => FileAccess::USED,
            default => null,
        });
    }

    /**
     * Returns gave back all that was really paid for this file: its price less its part of discounts and points, and without the
     * delivery in the refund (Worth). A refund of the whole order closes it anyway: the order is not paid then.
     */
    private static function paidBack(ShopOrderItem $item): bool
    {
        if (! Returns::ready()) {
            return false;
        }
        $pieces = 0;
        foreach (ShopReturn::query()->with(['order', 'refund', 'items'])->whereHas('items', fn ($q) => $q->where('order_item_id', $item->id))->orderBy('id')->get() as $return) {
            if (self::isPaidBack($return)) {
                $pieces += (int) $return->items->where('order_item_id', $item->id)->sum(fn (ShopReturnItem $one) => $one->counts());
            }
        }

        return $pieces >= $item->quantity;
    }

    /** Only finished refunds count, this one and those before it; one that is on its way may still not go. */
    private static function isPaidBack(ShopReturn $return): bool
    {
        $now = $return->refund?->state === ShopRefund::DONE;
        if ($return->earlierPending() || (! $now && $return->earlierRefunds() === []) || ($return->refund_key !== null && ! $now && ! $return->refundFailed())) {
            return false;
        }
        if (! $now) {
            // Only in memory: money that did not go is not given back.
            $return->fill(['refund_minor' => 0, 'extras_minor' => 0]);
        }

        return Worth::open($return) === 0;
    }

    /**
     * Counts a download and says which file it is. The same file again within half an hour is the same download: browsers
     * and phones ask several times for one file, and a broken one goes on.
     *
     * @param  bool  $goesOn  the browser asks for the rest of a file it has a part of; that may take a day
     * @return FileAccess|null null when nothing is there for this person
     */
    public function take(ShopOrder $order, ShopOrderItem $item, bool $byLink = false, bool $goesOn = false): ?FileAccess
    {
        $access = $this->of($order, $item);
        if ($access?->file === null || ! Storage::disk('local')->exists($access->file['file_path'])) {
            return null;
        }
        if (! self::ready() || in_array($access->why, [FileAccess::STOPPED, FileAccess::RETURNED, FileAccess::OVER], true)) {
            return $access;
        }
        $right = $this->right($item);

        return DB::transaction(function () use ($order, $item, $byLink, $goesOn, $right): ?FileAccess {
            // One after the other, so two at the same moment never go past the limit.
            ShopFileRight::query()->whereKey($right->id)->lockForUpdate()->first();
            $now = $this->of($order, $item);
            if ($now === null) {
                return null;
            }
            $same = ShopFileDownload::query()->where('order_item_id', $item->id)->where('version_id', $now->version?->id)->where('created_at', '>', $goesOn ? now()->subDay() : now()->subMinutes(self::SAME_MINUTES))->latest('id')->first();
            $same = $same !== null && $same->again < self::GOES_ON ? $same : null;
            if ($same !== null && ($now->isOpen() || $now->why === FileAccess::USED)) {
                $same->increment('again');

                return new FileAccess($now->file, $now->version, $now->right, $now->taken, $now->last, $now->most, $now->until, null);
            }
            if ($now->isOpen()) {
                ShopFileDownload::query()->create(['order_item_id' => $item->id, 'version_id' => $now->version?->id, 'by_link' => $byLink]);
            }

            return $now;
        }, 3);
    }

    /**
     * Emails about a new version, only to buyers who asked for them on the page of their order. A buyer hears of a version once.
     *
     * @return int how many left
     */
    public function tellNews(): int
    {
        if (! self::isOn()) {
            return 0;
        }
        $sent = 0;
        // After a week nobody waits for it any more.
        foreach (ProductVersion::query()->with('product')->where('tell', true)->whereNull('told_at')->where('created_at', '>', now()->subDays(7))->orderBy('id')->get() as $version) {
            $failed = $version->product->file_path !== $version->file_path;
            $rights = $failed ? [] : ShopFileRight::query()->with('item.product')->where('tell', true)->where('updates', true)->whereNull('stopped_at')
                ->where(fn ($q) => $q->whereNull('told_number')->orWhere('told_number', '<', $version->number))->whereHas('item', fn ($q) => $q->where('product_id', $version->product_id))->lazyById(100);
            foreach ($rights as $right) {
                $order = ShopOrder::query()->find($right->item->order_id);
                if ($order === null || $this->of($order, $right->item)?->isOpen() !== true) {
                    continue;
                }
                try {
                    Mail::to($order->email)->send(new ShopFileNews($order, $version));
                    $right->update(['told_number' => $version->number]);
                    $sent++;
                } catch (Throwable $e) {
                    report($e);
                    $failed = true;
                }
            }
            $failed ?: $version->update(['told_at' => now()]);
        }

        return $sent;
    }
}
