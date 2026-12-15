<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A company or person that buys advertising. Business contact details only.
 *
 * @property int $id
 * @property string $name
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string|null $billing_address
 * @property string|null $notes
 * @property bool $is_active
 * @property Carbon $created_at
 */
class Advertiser extends Model
{
    protected $fillable = ['name', 'contact_name', 'contact_email', 'contact_phone', 'billing_address', 'notes', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return HasMany<AdCampaign, $this> */
    public function campaigns(): HasMany
    {
        return $this->hasMany(AdCampaign::class);
    }

    /** @return HasMany<AdInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(AdInvoice::class);
    }

    /** People who sign in to the advertiser portal for this advertiser. @return BelongsToMany<User, $this> */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'advertiser_users')->withTimestamps();
    }

    /** @return HasMany<AdvertiserInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(AdvertiserInvitation::class);
    }

    /** @return HasMany<SponsoredRequest, $this> */
    public function sponsoredRequests(): HasMany
    {
        return $this->hasMany(SponsoredRequest::class);
    }

    /**
     * The active advertiser a portal user acts for, or null (not an advertiser account, not linked, or switched off).
     * Every portal query is scoped to this advertiser's id.
     */
    public static function forUser(?User $user): ?self
    {
        if ($user === null || ! $user->canAccess('advertisers.portal')) {
            return null;
        }
        $id = \Illuminate\Support\Facades\DB::table('advertiser_users')->where('user_id', $user->id)->value('advertiser_id');

        return $id === null ? null : self::query()->whereKey($id)->where('is_active', true)->first();
    }
}
