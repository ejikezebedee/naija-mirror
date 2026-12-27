<?php

namespace App\Mail;

use App\Models\ShopReturn;
use App\Services\Shop\Returns\ReturnRules;
use Illuminate\Mail\Mailable;

/** Tells the buyer how their return stands. Their own words are never repeated in an email. */
final class ReturnNews extends Mailable
{
    use SpeaksTheirLanguage;

    public function __construct(public readonly ShopReturn $return, public readonly string $what) {}

    public function build(): self
    {
        $number = $this->return->number;

        return $this->say($this->return->order->language, match ($this->what) {
            'asked' => $this->return->isByShop() ? 'We cancelled your order '.$this->return->order->number() : ($this->return->kind === ShopReturn::WITHDRAWAL ? 'We got your withdrawal, '.$number : 'We got your return request, '.$number),
            'approved' => 'We accepted your return '.$number,
            'refused' => 'About your return '.$number,
            'received' => 'Your return '.$number.' arrived',
            'money' => 'We gave you '.$this->return->money().' back',
            default => 'News about your return '.$number,
        }, 'mail.shop-return', ['order' => $this->return->order, 'items' => $this->return->items()->with('line.product')->get(), 'rules' => ReturnRules::all()]);
    }
}
