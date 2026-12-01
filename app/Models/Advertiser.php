<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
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
}
