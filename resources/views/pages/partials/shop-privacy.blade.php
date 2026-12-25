{{-- Text for the privacy page. Keep it true to App\Services\Shop\ShopCheckout (what is stored, and prune()). --}}
<section class="article-body" id="shop">
    <h2>The shop</h2>
    <p>This applies only if you buy or download something from our shop.</p>
    <ul>
        <li><strong>Information:</strong> Your email address, what you bought, what you paid and when. If we send you a parcel, also your name, address and phone number. We store your email address, name, address and phone number encrypted. If you write a gift message or details for the bill, we store them encrypted too.@if(\App\Support\Shop::taxes() !== []) Where tax depends on your country, we keep the country with the payment record.@endif</li>
        <li><strong>Payment:</strong> You pay on the page of <a href="https://paystack.com/">Paystack</a>, our payment company. We send Paystack your email address, the amount and an order number. You give your card details to Paystack. We never see or store them.</li>
        <li><strong>Why:</strong> To give you what you bought, send your receipt and parcel, help you if something goes wrong, and keep our accounts. We give your name, address and phone number to the company that delivers your parcel.</li>
        <li><strong>Basis:</strong> Our agreement with you, and our legal duty to keep payment records.</li>
        <li><strong>How long:</strong> We delete orders that were never paid after 30 days. We delete your name, address, phone number, gift message and the details of the bill 13 months after you pay. We keep payment records as long as accounting and tax rules require.</li>
        @if(\App\Models\Product::studioIsOpen())
        <li><strong>If you design a T-shirt:</strong> We keep your designs, the pictures you upload and what you approve. Only you and our staff who prepare orders can see them, and we give the design you order to the company that prints it. Without an account we delete them {{ \App\Services\Studio\Studio::KEPT }} days after your last change. With an account your designs stay until you delete them or your account. Pictures no design uses, and approved designs nobody ordered, go after {{ \App\Services\Studio\Studio::KEPT }} days. A design you order stays with the order.</li>
        @endif
    </ul>
    <p>Your cart and what you save for later are kept in your session.@if(\App\Support\ShopSwitch::Baskets->isOn()) If you are signed in, they are kept with your account, so you find them on every device. We delete them {{ \App\Models\CustomerBasket::KEPT }} days after your last change, or with your account.@endif The currency you choose is kept in your browser. Buying does not add you to a newsletter. If you tick its box at the checkout, we send you an email to confirm it first. To see, correct or delete your information, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>. We may have to keep the payment record.</p>
</section>
