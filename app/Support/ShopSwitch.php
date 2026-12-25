<?php

namespace App\Support;

use App\Models\Setting;

/**
 * The shop's own switches, on the Shop screen. A new part of the shop adds a case here and asks isOn(); the owner then
 * turns it off without a release. Kept as settings, so every change has its old value and who made it. The switch for
 * the whole shop is features.shop in Publisher settings.
 */
enum ShopSwitch: string
{
    case Orders = 'orders';

    case Arrivals = 'arrivals';

    case Bestsellers = 'bestsellers';

    case Studio = 'studio';

    case Holds = 'holds';

    case Later = 'later';

    case LowAlerts = 'low_alerts';

    case Discounts = 'discounts';

    case Gifts = 'gifts';

    case Baskets = 'baskets';

    public function label(): string
    {
        return match ($this) {
            self::Orders => 'Take new orders',
            self::Arrivals => 'Show “New arrivals” in the shop',
            self::Bestsellers => 'Show “Bestsellers” in the shop',
            self::Studio => 'Let customers design their own T-shirt',
            self::Holds => 'Keep a piece for a buyer while they pay',
            self::Later => 'Sell what comes later (preorders)',
            self::LowAlerts => 'Email me when something runs low',
            self::Discounts => 'Discounts and codes',
            self::Gifts => 'Gift wrapping and gift messages',
            self::Baskets => 'Keep a customer’s cart in their account',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::Orders => 'Off: the shop stays open to look at, and products say “Available soon”. People who ordered already can still pay and download.',
            self::Arrivals => 'Your four newest products, once at least eight are on show.',
            self::Bestsellers => 'The four products that sold most in the last 90 days, counted from real paid orders. It appears once four different products have sold and at least eight are on show. Featured products are not repeated in it.',
            self::Studio => 'Only for T-shirts where you entered what your printer can print. Off: nobody can start or open a design; orders already made keep theirs.',
            self::Holds => 'For '.\App\Services\Shop\ShopCheckout::HOLD_MINUTES.' minutes after the payment page opens, nobody else can pay for the same last piece.',
            self::Later => 'Only for products where you wrote what the buyer must know, on their stock page. Off: they are sold out when none is left.',
            self::LowAlerts => 'One email to the address for new orders when a size falls to your number. The list on the stock page is always there.',
            self::Discounts => 'Only the ones you made. Off: none of them counts, and nobody is asked for a code.',
            self::Gifts => 'Only when you entered a price for it, on the Checkout page.',
            self::Baskets => 'Signed-in customers find their cart on every device. Off: a cart lives two hours in one browser.',
        };
    }

    public function isOn(): bool
    {
        return (bool) Setting::get($this->key(), true);
    }

    public function key(): string
    {
        return 'shop.switch.'.$this->value;
    }
}
