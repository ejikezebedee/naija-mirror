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
5. A refund is made in Paystack, then recorded on the order, which closes its downloads.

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

## Prices and currencies

- The site never converts a price or works one out. An empty box is not offered.
- Paystack has no euro. A buyer who chooses euros pays the dollar price, or the naira price while dollars are off, and reads
  so before paying (`App\Support\Shop::chargeCurrency`).
- A parcel to another country is priced and paid in dollars, also when naira was chosen. Naira is charged there only while
  dollars are off or a dollar price is missing; the product page then still shows the dollar or euro delivery price and what is charged.

## How it works

- The cart is in the session, or with the account (`App\Support\Cart`): products, sizes, approved designs and quantities only. Prices are read again at checkout.
- One order is one Paystack transaction (`nms-<order>`). It counts as paid only after our server asked Paystack and the
  amount and currency match. Payment, notice and `shop:reconcile` all end in `ShopCheckout::markPaid`, which counts once.
- Stock goes down at payment, not in the cart, and is held while somebody pays (above).
- The order page's address is its key, so it never shows the street address. Files are on the private disk.
- `shop:reconcile` runs every hour (missed payments, receipts that did not leave) and every night with `--all` (two weeks of
  orders, and deletion: unpaid orders after 30 days, names and addresses 13 months after payment, unused uploads).
- Email address, name, address and phone number are stored encrypted. The privacy page says all of this (`#shop`).

## Why the pages look as they do

Baymard's and Nielsen Norman Group's published shop research (read 2026-12-24): extra pictures behind small previews and by
swiping; sizes as buttons with sold-out ones visible and the size guide beside them; delivery price and returns beside the
buy button; the whole cost before the address is typed; plus and minus for quantities; no account; a clear "added" message.
Low stock ("3 left") is only shown when it is true. Not built: reviews, a choice of colours in one product.

Open, for the owner and a lawyer: consumers in the EU have a right to withdraw from an online purchase, with a "withdraw from
contract" function on the site since 19 June 2026, and downloads need the buyer's agreement to lose that right.

## Checked

`tests/Feature/ShopCheckoutTest.php` uses simulated Paystack answers. On 2026-12-24 one order (two T-shirts and a song, euros
chosen, naira charged) was paid with a real Paystack **test** account on a private copy, downloaded and marked as sent.
Not checked: real money, dollars (the test account refuses them), and the notice address, which a private copy cannot receive.
