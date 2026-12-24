<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who the owner buys from. How to reach them is kept encrypted, and only people with the right "shop.purchases" see it.
 *
 * @property string $name
 * @property string|null $contact
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $website
 * @property int|null $lead_days how long they need, as the owner was told
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $archived_at
 */
class Supplier extends Model
{
    protected $fillable = ['name', 'contact', 'email', 'phone', 'website', 'lead_days', 'note', 'archived_at'];

    protected function casts(): array
    {
        return ['contact' => 'encrypted', 'email' => 'encrypted', 'phone' => 'encrypted', 'lead_days' => 'integer', 'archived_at' => 'datetime'];
    }

    /** @return HasMany<SupplierProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(SupplierProduct::class)->orderBy('product_id')->orderBy('option');
    }
}
