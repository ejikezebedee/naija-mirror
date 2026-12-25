<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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
 * @property string|null $country where they are
 * @property list<string>|null $ships_to
 * @property string $agreement
 * @property \Illuminate\Support\Carbon|null $agreement_on
 * @property \Illuminate\Support\Carbon|null $agreement_until
 * @property int|null $make_days how long they need to make it, as the owner was told
 * @property int|null $week_pieces how many they can make in a week, as the owner was told
 * @property string|null $quality_note
 * @property string|null $channel
 * @property \Illuminate\Support\Carbon|null $paused_at
 * @property string|null $pause_note
 * @property \Illuminate\Support\Carbon|null $checked_at somebody made sure they are who they say
 * @property int|null $checked_by
 * @property string|null $check_note
 * @property string|null $bank only with the right "shop.bank"
 */
class Supplier extends Model
{
    protected $fillable = ['name', 'contact', 'email', 'phone', 'website', 'lead_days', 'note', 'archived_at',
        'country', 'ships_to', 'agreement', 'agreement_on', 'agreement_until', 'make_days', 'week_pieces', 'quality_note', 'channel', 'paused_at', 'pause_note', 'checked_at', 'checked_by', 'check_note', 'bank'];

    protected $hidden = ['bank'];

    public const AGREEMENTS = ['none' => 'None', 'talking' => 'We are talking', 'signed' => 'Signed', 'ended' => 'Ended'];

    protected function casts(): array
    {
        return ['contact' => 'encrypted', 'email' => 'encrypted', 'phone' => 'encrypted', 'lead_days' => 'integer', 'archived_at' => 'datetime',
            'ships_to' => 'array', 'agreement_on' => 'date', 'agreement_until' => 'date', 'make_days' => 'integer', 'week_pieces' => 'integer', 'paused_at' => 'datetime', 'checked_at' => 'datetime', 'checked_by' => 'integer', 'bank' => 'encrypted'];
    }

    /** @return HasMany<SupplierProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(SupplierProduct::class)->orderBy('product_id')->orderBy('option');
    }

    /** @return HasMany<SupplierFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(SupplierFile::class)->orderByDesc('id');
    }

    /** @return HasMany<SupplierOrder, $this> */
    public function supplierOrders(): HasMany
    {
        return $this->hasMany(SupplierOrder::class)->orderByDesc('id');
    }

    /** @return BelongsToMany<User, $this> the people who see this supplier's orders on their own page */
    public function people(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'supplier_users');
    }

    /** New orders can go to them. */
    public function isUsable(): bool
    {
        return $this->archived_at === null && $this->paused_at === null;
    }

    /** @param  Builder<Supplier>  $suppliers */
    public function scopeUsable(Builder $suppliers): void
    {
        $suppliers->whereNull('archived_at')->whereNull('paused_at');
    }

    /** Making and delivering together, as the owner was told; null when neither is written down. */
    public function days(): ?int
    {
        return $this->make_days === null && $this->lead_days === null ? null : (int) $this->make_days + (int) $this->lead_days;
    }
}
