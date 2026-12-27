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

    case Retries = 'retries';

    case Refunds = 'refunds';

    case Supply = 'supply';

    case DirectSupply = 'direct_supply';

    case Zones = 'zones';

    case Pickups = 'pickups';

    case Parcels = 'parcels';

    case Wishes = 'wishes';

    case Reviews = 'reviews';

    case Looked = 'looked';

    case Questions = 'questions';

    case Points = 'points';

    case Invites = 'invites';

    case Partners = 'partners';

    case Reminders = 'reminders';

    case Feed = 'feed';

    case Returns = 'returns';

    case Withdrawals = 'withdrawals';

    case Tickets = 'tickets';

    case Customers = 'customers';

    case Help = 'help';

    case Books = 'books';

    case Margins = 'margins';

    case Documents = 'documents';

    case Recalls = 'recalls';

    case DownloadWish = 'download_wish';

    case Quick = 'quick';

    case Suggest = 'suggest';

    case Offers = 'offers';

    case Discover = 'discover';

    case Files = 'files';

    case Rules = 'rules';

    case Wholesale = 'wholesale';

    case Channels = 'channels';

    case OrderDesk = 'order_desk';

    case Today = 'today';

    case Catalogue = 'catalogue';

    case Content = 'content';

    case BackInStock = 'back_in_stock';

    case Health = 'health';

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
            self::Baskets => 'Keep carts for later',
            self::Retries => 'Let a buyer try again after a declined payment',
            self::Refunds => 'Give money back from an order’s page',
            self::Supply => 'Supplier orders and production',
            self::DirectSupply => 'Let suppliers send parcels straight to the buyer',
            self::Zones => 'Delivery prices for certain places',
            self::Pickups => 'Let buyers collect their order',
            self::Parcels => 'Send an order in parcels, with papers to print',
            self::Wishes => 'Wish lists',
            self::Reviews => 'Reviews by buyers',
            self::Looked => 'Show “You looked at” in the cart',
            self::Questions => 'Questions and answers',
            self::Points => 'Points for customers',
            self::Invites => 'Customers can invite friends',
            self::Partners => 'Partners with a commission',
            self::Reminders => 'Reminder of a cart somebody left',
            self::Returns => 'Buyers can ask to send something back',
            self::Withdrawals => 'A page to withdraw from an order',
            self::Tickets => 'Messages of buyers, with a number and an answer',
            self::Customers => 'One page about each buyer, for your staff',
            self::Help => 'Help page of the shop',
            self::Feed => 'Product list for Google Shopping',
            self::Books => 'Books: what came in, what it cost, and what is left',
            self::Margins => 'Warn me about products that earn too little',
            self::Documents => 'Receipts and invoices for buyers',
            self::Recalls => 'Public page for recalls and safety warnings',
            self::DownloadWish => 'Ask buyers to agree before they get a download at once',
            self::Quick => 'Quick look, and a cart that slides in',
            self::Suggest => 'Suggestions while somebody searches the shop',
            self::Offers => 'Tell buyers about discounts that count by themselves',
            self::Discover => 'Help buyers find more products',
            self::Files => 'Your limits for songs and files',
            self::Rules => 'Your rules: when this happens, do that',
            self::Wholesale => 'Companies that buy many pieces',
            self::Channels => 'Files with your products for other sites',
            self::OrderDesk => 'Notes, tags, holds and corrections of orders',
            self::Today => 'The page “Today”: what waits for you',
            self::Catalogue => 'What is missing in your products, and what goes together',
            self::Content => 'Texts, banners and pages you write for the shop',
            self::BackInStock => 'Tell visitors by email when something is back',
            self::Health => 'Email me when something goes wrong with the site',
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
            self::Baskets => 'Signed-in customers find their cart on every device. Others find it again in the same browser for 30 days. Off: a cart lives two hours in one browser.',
            self::Retries => 'Only after Paystack says the payment failed. Off: one payment page for each order; after a declined payment the buyer orders again.',
            self::Refunds => 'Leave this off until it has been tried with a Paystack test account: it is not proven yet that Paystack refuses the same refund twice, and that it can find one for us when its answer got lost. Until then, give money back in your Paystack account and write it down on the order. When it is on, money goes only when somebody with the right presses the button.',
            self::Supply => 'Buyers see nothing of it. Nothing goes to a supplier unless a person approves it and sends it. Off: these pages are closed for you and for suppliers, and everything is kept.',
            self::DirectSupply => 'Off until you say yes, because the supplier then gets the buyer’s name, address and phone number. The privacy page says so while this is on.',
            self::Zones => 'Only the places you entered on the Delivery page. Off: every place has the usual prices again, also one you closed.',
            self::Pickups => 'Only at the places you entered on the Delivery page, with a price (0 = free). Off: everything is sent.',
            self::Parcels => 'Packing list, address label, several parcels for one order, and what happened to each. Off: an order has one “sent” button. What you wrote down stays.',
            self::Wishes => 'Signed-in customers can keep products on a list in their account.',
            self::Reviews => 'Only people who bought a product can write one, and it waits on the Reviews page until you approve it. Without approved reviews a product shows no stars.',
            self::Looked => 'The last products somebody opened, kept in their own browser session. Nothing is stored about them.',
            self::Questions => 'Only the ones you wrote, on the product’s page or at the end of the shop page.',
            self::Points => 'Starts only when you wrote how much to spend for one point, on the Points page. Off: nobody collects or uses points, and nobody loses any.',
            self::Invites => 'Starts only when you chose what a friend or the one who invites gets, on the Points page.',
            self::Partners => 'Starts only when you wrote the commission, on the Partners page. The site counts it; you approve it and pay it yourself.',
            self::Reminders => 'Off until you turn it on. Customers can then ask for it in their account. Only they get one email, a day after they left something in the cart, never two in a week, and stop it with one click.',
            self::Returns => 'Buyers ask on the page of their order. Nothing is promised: you say yes or no to each one. Off: nobody can ask there, and you can still finish those you have.',
            self::Withdrawals => 'A page where a buyer says that they withdraw from an order, with a confirmation by email. Laws of many countries ask shops for one, so ask your lawyer before you turn it off.',
            self::Tickets => 'Buyers write from their order or the contact form, and you answer in the office. The site reads no mailbox. Off: the contact form is as it was, and you can still finish those you have.',
            self::Customers => 'Orders, returns, messages, reviews, points, notes and tags together, only for colleagues who answer buyers. Off: these pages are closed. Notes stay until their time is over.',
            self::Help => 'Your questions and answers in one place, with how to give something back and how to write to you.',
            self::Feed => 'A list at /shop/feed.xml that Google can read. It does nothing until you open a Google Merchant Center account and give it this address. Only T-shirts with a real photo and a price are in it.',
            self::Books => 'The site writes down every sale, refund and cost once, in its own currency. Buyers see nothing of it. Off: nothing new is written, and what is there stays. Turn it on again and the site catches up.',
            self::Margins => 'On the product’s page and in the books, when a product loses money or earns less than the lowest margin you typed. A discount that sells something below it is stopped until you say that you mean it. The site never changes or suggests a price.',
            self::Documents => 'Buyers can open, print and download a paper for each order. It is called an invoice only when you have typed your details. Off: no new papers are made, and those that exist stay.',
            self::Recalls => 'Shows only what you published. Off: nobody can read a recall here, also not one that the law asks you to show.',
            self::DownloadWish => 'One box in the cart, only when a file that costs money is in it. The order keeps the exact words and the receipt confirms them. Off: nobody is asked, and buyers may keep a right to withdraw from a file they already have. Ask your lawyer before you turn it off.',
            self::Quick => 'Buyers can choose a size and add something without leaving the list. Off: every product opens on its own page, and the cart is a page.',
            self::Suggest => 'Products appear while a buyer types. The site also counts what is asked, never by whom, for your Search page. Off: the search waits for the button, and nothing is counted.',
            self::Offers => 'In the shop and on the product’s page, with every condition you set. One with a code is never shown. Off: buyers see a discount only in their cart.',
            self::Discover => '“Popular this week” and “Often bought together”, from real orders and only once there are enough. The newest reviews, good or bad. A page to compare products side by side.',
            self::Files => 'How often and how long buyers can download, what they may do with it, the preview, and emails about new versions. Only what you typed on the product’s “File and versions” page. Off: everybody who paid can download as often as they like. A refund always closes the file.',
            self::Rules => 'Only the ones you made and turned on, on the Rules page. They tell you and your staff; they never write to buyers and never touch money or prices. Off: none of them does anything.',
            self::Wholesale => 'Starts only when you wrote the words for companies, on the Companies page. They ask, you say yes, and they pay the prices you typed for them. Off: these pages are closed for companies. What they ordered stays.',
            self::Channels => 'For Facebook, TikTok, Pinterest and others, on the Other channels page. Every file there is off until you turn it on, and the site sends nothing by itself. Off: nobody can read any of them.',
            self::OrderDesk => 'For your staff only. Off: the orders are a plain list again, a hold stops nothing, and nobody writes notes. What was written stays until its time is over.',
            self::Today => 'Counted each time from your orders, stock and messages. Every colleague sees only what they work on.',
            self::Catalogue => 'A list of empty boxes for you, and on a product’s page the other products you chose. Off: the site chooses them, and your choice is kept.',
            self::Content => 'The bar at the top, blocks on the front and on collections, and pages of your own. Off: buyers see none of it, and everything is kept.',
            self::BackInStock => 'On the page of a sold-out size. A visitor confirms the address first, gets one email when the size can be bought again, and is then forgotten. The stock page shows how many people wait. Off: nobody can ask, and nothing is sent.'.(\App\Services\Shop\BackInStock::privacyTells() ? '' : ' It does not work yet, because the privacy page does not tell of it.'),
            self::Health => 'When jobs fail or wait too long, when many sign-ins to the office fail, and when the same fault comes again and again. At most one email an hour for each, with numbers only. Off: only the page “How the site runs” shows them.',
        };
    }

    public function isOn(): bool
    {
        // Refunds wait for a try with a Paystack test account (docs/SHOP.md). A supplier gets nobody's address, and nobody gets emails
        // that sell something, before the owner says yes. Everything else is on.
        return (bool) Setting::get($this->key(), ! in_array($this, [self::Refunds, self::DirectSupply, self::Reminders], true));
    }

    public function key(): string
    {
        return 'shop.switch.'.$this->value;
    }
}
