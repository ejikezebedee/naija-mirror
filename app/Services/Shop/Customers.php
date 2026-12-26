<?php

namespace App\Services\Shop;

use App\Models\CustomerAddress;
use App\Models\ShopOrder;
use App\Support\AddressFormat;
use App\Support\Cart;
use App\Support\Shop;
use App\Support\Tables;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** What a signed-in buyer keeps with us. $reader is always the session's own reader_hash, never something sent by a form. */
final class Customers
{
    public const FIELDS = ['name', 'country', 'street', 'city', 'region', 'postcode', 'phone'];

    public const NAMES = ['name' => 'full name', 'street' => 'street address', 'city' => 'town or city', 'region' => 'state or region', 'postcode' => 'postcode', 'phone' => 'phone number'];

    public static function ready(): bool
    {
        return Tables::ready('customer_addresses');
    }

    /** The one place a reader's session begins, after the emailed code or a gift. */
    public static function signIn(Session $session, string $hash): void
    {
        // A gift can be opened while somebody else is signed in.
        if ($session->has('reader_hash') && $session->get('reader_hash') !== $hash) {
            self::signOut($session);
        }
        // A new account starts at a number nobody held, so sessions of a deleted one with the same address stay ended.
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'created_at' => now()] + (self::ready() ? ['epoch' => random_int(1, 1_000_000_000)] : []));
        $profile = DB::table('reader_profiles')->where('email_hash', $hash)->first();
        $session->regenerate(true);
        $session->put(['reader_hash' => $hash, 'reader_name' => $profile->display_name ?? null, 'reader_epoch' => (int) ($profile->epoch ?? 0)]);
        Devices::start($session, $hash);
    }

    /**
     * The one place it ends, whatever the reason: signing out, signing out everywhere, or another person at the same computer.
     * Nothing of this one stays in the session, not even a code that was asked for, and the session gets a new number.
     */
    public static function signOut(Session $session): void
    {
        $code = $session->get('reader_challenge');
        if (is_string($code)) {
            Cache::forget('reader:challenge:'.$code);
        }
        Devices::stop($session);
        $session->forget(['reader_hash', 'reader_name', 'reader_epoch', 'reader_challenge', 'reader_order']);
        Cart::leave($session);
        $session->regenerate(true);
    }

    /** Whether something of this person is kept that only the emailed code may open. */
    public static function exists(string $hash): bool
    {
        return DB::table('reader_profiles')->where('email_hash', $hash)->exists()
            || (Tables::ready('shop_orders') && DB::table('shop_orders')->where('email_hash', $hash)->where('status', '!=', ShopOrder::PENDING)->exists());
    }

    /** @return array<string, list<mixed>> the rules of an address, the same at the checkout and in the account */
    public static function rules(mixed $country = null): array
    {
        $line = ['string', 'max:120', 'not_regex:/[\x00-\x1F\x7F]/'];
        $country = is_string($country) ? $country : '';

        return ['name' => ['required', ...$line], 'country' => ['required', 'string', Rule::in(array_keys(Shop::countries()))],
            'street' => ['required', ...$line], 'city' => ['required', ...$line], 'region' => [AddressFormat::needsState($country) ? 'required' : 'nullable', ...$line], 'postcode' => [...AddressFormat::postcode($country), ...$line], 'phone' => ['required', ...$line, AddressFormat::phone()]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function clean(array $data): array
    {
        return array_map(fn (string $key) => trim((string) ($data[$key] ?? '')), array_combine(self::FIELDS, self::FIELDS));
    }

    /** @return Collection<int, CustomerAddress> the usual one first */
    public function addresses(?string $reader): Collection
    {
        return $reader === null || ! self::ready() ? collect()
            : CustomerAddress::query()->where('email_hash', $reader)->orderByDesc('is_default')->orderBy('id')->get();
    }

    /**
     * Keeps an address once, however often it is sent.
     *
     * @param  array<string, string>  $address
     * @return bool false when the account is full, or gone
     */
    public function keep(string $reader, array $address, bool $default = false): bool
    {
        return DB::transaction(function () use ($reader, $address, $default): bool {
            if (! $this->hold($reader)) {
                return false;
            }
            $all = $this->addresses($reader);
            $same = $all->first(fn (CustomerAddress $kept) => $kept->address === $address);
            if ($same === null && $all->count() >= CustomerAddress::MOST) {
                return false;
            }
            $same ??= CustomerAddress::query()->create(['email_hash' => $reader, 'address' => $address, 'is_default' => $all->isEmpty()]);
            if ($default) {
                $this->makeDefault($same);
            }

            return true;
        });
    }

    /** @param  array<string, string>  $data */
    public function change(CustomerAddress $address, array $data): void
    {
        DB::transaction(function () use ($address, $data): void {
            $this->hold($address->email_hash);
            CustomerAddress::query()->whereKey($address->id)->first()?->update(['address' => $data]);
        }, 3);
    }

    public function makeDefault(CustomerAddress $address): void
    {
        DB::transaction(function () use ($address): void {
            $this->hold($address->email_hash);
            if (CustomerAddress::query()->whereKey($address->id)->exists()) {
                CustomerAddress::query()->where('email_hash', $address->email_hash)->update(['is_default' => DB::raw('CASE WHEN id = '.(int) $address->id.' THEN 1 ELSE 0 END')]);
            }
        }, 3);
    }

    public function forget(CustomerAddress $address): void
    {
        DB::transaction(function () use ($address): void {
            $this->hold($address->email_hash);
            CustomerAddress::query()->whereKey($address->id)->delete();
            $left = $this->addresses($address->email_hash);
            if ($left->isNotEmpty() && ! $left->contains(fn (CustomerAddress $kept) => $kept->is_default)) {
                $this->makeDefault($left->firstOrFail());
            }
        }, 3);
    }

    /** One change of an account at a time: everybody waits here first. False when the account was deleted. */
    private function hold(string $reader): bool
    {
        return DB::table('reader_profiles')->where('email_hash', $reader)->lockForUpdate()->first() !== null;
    }
}
