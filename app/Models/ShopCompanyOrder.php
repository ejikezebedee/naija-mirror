<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which company an order was for.
 *
 * @property int $id
 * @property int $order_id
 * @property int $company_id
 * @property int|null $person_id
 * @property string|null $po_number their own number for it
 * @property-read ShopOrder $order
 * @property-read ShopCompany $company
 * @property-read ShopCompanyPerson|null $person
 */
class ShopCompanyOrder extends Model
{
    protected $fillable = ['order_id', 'company_id', 'person_id', 'po_number'];

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return BelongsTo<ShopCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(ShopCompany::class, 'company_id');
    }

    /** @return BelongsTo<ShopCompanyPerson, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(ShopCompanyPerson::class, 'person_id');
    }
}
