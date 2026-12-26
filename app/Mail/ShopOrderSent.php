<?php

namespace App\Mail;

use App\Models\Shipment;
use App\Models\ShopOrder;
use App\Services\Shop\Shipping\Parcels;
use Illuminate\Mail\Mailable;

final class ShopOrderSent extends Mailable
{
    use SpeaksTheirLanguage;

    /** @param  Shipment|null  $parcel  null for an order that is sent as a whole */
    public function __construct(public readonly ShopOrder $order, public readonly ?Shipment $parcel = null) {}

    public function build(): self
    {
        $collect = $this->order->pickup !== null;
        $rest = $this->parcel !== null && $this->order->sent_at === null && array_filter(Parcels::left($this->order)) !== [];

        return $this->say($this->order->language, $collect ? 'Your order is ready to collect' : 'Your order is on its way', 'mail.shop-sent', ['collect' => $collect, 'rest' => $rest]);
    }
}
