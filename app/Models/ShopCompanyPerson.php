<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Somebody who buys for a company, known by the account they sign in with.
 *
 * @property int $id
 * @property int $company_id
 * @property string $email_hash
 * @property string $email
 * @property string $name
 * @property bool $is_main looks after the people of the company
 * @property bool $may_order
 * @property-read ShopCompany $company
 */
class ShopCompanyPerson extends Model
{
    protected $table = 'shop_company_people';

    protected $fillable = ['company_id', 'email_hash', 'email', 'name', 'is_main', 'may_order'];

    protected $hidden = ['email_hash', 'email', 'name'];

    protected $attributes = ['is_main' => false, 'may_order' => false];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'name' => 'encrypted', 'is_main' => 'boolean', 'may_order' => 'boolean'];
    }

    /** @return BelongsTo<ShopCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(ShopCompany::class, 'company_id');
    }
}
