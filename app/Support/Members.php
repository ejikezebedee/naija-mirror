<?php

namespace App\Support;

use App\Enums\MembershipPlan;
use App\Models\Article;
use App\Models\Media;
use App\Models\Membership;
use App\Models\Setting;
use App\Services\Membership\PaymentGateway;
use Illuminate\Support\Arr;

/**
 * What the pages need to know about membership: is it open, what does it cost, and is this reader a member. A member is a
 * reader signed in with the emailed code whose membership has not run out. Signed-in readers never get pages from the
 * shared page cache (CacheAnonymousPages), so what a member sees is never kept for anyone else.
 */
final class Members
{
    public const HEADLINE = 'Keep the Mirror clear';

    public const INTRO = 'Members pay for the reporting, the videos and the podcast you find here.';

    public const BENEFITS = "Read and watch without adverts on this site\nOpen members-only videos, episodes and stories\nSee selected stories before everyone else";

    private const MEMO = 'nm.membership';

    /** The payment company for new orders, or the named one (a member stays with the company that charges them). */
    public static function gateway(?string $key = null): ?PaymentGateway
    {
        $class = config('membership.gateways')[$key ?? (string) config('membership.gateway')] ?? null;
        $gateway = $class === null ? null : app($class);

        return $gateway instanceof PaymentGateway && $gateway->isActive() ? $gateway : null;
    }

    public static function isPractice(): bool
    {
        return self::gateway()?->key() === 'practice';
    }

    public static function enabled(): bool
    {
        return (bool) Setting::get('features.membership', true) && Tables::ready('memberships');
    }

    /** Whether people can join now: switched on, with a price, and a payment company to pay. Else nothing is offered. */
    public static function open(): bool
    {
        return self::enabled() && self::plans() !== [] && self::gateway() !== null;
    }

    /** Where the price of a plan in a currency is kept. */
    public static function priceKey(MembershipPlan $plan, string $currency): string
    {
        return 'membership.price_'.$plan->value.($currency === 'NGN' ? '' : '_'.mb_strtolower($currency));
    }

    public static function price(MembershipPlan $plan, string $currency): ?int
    {
        $price = (int) Setting::get(self::priceKey($plan, $currency), 0);

        return $price > 0 ? $price : null;
    }

    /** Whether the payment account can take dollars. Off until the newsroom says so: Paystack refuses them for most accounts. If not, dollar and euro buyers pay in naira. */
    public static function chargesDollars(): bool
    {
        return (bool) Setting::get('membership.charge_usd', false);
    }

    /**
     * The currencies a reader can choose, the first one chosen already. Only those with a price for every plan on offer,
     * and only when their buyers can be charged.
     *
     * @return list<string>
     */
    public static function currencies(): array
    {
        return array_values(array_filter(array_keys(Money::WORLD), fn (string $c) => self::isPriced($c) && self::chargeCurrency($c) !== null));
    }

    /**
     * The currency really charged to someone who chose this one. A payment company takes only some (Paystack has no euro);
     * then the price in dollars is charged, else the price in naira, and the page says so before they pay.
     */
    public static function chargeCurrency(string $chosen): ?string
    {
        $takes = array_diff(self::gateway()?->currencies() ?? array_keys(Money::WORLD), self::chargesDollars() ? [] : ['USD']);
        foreach ([$chosen, 'USD', 'NGN'] as $currency) {
            if (in_array($currency, $takes, true) && self::isPriced($currency)) {
                return $currency;
            }
        }

        return null;
    }

    /** "$5", or "about €5" when another currency is charged. */
    public static function priceLabel(MembershipPlan $plan, string $currency): string
    {
        return (self::chargeCurrency($currency) === $currency ? '' : 'about ').Money::label((int) self::price($plan, $currency), $currency);
    }

    /** @return array<string, string> plan => "$5, about €5 or ₦2,000 a month", only plans with a price */
    public static function plans(): array
    {
        $plans = [];
        $currencies = self::currencies();
        foreach ($currencies === [] ? [] : self::offered() as $plan) {
            $plans[$plan->value] = Arr::join(array_map(fn (string $c) => self::priceLabel($plan, $c), $currencies), ', ', ' or ').' '.$plan->per();
        }

        return $plans;
    }

    /** @return list<MembershipPlan> plans with a price in any currency */
    private static function offered(): array
    {
        return array_values(array_filter(MembershipPlan::cases(), fn (MembershipPlan $plan) => collect(Money::WORLD)->keys()->contains(fn (string $c) => self::price($plan, $c) !== null)));
    }

    private static function isPriced(string $currency): bool
    {
        $offered = self::offered();

        return $offered !== [] && collect($offered)->every(fn (MembershipPlan $plan) => self::price($plan, $currency) !== null);
    }

    public static function headline(): string
    {
        return (string) (Setting::get('membership.headline') ?: self::HEADLINE);
    }

    public static function intro(): string
    {
        return (string) (Setting::get('membership.intro') ?: self::INTRO);
    }

    /** The picture beside the invitation: the one chosen for membership, else the About picture. */
    public static function photo(): ?Media
    {
        $id = Setting::get('membership.photo_media_id');
        $media = $id ? Media::forSaleOnly(Media::query()->find($id)) : null;

        return $media?->isPublic() ? $media : Media::forSaleOnly(Rooms::aboutPhoto());
    }

    /** @return list<string> */
    public static function benefits(): array
    {
        $lines = preg_split('/\R/', (string) (Setting::get('membership.benefits') ?: self::BENEFITS)) ?: [];

        return array_slice(array_values(array_filter(array_map('trim', $lines))), 0, 8);
    }

    /** This reader's active membership, or null. Looked up once per request, and only for readers who signed in. */
    public static function current(): ?Membership
    {
        $request = request();
        $hash = $request->hasSession() ? $request->session()->get('reader_hash') : null;
        if (! is_string($hash) || ! Tables::ready('memberships')) {
            return null;
        }
        $memo = $request->attributes->get(self::MEMO);
        if (! is_array($memo) || $memo[0] !== $hash) {
            $memo = [$hash, Membership::query()->active()->where('email_hash', $hash)->first()];
            $request->attributes->set(self::MEMO, $memo);
        }

        return $memo[1];
    }

    /**
     * The signed-in reader's membership that may still be charged, also after it ran out (a card that failed is tried
     * again): they must always be able to stop it.
     */
    public static function renewing(): ?Membership
    {
        $hash = request()->hasSession() ? request()->session()->get('reader_hash') : null;

        return is_string($hash) && Tables::ready('memberships') ? Membership::query()->where('email_hash', $hash)->where('renews', true)->first() : null;
    }

    /**
     * Whether a story is kept for members now. Only while people can join: with membership switched off, or no way to pay,
     * nothing is locked. Feeds, the public API and structured data use this too, since they are read by everyone.
     */
    public static function locks(Article $article): bool
    {
        return $article->isForMembers() && self::open();
    }

    /** Members, and newsroom staff checking the page. */
    public static function mayRead(Article $article): bool
    {
        return ! self::locks($article) || self::current() !== null || (bool) request()->user()?->canAccess('newsroom.access');
    }
}
