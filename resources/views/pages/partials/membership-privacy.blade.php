{{-- Owner's text for the privacy page. Keep it true to App\Services\Membership (what is stored, and prune()). --}}
<section class="article-body" id="membership">
    <h2>Membership and gifts</h2>
    <p>This applies only if you become a member, give a membership or receive one.</p>
    <ul>
        <li><strong>Information:</strong> Your email address, the plan you chose, what you paid and when, and until when your membership runs. For a gift, also your name, your message and your friends’ email addresses. We store email addresses and gift messages encrypted.</li>
        <li><strong>Payment:</strong> You pay on the page of <a href="https://paystack.com/">Paystack</a>, our payment company. We send Paystack your email address, the amount and an order number. You give your card details to Paystack. We never see or store them. Paystack may process your information in Nigeria and other countries, under its own privacy policy.</li>
        <li><strong>Why:</strong> To give you your membership, renew it until you stop it, send receipts and gifts, and keep our accounts.</li>
        <li><strong>Basis:</strong> Our agreement with you, and our legal duty to keep payment records. For friends who receive a gift, our legitimate interest in delivering it.</li>
        <li><strong>How long:</strong> We delete orders that were never paid after 30 days. We delete your friends’ addresses, your name and your message {{ (int) config('membership.gift_valid_months') + 1 }} months after you pay for a gift. We keep members’ details and payment records as long as accounting and tax rules require.</li>
    </ul>
    <p>If someone gave us your address for a gift, we use it only to send you that gift. We do not add you to a newsletter, and you can ignore the email.</p>
    <p>You can stop the renewal at any time in <a href="{{ route('reader') }}">My account</a>. To see, correct or delete your information, use the <a href="{{ route('contact', ['category' => 'privacy']) }}">privacy request form</a>. We may have to keep the payment record.</p>
</section>
