# The shop

Built on the same Paystack connection as membership (`docs/MEMBERSHIP-PAYMENTS.md`): the same key, notice address and
"dollars" switch. Without that connection products say "Available soon" and only free ones can be ordered.

## What the owner does

1. **Shop**, then **Add a product**: name, kind, prices, picture. Songs and digital products need the file buyers get.
   T-shirts need sizes, one on each line (`M: 10` = ten left; `M` = no limit).
2. For T-shirts, set the delivery prices on the **Shop** screen: one price per parcel, in Nigeria and to other countries.
   An empty line means the shop does not deliver there; 0 means free.
   Optional, and worth doing: pictures of the back, of a person wearing it and of the print; a size guide (`M: 52 x 72`,
   centimetres, width across the chest then length); short facts; for a song, a sample everyone may hear.
   Prices can be typed as 39.99, 39,99, $39.99 or 1,250.50 (`Money::typed`).
3. The product list says "Yes" under "On sale", or what is still needed.
4. **Orders** lists what was paid. For a parcel: post it, then press "I have sent it", which emails the buyer.
5. **Refund:** give the money back in the Paystack account, then open the order and write it down there, all of it or a part.
   Giving it back from the site itself is built and **switched off** (Shop page, "Give money back from an order's page"), because
   two things are not proven yet; see "Before refunds are switched on" below. Once on: write how much and why, then press "Give ...
   back now". Without a limit, only the owner can press it. A limit for staff is set under **Orders**, **Payments**.
6. **Payments** shows every payment and, at the top, what needs a look: paid twice, another amount, a bank's question, a refund
   that failed or waits.

## Many products, and what a product holds

- **Details:** a short line, colour, collection, tags, barcode, and facts such as material and "made in". Buyers see only what is
  filled in. The site never fills in a fact.
- **Design preview:** a T-shirt whose pictures are designs says so, on the shop page and on its own page. It is ticked for every
  new T-shirt; the owner takes it away when the pictures are photos of the real shirt.
- **Collections** are made on the Shop screen and get a page (`/shop/collection/<name>`) once one of their products is on show.
- **Archive** hides a product and keeps its history and orders; bringing it back leaves it hidden. **Copy** starts a new hidden
  product with nothing in stock and no code. **Appears at** shows a product by itself (`shop:publish-due`, every minute, UTC).
- **Changes** on the product's page lists every change with who made it (`product_changes`, never rewritten).
- **Table (CSV):** download all products, change the table, load it again (`App\Services\Shop\ProductImport`). The code says which
  product a line is about; an empty cell changes nothing; how many are left is never read; new products start hidden with 0 left;
  one line that is not clear stops the whole table.

## Finding something, and the front of the shop

- **Search** (`App\Services\Shop\ShopFinder`) reads names, codes, collections, colours, tags, materials and texts. A small
  typing mistake is understood, except in a code. Filters and the order stand in the address, so a result can be shared.
- The price filter uses the prices the owner typed in that currency and converts nothing. The page says which currency it used.
- **Front of the shop** (Shop screen): featured products, and one banner with its first and last day. A banner leads only to
  the shop's own pages. "New arrivals" and "Bestsellers" fill themselves and have a switch each: arrivals need eight products
  on show, bestsellers four different products sold in 90 days (real, paid, not refunded).

### While somebody looks around

- **Quick look, adding from the list, the cart at the side** (switch "Quick look"): pieces of pages that `public/assets/shop.js`
  fetches. Without the script every button is an ordinary link or form.
- **Search** (switch "Suggestions"): products appear while somebody types. Shop > Marketing > Search shows what people looked for
  and what found nothing. There you write other words for the same thing ("hoodie = shirt") and the words buyers see first.
  What visitors type is never shown to other visitors. One address counts once a day for the same words; no address is kept.
- **Finding more** (switch "Help buyers find more products"): "Popular this week" and "Often bought together" (from three paid orders
  on) count real orders. "What buyers say" shows the three newest approved reviews, good or bad. `/shop/compare` puts up to four
  products side by side; the choice is in the address and is not stored.
- **A discount below the lowest margin** the owner typed is stopped when it is saved, with the names of the products and a box "Sell below my
  lowest margin all the same" (`Margins::soldBelow()`). It looks at the numbers of pieces of one product where a cart pays least (where one more
  discount begins to count, and where a "buy some, get some" is full), also together with others that may count with it, in the currency we know the cost in. Not looked at: carts with several products, points, and prices
  for companies. A price that is changed later does not check old discounts again; the usual warning about the product stays.
- **Discounts that count by themselves** can be told on the pages (switch "Offers"). Codes are never shown.
- **Brand, For whom, Limited edition** are lines under "Product details". The first two become filters.
- **Tell me when it is back** (switch "Tell visitors by email when something is back", `App\Services\Shop\BackInStock`): on the page of a
  sold-out size a visitor leaves an address and presses a link in a first email. When a piece can be bought again everybody who asked
  gets one email, and the wish is deleted. The email promises no piece. Unconfirmed wishes go after 2 days, confirmed ones after
  6 months, and every email has a stop link. The stock page shows how many people wait, never who. **Nobody can ask before the privacy
  page tells of it**: the part opens by itself once `pages/partials/shop-privacy.blade.php` asks `BackInStock::isOpen()`.
- **A visitor's cart** is kept 30 days in an encrypted cookie, `nm-cart`. Nothing of a signed-in account is ever written into it.

### My account

`/reader` begins with what is new, read from the buyer's own orders. Then come orders, returns, messages, points, wishes, designs,
addresses, and where the account is signed in (`App\Services\Shop\Devices`: kind of browser and day only). One device can be signed
out on its own. A sign-in always ends through `Customers::signOut()`, so nothing of a person stays in the session.

Not built: a catalogue for reading without a connection. The service worker keeps no page a visitor opens, and `OfflinePageTest`
guards that promise.

## Working in the office: today, orders, products, texts

- **Today** (`/admin/shop/today`, `App\Services\Shop\Today`) counts what waits, straight from the records. Each colleague sees
  only what they work on; sales need the right to money, and what colleagues did needs the right to the audit log.
- **Orders** (`OrderDesk`, `OrderList`): filters, tags, one colleague, notes (encrypted, only for people who may see buyers, gone
  with the order's address), and a table to download. **Hold** keeps an order from being packed, sent or ordered at a supplier.
  Before anything is packed the address can be corrected inside the same country and delivery price, and a size changed for
  another one of the same product. Amounts never change here. For ticked orders: tag, colleague, hold, release and one packing
  list; never payments, refunds or supplier orders.
- **Table of products:** the office page first shows every change and does nothing. "Change them now" does exactly that, or shows
  the changes again when something in the shop changed meanwhile (`ProductImport::look`, `run`).
- **For ticked products:** collection, tag, and a time to appear. Prices are left out on purpose.
- **What is missing** (`/admin/shop/products/gaps`, `Catalogue`) names empty boxes. It says nothing about what the law wants.
- **Pictures first:** a product can wait for chosen pictures (`products.wants`). Until buyers could see them it is not shown, by
  any way.
- **Goes well with** (`products.related`): the owner's choice stands first under a product.
- **Texts and pages** (`/admin/shop/content`, `Contents`, table `shop_contents`): the bar on shop pages, blocks on the front and
  on collections, and pages at `/shop/page/<name>`. A draft is looked at in the real page before it is published; every published
  version is kept and can be used again. Text is never HTML, and links lead only to the shop's own pages. What the owner writes
  is not in our own German words; the translation of the site handles it like other text.
- Each part has its switch on the Shop screen. The pictures a product waits for keep counting when the switch is off.

## Customers design their own shirt

- **Opening it:** Shop, the T-shirt, "Design studio". The owner enters what the printer says (print size of each side, safe edge,
  least sharpness, text size and line) and the extra price for each printed side. Empty sides are closed; no side, no studio. The
  site suggests no number. A currency without an extra price cannot buy an own design. The switch "Design studio" closes all.
- **Designing** (`public/assets/studio.js`): text, pictures and shapes; saved while typing, in the account or 30 days for a visitor.
  The browser's drawing only helps. The picture a customer approves and the printed files are drawn by the server
  (`App\Services\Studio\DesignPrint`).
- **Approving** makes an `OrderArtwork`: its own copy of design, sizes and pictures, sealed. Nothing changes it, and the
  database refuses to delete one that was ordered.
- **Printing:** after the payment `MakePrintFiles` makes PNG (no background), SVG and PDF at 300 dots per inch. They are on the
  order's page. When that fails three times the page says so and has "Try again".
- **Limits, and why:** 40 things and 12 pictures on a side, 16 million dots a picture, 230,000 mm² a side (memory and time of the
  worker: 350 MB and 100 seconds a file at worst, measured 2026-12-24); two large pictures at a time for the whole site; nothing is
  accepted while less than 5 GB is free (`config/shop.php`).
- **Not there:** removing backgrounds, bleed, colour profiles, embroidery, a choice of shirt colour, sharing by link.
  No printer has tried the files yet.

## Stock, suppliers and purchases

Shop, then Stock. The number on the product stays the one that counts.

- **Free to sell** is what is here, less what is held for people paying now and what is owed to people who paid.
- Opening the payment page holds the pieces for 30 minutes (`ShopCheckout::hold`). Somebody who pays later than that is owed a
  piece: the order, its page and the receipt say so, and new pieces are kept for them until the parcel is marked as sent.
  One connection or email address gets pieces held 5 times in 6 hours. After that they still pay, but nothing is held for them.
- **Something changed** on a product's stock page: found, missing, used, damaged, came back, thrown away, moved. Sales and
  refunds count by themselves; a refund asks whether the pieces go back into the stock.
- **Places**: everything is at the main place until it is moved. A sale takes from the main place first.
- **Count**: write what you find; finishing the count changes the numbers. Pieces sold meanwhile stay sold.
  At the main place count everything, also what is sold and not sent yet: the page knows how many those are.
- **Purchases** are notes for the owner. The site sends nothing to a supplier and pays nothing. What came is written down as good
  or damaged, in parts if needed.
- **What it cost** uses only the costs on purchases, newest first, each currency apart.
- **Preorders**: only with the owner's words about when it comes, and a limit. Buyers read them on the product, in the cart and
  before paying, and pay the whole price at once. Before the first one, ask the lawyer about the delivery time you name.
- An email goes out once when a size falls to the number the owner chose for that product.
- Rights: `shop.stock` (count, move, receive) and `shop.purchases` (suppliers and costs). Barcodes, warnings and preorders need
  `shop.manage`. Switches on the Shop page: holding, preorders, the email.

## Suppliers and production for a customer's order

Shop, then Supplier orders or Production. Purchases are for your own stock; a supplier order is for one customer's order.

- On a paid order choose "Choose suppliers and make production jobs". One order can go to several suppliers. No piece can be
  ordered twice: what a refused or cancelled order had is free again.
- A supplier order goes: waits for approval, approved, sent, yes or no, on its way, arrived. **The site sends nothing.** You
  download the page or the table and give it to the supplier, then press "I have sent it". Every cost must be written down before
  the approval, 0 for free. The page asks once more when it costs more than the buyer paid, or when the currencies differ.
- "Your rules": only an owner or administrator approves supplier orders, until you write a limit for a currency. Up to the limit
  others with the right may approve; it counts all supplier orders for one customer's order together. Also there: the address for
  parcels that come to you.
- Straight to the buyer: the switch "Let suppliers send parcels straight to the buyer" on the Shop page is **off**. With it the supplier gets the name,
  address and phone number, and the privacy page says so. The site hides them again when the parcel arrived, or 14 days after it was
  marked as sent. Ask the lawyer first, and have an agreement with the supplier.
- Automatic connections are closed. Each says on the supplier's page what it needs (`app/Services/Shop/Suppliers/Channels.php`).
  A connection implements `SupplierChannel`; it runs only when a person with the right presses the button for an approved order.
- A production job holds size, colour, pieces, how it is made and the customer's approved design. It goes: waiting, being made,
  made, checked. A job does not start when the design was changed, its files are missing or the order was refunded. Bad pieces can be
  made again, never more than were bad. At a supplier this is a new supplier order that waits for approval. After an approval only
  the ready-by day of a job can change.
- People at a supplier: invite them with the role "Supplier", then add them on the supplier's page. They see only what was sent to
  that supplier, never an email address or what a buyer paid.
- `shop:supply-late` tells the office once when a day has passed: the one a supplier promised, or the one a job must be ready by.
- Rights: `shop.purchases` (suppliers, costs), `shop.supply_approve` (approve and send), `shop.production` (jobs and the files for
  the printer), `shop.bank` (bank details, owner and finance manager), `shop.supplier` (a person at a supplier).

## Returns, messages of buyers, and one page for each buyer

**Returns.** The buyer opens the link in the receipt and chooses "Send something back": which pieces, why, what they would like
(money, another size, the same again), words and up to four photos. "Withdraw from an order" is a second way, on its own page and in
the footer; it asks for no reason and is confirmed by email at once. An open request for something else becomes a withdrawal then. Every return has a number (`R-...`).

The office works through **Returns**: accept (sent back, or keep it), or refuse with a reason the buyer reads and can object to once;
arrived; looked at (back for sale, damaged, missing: written into the stock book once); then money, new pieces, or closed. The page
works out the refund in whole cents: the pieces, less their part of the discount and points, less what went back already. Delivery is
added only when the office says so. Money goes through the refunds part; while that is switched off, give it back in Paystack first and
then write it down. New pieces are a free order linked to the return and are sent like any other.

**Cancel this order** (on the page of an order nothing of which was packed or sent; for people who may accept returns and give money
back) is the same thing started by the shop: a withdrawal that is accepted at once, with a reason. The buyer gets one email that says the
shop cancelled it. With refunds switched on, the refund of everything is written down and waits for the button on the order's page. While they are
switched off the return stays in the list until somebody gave the money back in Paystack and wrote it down there: no page and no email says
earlier that money went. The return also stays open when all of the money was asked for before the order was cancelled: that refund can still be
refused or fail. An order without money (paid with points, or free) ends at once like a refunded one, so its points come back. When a
supplier or the workshop still works on the pieces, the message and the page of the return name them, and the supplier reads "Stop" and no
longer sees the buyer's address. Stopping them is the office's step.

Only pieces that are with the buyer come back. The rest is not sent any more. After every step no more is kept for a buyer than still has to be
sent: a piece that came back and lies aside is given up first, then one that is not there yet, then a good one, which goes into the stock.
Pieces of one size look the same, so it is written down once which piece belongs to which return: when a parcel gets lost or comes back
from the door. "Put the pieces into the stock" on that parcel then says whether others can buy them, and a return with nothing left to come
back can be decided at once. If we say no after looking at the pieces, they count as the buyer's again: send them back. When
the buyer objects, somebody looks at them again. A lost parcel that arrives after all is marked as delivered: what was accepted for it
without paying is then decided again, and what was paid stays paid. A parcel whose pieces came back in a return cannot be marked as lost.
While a refund for the same pieces is not finished, no second one can start. Money that went back before always counts, and only once. That
is also true for a refund that seemed to have failed and turns out to have gone after all. If the payment company gave back another amount than
was asked for, the return shows the real one; when it was less, the return is open again until somebody decides about the rest. Somebody who
closes it then leaves it with the money that went; a piece that was paid in full is not sent again. A return cannot be closed or get new pieces while
an earlier refund of it is not finished. A lost parcel that turns up after the return was paid, or while its refund waits, is written down:
when that refund does not go, or the return is open again for another reason, those pieces count as the buyer's and are not paid.

"Put the pieces back into the stock" on a refund of the whole order leaves out pieces a buyer still has to send for a return: they are
counted when somebody looks at them. Pieces that came back from the door and lie here for the same buyer are named when the shelf is counted. Pieces that were put back that way and arrive later are taken out of the stock again when they turn
out to be damaged or worn, get lost, or come back from the door without "can be sold"; if such a piece was sold to somebody else meanwhile, the stock says 0 and one is short. The newest tick
counts: a piece that came back from the door without "can be sold" is for sale again when the refund says so. Pieces with the
buyer's own design are never put on sale, whatever somebody ticks. A parcel marked "arrived damaged" counts as not with the buyer, so
its pieces cannot be asked back; write them down by hand if they do come.
`tests/Feature/ShopReturnsAnyOrderTest.php` plays the steps of one or two buyers in any order with usual pieces, own designs, pieces that are not there yet, packed parcels, new pieces and whole refunds, and counts every piece after every step and all the money at the end; `SHOP_RUNS=2000` plays more.
Known limits: free new pieces that were not sent yet still go when the whole first order is paid back afterwards, so stop them by hand. Somebody
who types an amount for one piece can give back as much as all the pieces and the delivery cost; the page shows what is right. New pieces after a
part of the money are allowed, and that money stays with the buyer.
Two rare ones, so look at the return before you send something again: a refund that seemed to have failed and turns out to have gone after the
return was closed and its parcel came back leaves the piece on the list of things to send; and a lost piece that turned up after its money went counts as the buyer's when they withdraw later, so type the amount for it by hand.
Another known limit: a buyer can make 20 requests a day for one order. A withdrawal after that is not taken, although the page thanks for it.
A withdrawal after an answer, or after a part of the money, waits for a decision again. A return whose refund got a no is in the
list of open ones again. With the buyer's own design on it, nothing goes back for sale.

Nothing is refused by itself. On **Rules for returns** the owner types the days, who pays for sending back, the address and words for
own designs and files. An empty line promises nothing, and the page says what is missing. A fault is never late.

**Messages.** The contact form ("An order in our shop"), the order's page and a return make a message with a number (`T-...`). Buyers
write back through the link in the email or in their account; no mailbox is read, so an answer to the email itself is not seen.
Notes for colleagues are never sent. On **Times and ready answers** the owner types after how many hours a waiting message is
reported (empty = never) and writes ready answers. "Solved" asks the buyer one question: Was this solved?

**Buyers** puts orders, returns, refunds, messages, reviews, points, consents, notes and tags of one email address together.

**Help** (`/shop/help`) shows the questions and answers of the shop, with a search, the rules for returns and how to write.

Deleted 13 months after the end: words, photos and parcel numbers of returns, messages, notes and tags. An account deletion takes
them at once.

The books and the papers read refunds, not returns: a return whose money went back gets one credit note, also when a colleague wrote
the refund down by hand (`tests/Feature/ShopReturnPapersTest.php`).

Not built, and what each would need:
- **Live chat:** people who answer at fixed hours, a chat company or an own server that stays connected, and a new privacy text.
- **WhatsApp:** a WhatsApp Business account of the owner, approved message texts, and buyers' consent, because Meta gets their
  number and words.
- **Store credit:** a decision of the owner and a lawyer (is it money owed, does it end, how it is taxed), then a book of its own for
  each currency like the points have, and a line at the checkout. Nobody may be given credit instead of money they have a right to.

## Basket, discounts, delivery and tax

Shop, then Checkout and Discounts (`shop.settings`). Every sum comes from one place, `App\Services\Shop\Totals`.

- **Basket:** a signed-in reader's basket is kept with the account (`customer_baskets`, 180 days after the last change) and is the
  same on every device. Signing out leaves nothing in the browser. What can no longer be bought is told once; what is only sold
  out for now moves to "Saved for later".
- **Discounts:** percent, a fixed amount or free delivery; with a code or by themselves; for all or some products; with dates, a
  smallest order, a number of uses, once for each email address. One discount for each order: the better one. Percent is rounded down.
- A use counts when the payment page opens (30 minutes) and for good when paid. A payment page that is already open is honoured,
  so somebody who opens two of them can pay both with a code meant for one use.
- **Delivery:** more ways to deliver, free delivery from an amount (counted before the discount), gift wrapping with a message,
  a smallest order (never for free things).
- **Tax** is inside the price and only shown for countries with a rate the owner entered. The site knows no rates.
- A free order keeps no bill details: its receipt goes to an address nobody checked.
- Gift message and bill details are encrypted and deleted 13 months after payment.

## Files, rules, companies and other channels

**Files people buy** (Shop, a product, "Files and limits"). For each file the owner can set how many downloads and how many days
after payment, a public sample, and what the buyer may do with it. A new version is a new upload; old ones stay in the list.
What was promised at the order stays with the order. Reading on after a break and trying again within half an hour do not count.
On an order the shop can allow one more download, more days, or close it. All money back closes the download. A buyer can make a
link for another device (24 hours) and ask for an email when there is a new version. A file somebody can buy is never public.

**Rules** (Shop, "Rules"): when this happens, do that. Things that can happen and things to do come from two fixed lists in
`app/Services/Shop/Rules` (`RuleEvent`, `RuleStep`): an email or a notice to the staff, or a mark on an order. No rule can spend money,
give money back, order from a supplier, change a price or write to a buyer. Every rule has a trial, an off switch and a history;
what failed is tried again later, then given up and listed for a person. "Work" shows which regular jobs ran and which are late.

**Companies** (Shop, "Companies"). Nothing is public until the owner writes the words companies read first. A company asks, the
owner says yes and gives it a price list with prices he typed: from how many pieces, and the smallest order. For other products a
company asks for a price; the owner answers with a price and a last day. An order that nobody pays within a day gives the offer
back: they order again, or the owner makes a new offer. What a company told us goes 13 months after a no, after its account was
closed, or after a request nobody answered. They pay online like everybody else, with the same
invoice afterwards. Points, discount codes and offers of the shop do not count on top. Not there, because an invoice exists only
for a paid order: paying later, credit limits. The site checks no company number; a person has to.

**Other channels** (Shop, "Other channels"): a file with the products for Google, Meta, TikTok, Pinterest or anybody else, each off
until the owner turns it on, at an address nobody can guess. The site connects to nobody and sends nothing. A price is in the file only
in a currency the owner typed one in. The page says why a product is not in a file. Before use, check the column names against
the current help pages of that site: they were written from knowledge, no such site has read a file yet.

## The books, receipts and invoices

**Books** (Shop, "Books") shows what came in, what it cost and what is left, for days you choose. Each currency stands alone. A cost
nobody wrote down is "Not known", never 0. When sales are in one currency and their costs in another, the site does not say what is left.

*How it is kept.* Every event is one booking with two equal sides in one currency (`shop_bookings`, `shop_book_lines`; amounts are
whole numbers in the smallest unit). A booking is never changed or deleted: a mistake is taken back by its opposite. Each event has a
name, such as `sale:12`, that exists once. `php artisan shop:books` runs every hour, `shop:books --all` once a day; both are safe to
repeat, and so is the button "Bring the books up to date". Paying never waits for the books.

| Booked by itself | From |
|---|---|
| Sale, tax inside it, discount, points used, delivery, gift wrapping | the paid order |
| Fee, second payment, refund | the payments of the order |
| Cost of the pieces | purchases (the oldest pieces that were there first), supplier orders, finished jobs of the workshop |
| Arrived purchases, damaged and lost pieces | the stock book, also a number you lower on the page of a product |
| Carrier | the parcel, when its cost was typed |
| Commission | partners |

*Which purchase a piece came from* is worked out from all that happened, day by day, each time the books run. So it does not matter
what was typed or booked first. Pieces a supplier makes for an order do not come from the shelf. Pieces that were not there at the
payment get their cost on the day they leave. Pieces sent a second time cost a second time, unless the first ones came back. A number
you raise again on the product page takes back the last loss. A "correction" the site makes at night is not booked: nobody knows what
it was.

You type the rest under "Type a cost": advertising, packaging, a carrier, what the payment company paid to your bank, purchases you
paid, tax you paid, money a bank took back (a dispute).

*What is missing* lists what the site cannot know: the cost of pieces without a purchase, of lost or damaged ones, the delivery of a
purchase when nobody typed it, fees, carriers, and how a bank's question about a payment ended. While something is missing, the profit
is "Not known". What you type there counts until a purchase, a supplier or the workshop says the real cost; then yours is taken back by
itself.

*Closing a month* is for good, and closes every month before it. What comes later for that time is booked in the next open month, with
its real day beside it. The closed month then says "Not complete" for good, and what was booked later and how much. Practice orders are
never booked.

**Profit and the lowest margin.** You type the lowest margin; the site warns on the product, on "Books" and on "Profit". It never
suggests a price. The delivery of a purchase is not shared out over its products.

**The table for your adviser** ("All entries", CSV, UTF-8, comma, amounts like 1250.50, a text that begins like a formula is made
harmless): Booking, Day in the books, Day it happened, What, About, Order, Takes back booking, Currency, Account, Account in words,
Debit, Credit, Pieces. One line for each account of a booking. It holds no name or address of a buyer.

**Comparing with Paystack or the bank.** The site asks Paystack about every payment each day. "Compare" also reads a table of yours:
CSV with the headings `Kind,Day,Reference,Currency,Amount,Fee`; the kind is `payment`, `refund` or `payout`, the day `2026-12-24`, the
amount `8500.00`; a comma or semicolon between them; at most 2 MB and 5,000 lines. A payout may be 4 days apart. The table is not kept.
We have no proven sample of Paystack's own file, so it is not claimed to work as it is.

**Receipts and invoices.** `php artisan shop:papers` (every hour) and the order's page make each paper once. Until your details are
complete ("Your details for invoices"), a buyer gets a "Payment confirmation" that says "This is not an invoice", without a number.
Then every sale paid from that moment gets an invoice; an older one gets it when you press the button on its order. If you take a detail
out, sales paid while all was there keep their right: they get their invoice when all is there again. An invoice needs the buyer's name
and address. An order for a file has none, and the site deletes them 13 months after the payment: no invoice then, and "What is missing"
says why. Money that goes back makes a credit note, or a cancellation when all of it goes back before anything was sent. A credit note
repeats the two sides of its invoice; when the invoice cannot be read, none is made and "What is missing" says so. Numbers: `INV-2026-00001`, `CN-…`, `CAN-…`,
one row for each kind and year, given under a lock in the same step as the paper, so none is missing. They are separate from the
invoices for advertising (`NM-…`). The content is frozen and encrypted. The link of the order opens a paper for 13 months after
payment; after that the buyer signs in. A payment or refund confirmation is emptied by itself 13 months after the payment, together with
the address of the order: only day and amount stay. No confirmation is made for an older order. Invoices, credit notes and
cancellations stay until the time you set. A paper that cannot be read is shown as such and breaks no page. The PDF is written by our own small writer (`app/Support/Pdf`) with the one bold font the site
has. A name in letters this font lacks (Arabic, Chinese) has no PDF; the page can be printed or saved as a PDF from the browser.
No paper is made for a free or practice order, for a second payment that went back, or for money a bank took back.

**What only you and a tax adviser can decide**
- Your name, address, tax number, and the exact words for a sale without tax. Whether the day of delivery, the words for a business
  buyer in another country, or an amount in another currency must be on the paper: the site adds none of these.
- What an invoice for a file needs. The checkout does not ask for a name and address when somebody buys only a file, so the site makes
  no invoice for it. Ask your adviser: must such a sale have an invoice, and which details of the buyer must be on it? If an address is
  needed, the checkout has to ask for it.
- How long invoices, credit notes and cancellations must be kept. Empty means: they are never deleted.
- Whether a credit note and a cancellation may be named and numbered like this in your country.

**Not built, and what it would need**
- *XRechnung and ZUGFeRD* (electronic invoices in Germany and the EU): whether they apply to you (adviser), your full details, a tax
  category for every sale, for XRechnung the buyer's routing number, for ZUGFeRD a PDF/A-3 file with an XML file inside; and the
  official validator, run on real examples. Our PDF is not PDF/A. Nothing here conforms to EN 16931, and nothing says so.
- *DATEV*: your adviser's number, your client number, the chart of accounts, the account number for each of our accounts, tax keys, the
  start of the business year, and a test import by the adviser. Until then the CSV above.
- *Papers in other languages*: the legal words need a translator who knows them. All papers are in English.
- *Own layouts*: only your details and a text at the end can be changed.

## Other countries, product labels and recalls

Sources, days and what a lawyer or tax adviser must confirm: `docs/commerce/COMPLIANCE.md`. The site never says that selling is allowed.

- **Labels and safety** (on the page of a product): fibres, washing, maker, responsible person in the EU, safety information in English
  and German, size table, and the countries it is sent to. What is empty is not shown. A copied product starts without them.
- **Size tables:** you type the numbers and the sizes of other countries. The site only works out inches from centimetres and back.
- **Reduced prices:** every price change is written down by itself. A reduced price names the lowest price of the 30 days before. When
  that is not known for sure, the old price is not shown.
- **Recalls** (right `shop.recalls`, switch "recalls"): write the notice, publish it, then press the button that emails the buyers who
  were not told yet. Nothing goes out by itself. An email that failed can be sent again. The report to the authorities is yours to make.
  Publishing puts every order with it that is paid and not sent on hold until a person ends the hold. The product is left out of the lists for
  other sites, and showing it again is refused while the notice stands. For a new, safe batch: write in the notice until which day the unsafe
  ones were sold.
- **Countries:** what is missing before each country, who checked tax and law, and a switch to close a country. It warns, it does not
  close one by itself. Files are still sold in a closed country.
- **Paid downloads:** the cart asks once whether the buyer wants the file right after paying and knows that the right to withdraw is lost by
  that (switch "download_wish"). The order keeps the exact words, the receipt confirms them, and you read them on the order and on a return.
- **Addresses:** postcode and state are asked for where the country needs them (`App\Support\AddressFormat`).
- **German:** pages in `public/assets/phrases/de.json`, the studio in `studio-de.json`, emails in `resources/phrases/mail-de.json`. A new
  sentence without German fails `ShopGermanTest` or `ShopGermanMailTest`. Emails follow the language the buyer ordered in. The reminder
  of a cart and all papers are in English.
- **Accessibility:** `ShopAccessibilityTest` looks at every shop page. For colours and sizes on a real screen run `tests/perf/axe.js` with
  `AXE_PAGES=/shop,/cart,/shop/recalls`.

## Prices and currencies

- The site never converts a price or works one out. An empty box is not offered.
- Paystack has no euro. A buyer who chooses euros pays the dollar price, or the naira price while dollars are off, and reads
  so before paying (`App\Support\Shop::chargeCurrency`).
- A parcel to another country is priced and paid in dollars, also when naira was chosen. Naira is charged there only while
  dollars are off or a dollar price is missing; the product page then still shows the dollar or euro delivery price and what is charged.

## How it works

- The cart is in the session, or with the account (`App\Support\Cart`): products, sizes, approved designs and quantities only. Prices are read again at checkout.
- An order has one Paystack transaction (`nms-<order>`), and a new one (`-2`, `-3`) only after Paystack said the last one
  failed (`payment_attempts`). It counts as paid only after our server asked Paystack and the amount and currency match.
  Payment, notice and `shop:reconcile` all end in `ShopCheckout::markPaid`, which counts once. A second payment that succeeds
  all the same is marked "Paid twice" for a person to give back.
- `App\Services\Shop\Payments\PaymentCompany` is what the shop needs from a payment company; `PaystackShop` is the only one
  for real money. Orders, tries and refunds do not know Paystack.
- A refund (`shop_refunds`) is written down as "being sent" before the message leaves, and is sent **once**. Without an answer it is
  only asked about, every hour or by a button; nothing ever sends it again. "No money moved" is written only when Paystack said no
  to that one message, or when its list shows other refunds of the same payment and not this one. An empty or unclear list means
  "unknown": the amount still counts as given, and only the owner can close it after looking in the Paystack account.
- It counts when Paystack says "processed", and the order is refunded when all of its money went back. A signed notice only says
  when to ask.
- A new payment page opens only when Paystack answers, at that moment, that every earlier page failed.
- Logs name the order number, never `nms-...`, which holds the address of the buyer's page.
- Refunds of one order count together against the limit, and above it nobody agrees to their own, the owner included.
- Not found by itself: a second refund made in the Paystack account for a payment that has a refund here already.
- Stock goes down at payment, not in the cart, and is held while somebody pays (above).
- The order page's address is its key, so it never shows the street address. Files are on the private disk.
- `shop:reconcile` runs every hour (missed payments; receipts and notices to the office that did not leave) and every night with
  `--all` (30 days of orders, and deletion: unpaid orders after 30 days, names and addresses 13 months after payment, unused uploads).
- `shop:after-restore` is for the day an older copy of the site was put back. It says whether the key can read the data, lists
  payments that this copy does not know, and shows the last invoice numbers. It changes nothing, except that `--record` records the
  payments whose order is here, and `--last-given=INV-2026-00057` moves the numbers forward so that none is given twice.
- A warning about money (paid twice, wrong amount, a bank's question, a failed refund) is written down in `shop_money_alerts` before its
  email is sent, and the hourly check sends it until it left, for 30 days. The office's address is read from the database, not from
  the cache (`App\Support\ShopOffice`), so neither a payment nor a warning waits for Redis.
- Email address, name, address and phone number are stored encrypted. The privacy page says all of this (`#shop`).
- **How the site runs** (`/admin/health`, owner, administrator and technical administrator): jobs that failed or wait, sign-ins to the
  office that failed, and faults that come again and again. `site:watch` looks every five minutes and emails the address for notices of
  the shop, at most once an hour for each kind: any job that failed in the last hour; 20 or more jobs waiting and the first of them for
  15 minutes; 10 failed sign-ins of staff in 15 minutes; the same fault 20 times in an hour. Only numbers and names of programs, never
  what a fault said. The counts of faults live a day in the cache and are gone when it is emptied. When the scheduler itself stands
  still, no email leaves: the watch on the server (`docs/infrastructure/README.md`, section 9) looks from outside. Switch on the Shop page.

## Why the pages look as they do

Baymard's and Nielsen Norman Group's published shop research (read 2026-12-24): extra pictures behind small previews and by
swiping; sizes as buttons with sold-out ones visible and the size guide beside them; delivery price and returns beside the
buy button; the whole cost before the address is typed; plus and minus for quantities; no account; a clear "added" message.
Low stock ("3 left") is only shown when it is true. Not built: a choice of colours in one product.

Open, for the owner and a lawyer: consumers in the EU have a right to withdraw from an online purchase, with a "withdraw from
contract" function on the site since 19 June 2026, and downloads need the buyer's agreement to lose that right. Both are built; a lawyer
has not read the words (`docs/commerce/COMPLIANCE.md`, C-01 and C-18).

## Before refunds are switched on

With a Paystack **test** account and somebody of the shop pressing, find out and write down here, with the date:

1. Send one refund twice with the same `reference`. Does Paystack refuse the second (409) and give the money back once?
2. Does `GET /refund?transaction=<number of the payment>` list only that payment's refunds, and does each show our number (`nmr-...`)
   in `reference` or `merchant_note`? Does `GET /refund?reference=nmr-...` find it, and how soon?

Both come from Paystack's published samples only. If either is not so, leave the switch off and tell the builder.

## Checked

`tests/Feature/ShopCheckoutTest.php` uses simulated Paystack answers. On 2026-12-24 one order (two T-shirts and a song, euros
chosen, naira charged) was paid with a real Paystack **test** account on a private copy, downloaded and marked as sent.
Not checked: real money, dollars (the test account refuses them), and the notice address, which a private copy cannot receive.
`ShopPaymentsTest` and `ShopRefundsTest` use a pretend Paystack built from its published samples (2026-12-25). No refund, second
try or bank question was tried with a Paystack account yet, not even a test one.
`ShopFilesTest`, `ShopRulesTest`, `ShopWholesaleTest` and `ShopChannelsTest` use the same pretend Paystack and SQLite (2026-12-26). Not checked:
the four new migrations on MariaDB, a real payment of a company, and a file read by another site.
