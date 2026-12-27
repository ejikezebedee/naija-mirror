<?php

namespace App\Services\Shop;

use App\Mail\BackInStockNews;
use App\Mail\ConfirmBackInStock;
use App\Models\NewsletterSubscriber;
use App\Models\Product;
use App\Models\ProductRecall;
use App\Models\ShopRestockWish;
use App\Services\Comments\CommentGuard;
use App\Support\Phrases;
use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Tell me when it is back": one email when a sold-out size can be bought again, and then the wish is deleted. Like the newsletter,
 * nobody is on the list before they press the link in the first email.
 */
final class BackInStock
{
    /** What the privacy page promises: days for a wish nobody confirmed, months for a confirmed one. */
    public const UNCONFIRMED_DAYS = 2;

    public const KEPT_MONTHS = 6;

    /** Emails to confirm that one address gets in a day, however many sizes somebody types it for. */
    private const LINKS_A_DAY = 8;

    private const PER_RUN = 200;

    /** An email that could not be sent is tried again after an hour, and from the third time once a day, for two weeks more. */
    private const TRIES = 3;

    private const TRIES_IN_ALL = self::TRIES + 14;

    public static function ready(): bool
    {
        return Tables::ready('shop_restock_wishes');
    }

    /** Whether visitors can ask now. */
    public static function isOpen(): bool
    {
        return ShopSwitch::BackInStock->isOn() && ShopSwitch::Orders->isOn() && Shop::enabled() && self::ready() && self::privacyTells();
    }

    /**
     * No address is taken before the privacy page tells of it: its text about the shop has to ask this class whether to show the
     * sentence, as it does for every other part of the shop.
     */
    public static function privacyTells(): bool
    {
        /** @var array<string, bool> $read */
        static $read = [];
        $file = View::getFinder()->find('pages.partials.shop-privacy');

        return $read[$file] ??= str_contains((string) file_get_contents($file), 'BackInStock::isOpen()');
    }

    /** @return list<string> the sizes a visitor can ask for; '' for a product without sizes */
    public static function soldOut(Product $product): array
    {
        if (! $product->published || $product->archived_at !== null || ! in_array($product->stateShown(), [Product::SOLD_OUT, Product::ON_SITE], true)) {
            return [];
        }

        return array_values(array_filter(array_map(strval(...), array_keys($product->options ?: ['' => 0])), fn (string $option) => $product->leftOf($option) === 0 && ! $product->comesLater($option)));
    }

    /** The visitor hears the same whatever happens here, so nobody learns whose address is known. */
    public function ask(string $email, Product $product, string $option, ?string $language): void
    {
        $email = mb_strtolower(trim($email));
        $hash = app(CommentGuard::class)->emailHash($email);
        $key = ['email_hash' => $hash, 'product_id' => $product->id, 'option' => $option];
        $wish = ShopRestockWish::query()->where($key)->first();
        if ($wish?->confirmed_at !== null || $wish?->asked_at->gt(now()->subMinutes(10)) === true) {
            return;
        }
        // The address asked us never to write again, or does not exist.
        if (DB::table('newsletter_suppressions')->where('email_hash', NewsletterSubscriber::hashEmail($email))->exists()) {
            return;
        }
        if (! RateLimiter::attempt('restock:'.$hash, self::LINKS_A_DAY, fn () => true, 86400)) {
            return;
        }
        $token = Str::random(64);
        $wish = ShopRestockWish::query()->updateOrCreate($key, ['email' => $email, 'language' => in_array($language, Phrases::MAIL, true) ? $language : null, 'consent' => ShopRestockWish::CONSENT,
            'token_hash' => hash('sha256', $token), 'stop_key' => hash_hmac('sha256', 'restock-stop|'.$hash, (string) config('app.key')), 'asked_at' => now()]);
        $wish->setRelation('product', $product);
        // After the answer: how long it takes would tell whether an email left.
        defer(fn () => Mail::to($email)->send(new ConfirmBackInStock($wish, $token)));
    }

    public function find(string $token): ?ShopRestockWish
    {
        return self::ready() ? ShopRestockWish::query()->with('product')->where('token_hash', hash('sha256', $token))
            ->where(fn ($q) => $q->whereNotNull('confirmed_at')->orWhere('asked_at', '>', now()->subDays(self::UNCONFIRMED_DAYS)))->first() : null;
    }

    /** All wishes of the address, because the wish of this email may be gone already. */
    public function stop(string $person): void
    {
        if (self::ready()) {
            ShopRestockWish::query()->where('stop_key', $person)->delete();
        }
    }

    /** Whoever asked first hears first. Everybody is told once, also when few pieces came. */
    public function tell(): int
    {
        if (! self::isOpen()) {
            return 0;
        }
        $sent = 0;
        foreach (Product::query()->onSale()->whereKey($this->waitingNow()->distinct()->pluck('product_id')->all())->get() as $product) {
            $unsafe = ProductRecall::unsafe($product);
            foreach ($this->waitingNow()->where('product_id', $product->id)->distinct()->pluck('option') as $option) {
                if (in_array($option, $unsafe, true) || ! $this->isBack($product, $option)) {
                    continue;
                }
                foreach ($this->waitingNow()->where('product_id', $product->id)->where('option', $option)->orderBy('confirmed_at')->orderBy('id')->limit(self::PER_RUN - $sent)->get() as $wish) {
                    $sent += (int) $this->send($wish->setRelation('product', $product));
                }
                if ($sent >= self::PER_RUN) {
                    return $sent;
                }
            }
        }

        return $sent;
    }

    /** Pieces that somebody is paying for at this moment do not count as back. */
    private function isBack(Product $product, string $option): bool
    {
        $size = $option === '' ? null : $option;

        return $product->state() === Product::ON_SITE && $product->hasOption($size) && $product->room($size)['now'] > 0;
    }

    private function send(ShopRestockWish $wish): bool
    {
        // Written down first: better no email than two. Only an email that surely failed is tried again.
        if ($this->waitingNow()->whereKey($wish->id)->update(['told_at' => now(), 'failed_at' => null, 'tries' => DB::raw('tries + 1')]) !== 1) {
            return false;
        }
        try {
            Mail::to($wish->email)->send(new BackInStockNews($wish));
        } catch (Throwable $e) {
            report($e);
            ShopRestockWish::query()->whereKey($wish->id)->update(['failed_at' => now()]);

            return false;
        }
        ShopRestockWish::query()->whereKey($wish->id)->delete();

        return true;
    }

    /** @return Builder<ShopRestockWish> confirmed, and not told yet */
    private function waitingNow(): Builder
    {
        return ShopRestockWish::query()->whereNotNull('confirmed_at')
            ->where(fn ($q) => $q->whereNull('told_at')
                ->orWhere(fn ($q) => $q->where('failed_at', '<', now()->subHour())->where('tries', '<', self::TRIES))
                ->orWhere(fn ($q) => $q->where('failed_at', '<', now()->subDay())->where('tries', '<', self::TRIES_IN_ALL)));
    }

    /** What the privacy page promises. Also while this part is switched off. */
    public function prune(): int
    {
        return ! self::ready() ? 0 : ShopRestockWish::query()->where(fn ($q) => $q->whereNull('confirmed_at')->where('asked_at', '<', now()->subDays(self::UNCONFIRMED_DAYS)))
            ->orWhere('confirmed_at', '<', now()->subMonthsNoOverflow(self::KEPT_MONTHS))
            // Told, or given up. One whose email surely failed still waits for the next try.
            ->orWhere(fn ($q) => $q->where('told_at', '<', now()->subDay())->where(fn ($q) => $q->whereNull('failed_at')->orWhere('tries', '>=', self::TRIES_IN_ALL)))->delete();
    }

    /**
     * How many people wait, for the office: numbers only.
     *
     * @return array<int, array<string, int>> by product and size
     */
    public static function waiting(): array
    {
        $waiting = [];
        foreach (self::ready() ? DB::table('shop_restock_wishes')->whereNotNull('confirmed_at')->where(fn ($q) => $q->whereNull('told_at')->orWhereNotNull('failed_at'))->selectRaw('product_id, `option` AS size, COUNT(*) AS people')->groupBy('product_id', 'option')->get() : [] as $row) {
            $waiting[(int) $row->product_id][(string) $row->size] = (int) $row->people;
        }

        return $waiting;
    }

    /** @return list<array<string, mixed>> for the download in their account */
    public static function exported(string $emailHash): array
    {
        return ! self::ready() ? [] : array_values(ShopRestockWish::query()->with('product')->where('email_hash', $emailHash)->orderBy('id')->get()->map(fn (ShopRestockWish $w) => [
            'product' => $w->product?->name, 'size' => $w->option === '' ? null : $w->option, 'email' => $w->email, 'you_agreed_to' => $w->consent, 'asked' => $w->asked_at->toAtomString(), 'confirmed' => $w->confirmed_at?->toAtomString()])->all());
    }
}
