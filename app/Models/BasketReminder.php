<?php

namespace App\Models;

use App\Support\Shop;
use App\Support\ShopSwitch;
use App\Support\Tables;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

/**
 * A customer's yes to one email when they leave something in the cart. Stopping deletes it.
 *
 * @property int $id
 * @property string $uuid
 * @property string $email_hash
 * @property string $email
 * @property string $consent the words they said yes to
 * @property \Illuminate\Support\Carbon $consented_at
 * @property \Illuminate\Support\Carbon|null $reminded_at
 */
class BasketReminder extends Model
{
    public const CONSENT = 'Email me once when I leave something in my cart. I can stop this at any time, with one click in the email.';

    protected $fillable = ['uuid', 'email_hash', 'email', 'consent', 'consented_at', 'reminded_at'];

    protected $hidden = ['email_hash', 'email'];

    protected function casts(): array
    {
        return ['email' => 'encrypted', 'consented_at' => 'datetime', 'reminded_at' => 'datetime'];
    }

    public static function open(): bool
    {
        return ShopSwitch::Reminders->isOn() && Shop::enabled() && Tables::ready('basket_reminders') && Tables::ready('customer_baskets');
    }

    public static function of(string $customer): ?self
    {
        return Tables::ready('basket_reminders') ? self::query()->where('email_hash', $customer)->first() : null;
    }

    /** No sign-in needed: whoever has the email can stop it. */
    public function stopUrl(): string
    {
        return URL::signedRoute('shop.reminder.stop', ['uuid' => $this->uuid]);
    }
}
