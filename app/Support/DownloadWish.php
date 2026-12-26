<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ShopOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The box in the cart for downloads that cost money: the buyer wants the file at once and knows that the right to withdraw from it is
 * lost by that (BGB § 356 (6) and § 312f (3), docs/commerce/COMPLIANCE.md, C-18). The order keeps the words, the receipt confirms them.
 */
final class DownloadWish
{
    /**
     * A legal text: a lawyer reads every change. No machine translates it, so everybody reads one of these. An order keeps its own
     * words, so a change here changes no older order.
     */
    public const WORDS = [
        'en' => 'I expressly agree that I get my download right after I pay, before the time in which I can withdraw is over. I know that I lose my right to withdraw from the download as soon as it is ready for me.',
        'de' => 'Ich stimme ausdrücklich zu, dass ich meinen Download sofort nach der Zahlung bekomme, also bevor die Widerrufsfrist abgelaufen ist. Mir ist bekannt, dass ich mein Widerrufsrecht für den Download verliere, sobald er für mich bereitsteht.',
    ];

    /** @param  Collection<array-key, Product>  $products  what is in the cart */
    public static function asks(Collection $products): bool
    {
        return $products->contains(fn (Product $p) => ! $p->isPosted() && ! $p->isFree()) && ShopSwitch::DownloadWish->isOn() && Schema::hasColumn('shop_orders', 'download_wish');
    }

    /** What the box sends: it stands for these exact words, so words that changed while the page was open are asked again. */
    public static function mark(string $language): string
    {
        return substr(hash('sha256', self::WORDS[$language]), 0, 16);
    }

    /** The words somebody ticked, or null. */
    public static function said(mixed $mark): ?string
    {
        foreach (self::WORDS as $language => $words) {
            if ($mark === self::mark($language)) {
                return $words;
            }
        }

        return null;
    }

    /** Whether any order still has such words, for the privacy page. */
    public static function kept(): bool
    {
        return Schema::hasColumn('shop_orders', 'download_wish') && ShopOrder::query()->whereNotNull('download_wish')->exists();
    }

    /** The language of words an order kept, for the page that shows them. */
    public static function language(string $words): string
    {
        return array_search($words, self::WORDS, true) ?: 'en';
    }
}
