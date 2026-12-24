# The shop

Built on the same Paystack connection as membership (`docs/MEMBERSHIP-PAYMENTS.md`): the same key, notice address and
"dollars" switch. Without that connection products say "Available soon" and only free ones can be ordered.

## What the owner does

1. **Shop**, then **Add a product**: name, kind, prices, picture. Songs and digital products need the file buyers get.
   T-shirts need sizes, one on each line (`M: 10` = ten left; `M` = no limit).
2. For T-shirts, set the delivery prices on the **Shop** screen: one price per parcel, in Nigeria and to other countries.
   An empty line means the shop does not deliver there; 0 means free.
3. The product list says "Yes" under "On sale", or what is still needed.
4. **Orders** lists what was paid. For a parcel: post it, then press "I have sent it", which emails the buyer.
5. A refund is made in Paystack, then recorded on the order, which closes its downloads.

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

## Checked

`tests/Feature/ShopCheckoutTest.php` uses simulated Paystack answers. On 2026-12-24 one order (two T-shirts and a song, euros
chosen, naira charged) was paid with a real Paystack **test** account on a private copy, downloaded and marked as sent.
Not checked: real money, dollars (the test account refuses them), and the notice address, which a private copy cannot receive.
