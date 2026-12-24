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

## Prices and currencies

- The site never converts a price or works one out. An empty box is not offered.
- Paystack has no euro. A buyer who chooses euros pays the dollar price, or the naira price while dollars are off, and reads
  so before paying (`App\Support\Shop::chargeCurrency`).

## How it works

- The cart is in the session (`App\Support\Cart`): products, sizes and quantities only. Prices are read again at checkout.
- One order is one Paystack transaction (`nms-<order>`). It counts as paid only after our server asked Paystack and the
  amount and currency match. Payment, notice and `shop:reconcile` all end in `ShopCheckout::markPaid`, which counts once.
- Stock goes down at payment, not in the cart. If two people pay for the last one, both orders are kept and the second says
  "Not enough left", so the owner can get another or refund.
- The order page's address is its key, so it never shows the street address. Files are on the private disk.
- `shop:reconcile` runs every hour (missed payments, receipts that did not leave) and every night with `--all` (two weeks of
  orders, and deletion: unpaid orders after 30 days, names and addresses 13 months after payment, unused uploads).
- Email address, name, address and phone number are stored encrypted. The privacy page says all of this (`#shop`).

## Why the pages look as they do

Baymard's and Nielsen Norman Group's published shop research (read 2026-12-24): extra pictures behind small previews and by
swiping; sizes as buttons with sold-out ones visible and the size guide beside them; delivery price and returns beside the
buy button; the whole cost before the address is typed; plus and minus for quantities; no account; a clear "added" message.
Low stock ("3 left") is only shown when it is true. Not built: reviews, discount codes, a choice of colours in one product.

Open, for the owner and a lawyer: consumers in the EU have a right to withdraw from an online purchase, with a "withdraw from
contract" function on the site since 19 June 2026, and downloads need the buyer's agreement to lose that right.

## Checked

`tests/Feature/ShopCheckoutTest.php` uses simulated Paystack answers. On 2026-12-24 one order (two T-shirts and a song, euros
chosen, naira charged) was paid with a real Paystack **test** account on a private copy, downloaded and marked as sent.
Not checked: real money, dollars (the test account refuses them), and the notice address, which a private copy cannot receive.
