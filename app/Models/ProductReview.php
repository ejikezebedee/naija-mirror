<?php

namespace App\Models;

use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a buyer wrote about a product. Only someone with a paid order for it can write one, staff cannot write or change
 * one, and nobody else sees it before a colleague approved it.
 *
 * @property int $id
 * @property int $product_id
 * @property int|null $order_id
 * @property string $email_hash
 * @property string $name
 * @property int $stars
 * @property string $text
 * @property 'waiting'|'approved'|'refused' $status
 * @property int|null $decided_by
 * @property \Illuminate\Support\Carbon|null $decided_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Product|null $product
 * @property-read User|null $decider
 */
class ProductReview extends Model
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const REFUSED = 'refused';

    /** How many a product page shows; the stars count all of them. */
    public const SHOWN = 20;

    protected $attributes = ['status' => self::WAITING];

    protected $fillable = ['product_id', 'order_id', 'email_hash', 'name', 'stars', 'text', 'status', 'decided_by', 'decided_at'];

    protected $hidden = ['email_hash'];

    protected function casts(): array
    {
        return ['stars' => 'integer', 'order_id' => 'integer', 'decided_at' => 'datetime'];
    }

    public static function open(): bool
    {
        return ShopSwitch::Reviews->isOn() && Tables::ready('product_reviews');
    }

    /**
     * The approved ones of a product, or null when there are none: then no stars are shown anywhere.
     *
     * @return array{count: int, average: float, latest: Collection<int, self>}|null
     */
    public static function about(Product $product): ?array
    {
        if (! self::open()) {
            return null;
        }
        $approved = fn () => self::query()->where('product_id', $product->id)->where('status', self::APPROVED);
        $count = $approved()->count();

        return $count === 0 ? null : ['count' => $count, 'average' => round((float) $approved()->avg('stars'), 1), 'latest' => $approved()->latest('id')->limit(self::SHOWN)->get()];
    }

    /** @return array<int, array{average: float, count: int}> of all approved ones, by product id */
    public static function averages(): array
    {
        return ! self::open() ? [] : self::query()->where('status', self::APPROVED)->groupBy('product_id')->selectRaw('product_id, AVG(stars) as average, COUNT(*) as many')->toBase()->get()
            ->mapWithKeys(fn (object $r) => [(int) $r->product_id => ['average' => round((float) $r->average, 1), 'count' => (int) $r->many]])->all();
    }

    /** The paid order that lets this customer write about the product. */
    public static function proof(Product $product, string $reader): ?ShopOrder
    {
        return ShopOrder::query()->where('email_hash', $reader)->where('status', ShopOrder::PAID)->whereHas('items', fn ($q) => $q->where('product_id', $product->id))->latest('id')->first();
    }

    /** What a colleague read before they decided. The writer can change the words at any time. */
    public function seen(): string
    {
        return hash('sha256', (string) json_encode([$this->id, $this->stars, $this->name, $this->text]));
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
