# Membership payments with Paystack

Built and switched off on the live site. Checked with simulated answers (`tests/Feature/PaystackMembershipTest.php`) and, on
2026-12-22, with a real Paystack test account on a private copy (see the end).

## The owner's steps

1. Open a business account at paystack.com and finish the checks they ask for (their site lists the documents).
2. In Paystack, open **Settings**, then **API Keys & Webhooks**. Do not send the secret key to anyone, also not in a chat.
3. **Test first.** The test secret key (`sk_test_...`) goes in the private copy's `.env` file, never on the live site.
4. **Live, after the test and your yes.** On the server (Coolify, environment variables of the site):
   - `PAYSTACK_SECRET_KEY` = the live secret key (`sk_live_...`)
   - `MEMBERSHIP_GATEWAY` = `paystack`
5. In Paystack, put this as the live webhook address: `https://<the site>/notices/paystack`
6. In the newsroom, open **Membership** and set the prices in dollars, euros and naira.
7. **For buyers outside Nigeria**, in Paystack: turn on international payments, and ask for US dollars. Paystack's help pages
   say a Nigerian business needs a Zenith Bank dollar (domiciliary) account for dollar payouts. When dollars are on, tick "My Paystack account can take US dollars"
   on the Membership screen. Until then buyers abroad pay the naira price. (Test account, 2026-12-22: dollars refused, `unsupported_currency`.)

If Paystack shows a separate webhook secret (`whsec_...`), it goes in `PAYSTACK_WEBHOOK_SECRET`.

## Currencies

Paystack's API description lists NGN, USD, GHS, KES and ZAR, no EUR (read 2026-12-22). A euro price is therefore a guide: the
buyer is charged the dollar price, and the page says so. A company that charges euros would be a second gateway class
that lists `EUR` in `currencies()`; the pages then need no change.

## How it works

- One order is one Paystack transaction (`nm-<order>`). Opening the payment page twice cannot charge twice.
- A membership is a Paystack subscription, so it takes a card. A gift is a single payment and takes every method the account has.
- A plan is made at Paystack for each price. A new price is for new members; earlier members keep theirs.
- A payment counts when Paystack's server confirms its reference, amount and currency to ours. A webhook only says when to ask.
- `membership:reconcile` runs every hour for new payments, due renewals and recent stops, and every night for every member.
- Before a membership is paid the reader confirms the address with an emailed code (not on a private copy, which sends no email).
- A stop is remembered: no subscription may charge that member again until they join again.
- An order can be paid for one day. Its payment is looked for during two weeks.
- A member who moves from monthly to yearly keeps only the newest subscription.
- The live site accepts only a live key; every other copy accepts only a test key.
- Refunds are made in Paystack. A refund does not end the membership: end it on the Membership screen.
- Switching membership off, or removing the key, does **not** stop renewals at Paystack.

## Checked with a real test account, 2026-12-22 (naira, test cards)

- A declined card gave no membership; paying again on the same order did.
- Joining by month, then by year: both subscriptions appeared at once, and the monthly one was switched off (`non-renewing`).
- Stopping the renewal switched the yearly one off as well. A gift was paid once, without a subscription.
- `requested_amount` and `customer.customer_code` are filled; `plan` is a code in verify and empty in the transaction list.

Not checked yet: dollars (refused by the account), a real renewal (it comes after a month), the status `attention`, and real
notices, which cannot reach a private copy.
