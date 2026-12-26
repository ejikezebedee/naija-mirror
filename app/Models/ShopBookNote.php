<?php

namespace App\Models;

use App\Support\Money;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money that the site cannot know about, typed by the owner. It is booked like everything else; taking it back books the
 * opposite, and the note stays.
 *
 * @property int $id
 * @property string $kind
 * @property \Illuminate\Support\Carbon $day
 * @property string $currency
 * @property int $amount_minor
 * @property string|null $about
 * @property int|null $order_id
 * @property int|null $item_id
 * @property int|null $quantity
 * @property int|null $product_id
 * @property int|null $purchase_id
 * @property int|null $movement_id a line of the stock history
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $withdrawn_at
 * @property-read ShopOrder|null $order
 * @property-read Product|null $product
 */
class ShopBookNote extends Model
{
    /** kind => what it is called, the account it goes to, the account it comes from, and what it needs. */
    public const KINDS = [
        'advertising' => ['Advertising', 'advertising', 'bank', null],
        'packaging' => ['Boxes, bags and labels', 'packaging', 'bank', null],
        'returns' => ['What a return cost you', 'returns', 'bank', null],
        'delivery' => ['A carrier, for one order', 'delivery_cost', 'bank', 'order'],
        'other' => ['Other running costs (rent, software, your adviser)', 'other', 'bank', null],
        'purchase_paid' => ['You paid a purchase', 'payable', 'bank', 'purchase'],
        'payout' => ['The payment company paid money to your bank', 'bank', 'paystack', null],
        'fee' => ['A fee of the payment company', 'fees', 'paystack', null],
        'chargeback' => ['A buyer’s bank took money back', 'chargebacks', 'paystack', 'order'],
        'chargeback_won' => ['A buyer’s bank gave that money back to you', 'paystack', 'chargebacks', 'order'],
        'tax_paid' => ['You paid tax to the tax office', 'tax', 'bank', null],
        'put_in' => ['You put your own money in', 'bank', 'own', null],
        'taken_out' => ['You took money out for yourself', 'own', 'bank', null],
        // Only from the list of what is missing.
        'pieces' => ['What the pieces of an order cost', 'goods', 'own', 'item'],
        'lost' => ['What lost, damaged or used pieces cost', 'lost_stock', 'own', 'movement'],
        'purchase_delivery' => ['The delivery of a purchase', 'supplier_delivery', 'payable', 'purchase'],
        'dispute_over' => ['A buyer’s bank asked, and took nothing', 'chargebacks', 'paystack', 'order'],
    ];

    /** Typed only from the list of what is missing. */
    public const GAPS = ['pieces', 'lost', 'purchase_delivery', 'dispute_over'];

    protected $fillable = ['form', 'kind', 'day', 'currency', 'amount_minor', 'about', 'order_id', 'item_id', 'quantity', 'product_id', 'purchase_id', 'movement_id', 'user_id', 'withdrawn_at', 'withdrawn_by'];

    protected function casts(): array
    {
        return ['day' => 'date', 'amount_minor' => 'integer', 'order_id' => 'integer', 'item_id' => 'integer', 'quantity' => 'integer', 'product_id' => 'integer', 'purchase_id' => 'integer', 'movement_id' => 'integer', 'withdrawn_at' => 'datetime'];
    }

    /** Before the table is there, its address leads nowhere. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return Tables::ready($this->getTable()) ? parent::resolveRouteBinding($value, $field) : null;
    }

    public function label(): string
    {
        return self::KINDS[$this->kind][0] ?? $this->kind;
    }

    public function amount(): string
    {
        return Money::label($this->amount_minor, $this->currency);
    }

    /** @return BelongsTo<ShopOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'order_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
