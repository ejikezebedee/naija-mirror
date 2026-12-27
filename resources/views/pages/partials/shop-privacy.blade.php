{{-- Text for the privacy page. Keep it true to App\Services\Shop\ShopCheckout (what is stored, and prune()). A part that is switched off keeps its sentence while something of it is still stored. --}}
@php($has = \App\Support\Tables::hasRows(...))
<section class="article-body" id="shop">
    <h2>The shop</h2>
    <p>This applies only if you buy or download something from our shop.</p>
    <ul>
        <li><strong>Information:</strong> Your email address, what you bought, what you paid and when. If we send you a parcel, also your name, address and phone number. We store your email address, name, address and phone number encrypted. If you write a gift message or details for the bill, we store them encrypted too.@if(\App\Support\Shop::taxes() !== []) Where tax depends on your country, we keep the country with the payment record.@endif</li>
        <li><strong>Payment:</strong> You pay on the page of <a href="https://paystack.com/">Paystack</a>, our payment company. We send Paystack your email address, the amount and an order number. You give your card details to Paystack. We never see or store them.</li>
        @if(\App\Services\Shop\SearchWords::counts())
        <li><strong>If you search in the shop:</strong> We count which words are searched for each day, but not who searched. We delete these counts after {{ \App\Services\Shop\SearchWords::KEPT }} days. Other visitors never see what you typed.</li>
        @endif
        @if(\App\Services\Shop\Payments\Attempts::ready())
        <li><strong>Each time you try to pay:</strong> We keep the day, the amount, whether it worked, Paystack’s number for it, its fee and the way you paid, such as card or bank transfer.@if(\App\Services\Shop\Payments\Refunds::on()) If we give you money back, we tell Paystack which payment, how much and your order number. We keep the amount, the day, our reason and which of our staff did it.@endif If your bank questions a payment, we keep that it did.</li>
        @endif
        <li><strong>Why:</strong> To give you what you bought, send your receipt and parcel, help you if something goes wrong, and keep our accounts. We give your name, address and phone number to the company that delivers your parcel.@if(\App\Services\Shop\Shipping\Parcels::isOn()) For a parcel to another country, they are also on the customs paper, with what is in the parcel. If a parcel has a tracking number, we keep it with your order and send it to you.@endif</li>
        <li><strong>Basis:</strong> Our agreement with you, and our legal duty to keep payment records.</li>
        <li><strong>How long:</strong> We delete orders that were never paid after 30 days. We delete your name, address, phone number, @if(\App\Services\Shop\Shipping\Parcels::isOn())tracking number, @endif gift message and the details of the bill 13 months after you pay. We keep payment records as long as accounting and tax rules require.@if($has('shop_documents')) A payment or refund confirmation shows what you bought, your name, address and email address, and the details of the bill if you gave any. We delete all of that 13 months after you pay, and keep only its day, its amount and your order number. An invoice, credit note or cancellation shows the same, and stays as it was when we made it, also after we delete your address from your order. @if(is_int($years = \App\Models\Setting::get('shop.documents.years')) && $years > 0)We delete what is on it {{ $years }} {{ $years === 1 ? 'year' : 'years' }} after the end of the year in which we made it, and keep only its number, day and amount and your order number.@else We have not set a time for deleting it yet, so until then we keep it.@endif We store what is on all these papers encrypted.@endif</li>
        @if(\App\Support\ShopSwitch::Supply->isOn() && \App\Support\ShopSwitch::DirectSupply->isOn())
        <li><strong>If a supplier sends your parcel:</strong> Some products are made or packed by a supplier, who sends them straight to you. We give that supplier your name, address and phone number for this parcel only. Our site shows them to the supplier until the parcel arrives, at most {{ \App\Models\SupplierOrder::ADDRESS_DAYS }} days after it was marked as sent. They do not get your email address or see what you paid.</li>
        @endif
        @if(\App\Services\Shop\Returns\Returns::isOpen() || \App\Services\Shop\Returns\Returns::canWithdraw() || $has('shop_returns'))
        <li><strong>If you send something back or withdraw from an order:</strong> We keep what it is about, your reason, how it ended and, if you give them to us, your words, photos and parcel number. We store your words encrypted and take the place and time out of your photos. Only our staff who deal with your order can see them. We delete your words, photos and parcel number 13 months after it is finished, or with your account. The rest stays with the payment record.</li>
        @endif
        @if(\App\Support\ShopSwitch::DownloadWish->isOn() || \App\Support\DownloadWish::kept())
        <li><strong>If you pay for a download:</strong> We keep with your order the words with which you agreed to get it at once, and when. This stays with the payment record.</li>
        @endif
        @if(\App\Services\Shop\Files\Versions::ready())
        <li><strong>If you download something you bought:</strong> We keep which version you downloaded and when you downloaded it, so that we can keep count when a download has a limit. We do not keep from which device. If you ask for it, we email you when there is a new version. We keep this as long as your order.</li>
        @endif
        @if(\App\Services\Shop\Wholesale\Companies::isOpen() || $has('shop_companies'))
        <li><strong>If you buy for a company:</strong> We keep your company’s name, numbers and address, your name, email address and phone number, what you write to us, the prices we agree on, the offers you ask for and the orders. We store the numbers, address, names, email addresses, phone number and your words encrypted. We use all of this only to answer you and for these orders. The people of your company see its orders and offers and each other’s names. The person who looks after your company’s page also sees their email addresses. Somebody in your company can add you with your name and email address. You can leave the company on its page. We delete all of it 13 months after we said no, closed your company’s account or got a request we never answered. If you delete your account, we delete your name, email address, phone number and words. The company stays as long as somebody else belongs to it.</li>
        @endif
        <li><strong>If you order in German:</strong> We keep with your order that you read the shop in German, so that our emails about it are in German too.</li>
        @if((\App\Models\ProductRecall::ready() && \App\Support\ShopSwitch::Recalls->isOn()) || $has('product_recall_notices'))
        <li><strong>If a product you bought is recalled:</strong> We use the email address of your order to tell you about the danger and what to do. You get this email also if you do not want our newsletter. We keep with your order that we told you, and when.</li>
        @endif
        @if(\App\Services\Shop\Care\Tickets::isOpen() || $has('shop_tickets'))
        <li><strong>If you write to us about an order:</strong> We keep your messages and photos, our answers, your email address and, if you give it, your name, all stored encrypted except the photos, which only our staff who answer you and you can open. We note when we answered and whether you say it was solved. We delete all of it 13 months after the last message, or with your account.</li>
        @endif
        @if(\App\Services\Shop\Care\CustomerFile::isOn() || $has('shop_customer_notes') || $has('shop_customer_tags') || \App\Services\Shop\OrderDesk::isOn() || $has('shop_order_notes') || $has('shop_order_tags'))
        <li><strong>Notes of our staff:</strong> Our staff who answer you see your orders, returns, messages, reviews, points and what you agreed to in one place. They can add short notes and tags to help you better. We store the notes encrypted, show them to nobody else, and delete notes and tags after 13 months, or with your account. You can ask for them with the privacy request form.</li>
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
        @if(\App\Services\Shop\BackInStock::isOpen() || $has('shop_restock_wishes'))
        <li><strong>If you ask us to tell you when something is back:</strong> We keep your email address (encrypted), the product and size you asked for, the words you agreed to and when, and the language of the page. First we send you a link to confirm your address. If you do not click it, we delete your request after 2 days. We email you once when it can be bought again, and then we delete your request. We also delete it after 6 months, when you stop it with one click in the email, or when you delete your account. We use the address for nothing else.</li>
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
    <p>Your cart and what you save for later are kept in your session.@if(\App\Support\ShopSwitch::Baskets->isOn()) If you are not signed in, your browser also remembers them for {{ \App\Http\Middleware\KeepCart::DAYS }} days, so you find them when you come back. If you are signed in, they are kept with your account, so you find them on every device. We delete them {{ \App\Models\CustomerBasket::KEPT }} days after your last change, or with your account.@endif @if(\App\Support\ShopSwitch::Looked->isOn()) Which products you looked at is kept only in your session, to show them to you again.@endif The currency you choose is kept in your browser. Buying does not add you to a newsletter. If you tick its box at the checkout, we send you an email to confirm it first. To see, correct or delete your information, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>. We may have to keep the payment record.</p>
</section>
