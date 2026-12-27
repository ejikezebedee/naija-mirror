<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * A visitor's wish for one email when a sold-out size can be bought again (App\Services\Shop\BackInStock). Nothing but the link to
 * confirm it is sent before confirmed_at; the row goes with the email.
 *
 * @property int $id
 * @property string $email_hash
 * @property string $email
 * @property int $product_id
 * @property string $option empty for a product without sizes
 * @property string|null $language
 * @property string $consent the words they said yes to
 * @property string $token_hash
 * @property string $stop_key
 * @property \Illuminate\Support\Carbon $asked_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 * @property \Illuminate\Support\Carbon|null $told_at
 * @property \Illuminate\Support\Carbon|null $failed_at the email could not be sent; it is tried again later
 * @property int $tries
 * @property-read Product|null $product
 */
class ShopRestockWish extends Model
{
    public const CONSENT = 'Email me once when this can be bought again. I can stop this at any time, with one click in the email.';

    public $timestamps = false;

    protected $fillable = ['email_hash', 'email', 'product_id', 'option', 'language', 'consent', 'token_hash', 'stop_key', 'asked_at', 'confirmed_at'];

    protected $hidden = ['email_hash', 'email', 'token_hash', 'stop_key'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'asked_at' => 'datetime', 'confirmed_at' => 'datetime', 'told_at' => 'datetime', 'failed_at' => 'datetime', 'tries' => 'integer'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** "Example shirt, M" */
    public function what(): string
    {
        return $this->product?->name.($this->option === '' ? '' : ', '.$this->option);
    }

    /** No sign-in needed: whoever has the email can stop it. */
    public function stopUrl(): string
    {
        return URL::signedRoute('shop.back.stop', ['person' => $this->stop_key]);
    }
}
