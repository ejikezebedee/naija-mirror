{{-- Text for the privacy page. Keep it true to App\Services\Shop\ShopCheckout (what is stored, and prune()). A part that is switched off keeps its sentence while something of it is still stored. --}}
@php($has = \App\Support\Tables::hasRows(...))
<section class="article-body" id="shop">
    <h2>The shop</h2>
    <p>This applies only if you buy or download something from our shop.</p>
    <ul>
        <li><strong>Information:</strong> Your email address, what you bought, what you paid and when. If we send you a parcel, also your name, address and phone number. We store your email address, name, address and phone number encrypted. If you write a gift message or details for the bill, we store them encrypted too.@if(\App\Support\Shop::taxes() !== []) Where tax depends on your country, we keep the country with the payment record.@endif</li>
        <li><strong>Payment:</strong> You pay on the page of <a href="https://paystack.com/">Paystack</a>, our payment company. We send Paystack your email address, the amount and an order number. You give your card details to Paystack. We never see or store them.</li>
        @if(\App\Services\Shop\Payments\Attempts::ready())
        <li><strong>Each time you try to pay:</strong> We keep the day, the amount, whether it worked, Paystack’s number for it, its fee and the way you paid, such as card or bank transfer.@if(\App\Services\Shop\Payments\Refunds::on()) If we give you money back, we tell Paystack which payment, how much and your order number. We keep the amount, the day, our reason and which of our staff did it.@endif If your bank questions a payment, we keep that it did.</li>
        @endif
        <li><strong>Why:</strong> To give you what you bought, send your receipt and parcel, help you if something goes wrong, and keep our accounts. We give your name, address and phone number to the company that delivers your parcel.@if(\App\Services\Shop\Shipping\Parcels::isOn()) For a parcel to another country, they are also on the customs paper, with what is in the parcel. If a parcel has a tracking number, we keep it with your order and send it to you.@endif</li>
        <li><strong>Basis:</strong> Our agreement with you, and our legal duty to keep payment records.</li>
        <li><strong>How long:</strong> We delete orders that were never paid after 30 days. We delete your name, address, phone number, @if(\App\Services\Shop\Shipping\Parcels::isOn())tracking number, @endif gift message and the details of the bill 13 months after you pay. We keep payment records as long as accounting and tax rules require.</li>
        @if(\App\Support\ShopSwitch::Supply->isOn() && \App\Support\ShopSwitch::DirectSupply->isOn())
        <li><strong>If a supplier sends your parcel:</strong> Some products are made or packed by a supplier, who sends them straight to you. We give that supplier your name, address and phone number for this parcel only. Our site shows them to the supplier until the parcel arrives, at most {{ \App\Models\SupplierOrder::ADDRESS_DAYS }} days after it was marked as sent. They do not get your email address or see what you paid.</li>
        @endif
        @if(\App\Models\Product::studioIsOpen())
        <li><strong>If you design a T-shirt:</strong> We keep your designs, the pictures you upload and what you approve. Only you and our staff who prepare orders can see them, and we give the design you order to the company that prints it. Without an account we delete them {{ \App\Services\Studio\Studio::KEPT }} days after your last change. With an account your designs stay until you delete them or your account. Pictures no design uses, and approved designs nobody ordered, go after {{ \App\Services\Studio\Studio::KEPT }} days. A design you order stays with the order.</li>
        @endif
        @if(\App\Models\ShopWish::open() || $has('shop_wishes'))
        <li><strong>If you use a wish list:</strong> We keep which products are on it with your account, until you take them off or delete your account.</li>
        @endif
        @if(\App\Models\ProductReview::open() || $has('product_reviews'))
        <li><strong>If you write a review:</strong> We keep your stars, your words, the name you write with them, and which order it belongs to. Everyone can read the stars, words, name and date once we approve them. You can change or delete your review on the product’s page. It is also deleted with your account.</li>
        @endif
        @if(\App\Models\BasketReminder::open() || $has('basket_reminders'))
        <li><strong>If you ask for a reminder of your cart:</strong> We keep your email address encrypted, the words you agreed to and when, and when we last wrote to you. We use it only to email you once when you leave something in your cart. You can stop it with one click in the email or in your account. Then we delete it.</li>
        @endif
        @if(\App\Services\Shop\Loyalty::open() || $has('loyalty_entries'))
        <li><strong>If you collect points:</strong> We keep with your account when you got or used points and for which order. We delete this with your account.</li>
        @endif
        @if(\App\Services\Shop\Partners::open('friend') || \App\Services\Shop\Partners::open('affiliate') || (\App\Services\Shop\Partners::ready() && \App\Models\ShopOrder::query()->whereNotNull('partner_id')->exists()))
        <li><strong>If you come through a link of a friend or partner:</strong> We remember it in your session, and with your order if you buy, so that they get their reward. They see that somebody bought, never who.</li>
        @endif
        @if(\App\Services\Shop\Partners::open('affiliate') || (\App\Services\Shop\Partners::ready() && \App\Models\ShopPartner::query()->where('kind', 'affiliate')->exists()))
        <li><strong>If you are our partner:</strong> We keep your name, email address and what you wrote to us, how often your link was opened, and what you earned and were paid. We store your email address and your text encrypted. If you delete your account, we keep only the payment records.</li>
        @endif
    </ul>
    <p>Your cart and what you save for later are kept in your session.@if(\App\Support\ShopSwitch::Baskets->isOn()) If you are signed in, they are kept with your account, so you find them on every device. We delete them {{ \App\Models\CustomerBasket::KEPT }} days after your last change, or with your account.@endif @if(\App\Support\ShopSwitch::Looked->isOn()) Which products you looked at is kept only in your session, to show them to you again.@endif The currency you choose is kept in your browser. Buying does not add you to a newsletter. If you tick its box at the checkout, we send you an email to confirm it first. To see, correct or delete your information, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>. We may have to keep the payment record.</p>
</section>
