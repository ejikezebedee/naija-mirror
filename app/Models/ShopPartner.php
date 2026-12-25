<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Somebody who brings buyers with a link or a code: a customer who invites friends, or a partner with a commission.
 *
 * @property int $id
 * @property 'friend'|'affiliate' $kind
 * @property string $email_hash
 * @property string $code
 * @property string|null $name
 * @property string|null $email only of partners, so the owner can pay them
 * @property string|null $about how a partner tells people about the shop
 * @property 'asked'|'active'|'refused'|'stopped' $status
 * @property int $visits how often the link was opened; nothing about who opened it
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class ShopPartner extends Model
{
    public const FRIEND = 'friend';

    public const AFFILIATE = 'affiliate';

    public const ASKED = 'asked';

    public const ACTIVE = 'active';

    public const REFUSED = 'refused';

    public const STOPPED = 'stopped';

    /** Where a visitor's own session keeps the code of the link they came through. */
    public const SESSION = 'shop.partner';

    /** Without letters and numbers that look alike. */
    public const CODE = '/^[FP]-[A-HJ-NP-Z2-9]{6}$/';

    protected $fillable = ['kind', 'email_hash', 'code', 'name', 'email', 'about', 'status', 'visits'];

    protected $hidden = ['email_hash', 'email', 'about'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'about' => 'encrypted', 'visits' => 'integer'];
    }

    public static function freeCode(string $kind): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = ($kind === self::FRIEND ? 'F-' : 'P-').collect(range(1, 6))->map(fn () => $letters[random_int(0, strlen($letters) - 1)])->join('');
        } while (self::query()->where('code', $code)->exists() || ShopDiscount::query()->where('code', $code)->exists());

        return $code;
    }

    /** Their account is deleted: the person goes, and only what was earned and paid stays, as the accounts need it. */
    public static function forget(string $customer): void
    {
        foreach (self::query()->where('email_hash', $customer)->get() as $partner) {
            if ($partner->commissions()->doesntExist() && $partner->payouts()->doesntExist()) {
                $partner->delete();

                continue;
            }
            $partner->update(['email_hash' => hash('sha256', 'gone|'.bin2hex(random_bytes(16))), 'name' => null, 'email' => null, 'about' => null, 'status' => self::STOPPED]);
        }
    }

    public function link(): string
    {
        return route('shop.with', $this->code);
    }

    /** @return HasMany<AffiliateCommission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(AffiliateCommission::class, 'partner_id');
    }

    /** @return HasMany<AffiliatePayout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(AffiliatePayout::class, 'partner_id');
    }

    /**
     * What the owner owes this partner now, by currency: approved and not paid, less what was paid for orders refunded later.
     *
     * @return array<string, int>
     */
    public function owed(): array
    {
        return $this->commissions()->whereIn('status', [AffiliateCommission::APPROVED, AffiliateCommission::OWED])->get()->groupBy('currency')
            ->map(fn ($of) => self::sum($of))->sortKeys()->all();
    }

    /** @param  \Illuminate\Support\Collection<int, AffiliateCommission>  $lines  of one currency, approved or owed back */
    public static function sum(\Illuminate\Support\Collection $lines): int
    {
        return (int) $lines->sum(fn (AffiliateCommission $c) => $c->status === AffiliateCommission::OWED ? -$c->amount_minor : $c->amount_minor);
    }
}
