# Advertising and sponsored content: what works now, and what you must decide

Written for Zebedee, 14 December 2026. Branch `claude/wonderful-lalande-bd8515`. **Nothing here is on the live site yet.** It is waiting for review and your approval to release.

## 1. What was already there (checked first, kept)

The newsroom already had a working advertising manager for staff:

- advertisers, campaigns with start and end dates, where adverts show (placements), which sections and tags, limits (total, per day, per reader), budget and priority;
- adverts (picture, size, link), each approved by a second person;
- counting of adverts readers actually saw and clicked, with no cookies and no tracking;
- a spreadsheet (CSV) report, invoices as records with "issued", "paid" and "void", and a printable invoice page;
- the "Sponsored" story type, which shows "Sponsored content, paid for by X. Our journalists were not involved in producing it." and stops search engines following its links;
- `ads.txt`.

None of this was rebuilt. Two faults were found and fixed:

- **The amount owed could go above the budget.** A campaign that kept running after its budget was used up showed more money owed than the advertiser had agreed to. The amount owed now stops at the budget.
- **A click was charged even if nobody had seen the advert.** A click now counts only if that reader was shown the advert that day.

## 2. What an advertiser can do now

Advertisers get their own small website area at `/advertiser`. They **cannot** see the newsroom, other advertisers, readers' details or any story that is not public.

1. **Get in.** Staff with the advertising permission open *Advertising*, pick the advertiser and type the person's email. The site makes a private link that works for 7 days. **No email is sent.** Staff copy the link and send it themselves. The advertiser opens it, picks a strong password (at least 14 characters), ticks a box confirming that they act for this advertiser and that their adverts will be lawful, truthful and theirs to use, and must turn on two-step sign-in (an authenticator app) before going further.
2. **Book a campaign.** They give it a name, dates, where they would like it to show, which sections, their total budget in naira, an optional daily limit and their own notes. **They do not set the price.** Staff set the price and the priority. Staff's internal notes on a campaign (order number, special terms) are kept separately: advertisers never see them, and neither side can overwrite the other's notes.
3. **Upload adverts.** JPEG, PNG or WebP files up to 5 MB, in one of the site's advert sizes, with a description for blind readers and a secure (`https://`) link. Each picture goes through the same checks as newsroom pictures: the file type is checked from its contents, a virus scanner looks at it (on the live server), it is redrawn so hidden camera and location data is removed, and it stays private until staff approve it.
4. **Send it for approval**, withdraw it, pause it, resume it (only if they paused it themselves, not if staff did), or end it early.
5. **See results**: adverts seen, clicks, click rate, amount used so far and budget left, day by day and per advert, and download them as a spreadsheet.
6. **See their invoices** once staff have issued them, and print them (or save them as PDF from the browser).
7. **Ask for a sponsored article.** They send a title, the text, an optional link and notes. Staff (editors and the commercial manager) either decline it with a reason or turn it into a **draft** story. From there it goes through the normal newsroom steps: editing, checks, approval and publishing. It is always labelled "Sponsored", always names who paid, and the advertiser never publishes anything themselves. It carries no journalist's name: instead of "By ..." it says "Paid for by" and the company, it is never listed on a journalist's author page, and the advertiser's link is marked as a paid link for search engines.

What staff got:

- invite or remove advertiser accounts on the *Advertising* page; removing someone signs them out at once, and "Give access back" lets them sign in again with the same account;
- a *Sponsored requests* page;
- an *Ad revenue* page (owner, administrator, commercial manager and finance manager only), showing month by month what was delivered, invoiced, paid, still unpaid and overdue, overall and per advertiser;
- a campaign booked by an advertiser cannot be approved until staff have set a price;
- staff who manage or approve adverts see the advertiser's picture privately before approving it; approving an uploaded advert also approves its picture; rejecting it deletes the private picture, and that advert can then no longer be approved (the advertiser uploads new artwork).

Privacy: counting is still done by the site itself, with no cookies, no tracking codes and no outside advertising company. Bots are left out, and there are limits per reader and per internet address each day, plus limits on how fast forms can be sent.

## 3. What you must decide

1. **Payment provider.** Paystack, Flutterwave and Stripe are prepared as empty connections and **all switched off**. No account was opened and no keys were entered. To turn one on, you choose the provider, open the account yourself, and we add its keys to the server (never to the code). Until then advertisers pay by bank transfer and staff mark invoices as paid. Stripe is marked "currencies to be confirmed", because whether it can take naira for a Nigerian business has to be checked with Stripe.
2. **Prices.** The price per 1,000 adverts seen (CPM), the price per click (CPC) or a flat fee for each placement. Staff type the price on each campaign today. A price list would help them be consistent.
3. **Legal terms for advertisers.** For now the sign-up page only asks advertisers to confirm that they act for the company and that their adverts are lawful, truthful and theirs to use. **There are no written advertising terms yet.** You need a lawyer to write them, and then the sign-up page should ask advertisers to accept them: what may not be advertised (for example betting, alcohol, political adverts, unproven health claims), refunds, payment deadlines, who owns the artwork, and how sponsored articles work. Also check whether Nigerian rules for advertisers (ARCON) apply to the adverts you accept.
4. **Your business details on invoices.** The invoice shows the legal company name and address from the site's publisher settings (or just the site's name if those are empty). It does not show a tax number or bank details for transfers yet; tell us what they are and whether you want them on invoices.
5. **Google AdSense or Ad Manager.** Prepared and **switched off**. They track readers, so the law says readers must agree first. The site has no proper "cookie consent" box yet. Before switching on any advertising network you would need to (a) choose and add a certified consent tool and (b) open the network account yourself. Until both happen, the site will not load any network code.

## 4. What was not built (on purpose or for later)

- Online payment (only the switched-off connections above).
- Advertising networks (switched off, see 3.5).
- A public "Advertise with us" page and self sign-up. Advertisers come in only by staff invitation.
- Emailing invitation links. Staff copy the link and send it themselves.
- A daily limit in naira. The daily limit counts adverts seen, not money.
- A real PDF file for invoices. The invoice is a web page that prints cleanly and can be saved as PDF from the browser.
- An advertiser's pictures appear in the newsroom picture library like any other upload, marked "Supplied by the advertiser for advertising on The Naija Mirror". They are not hidden from staff.
- Advertisers can change a campaign only before it is approved (while it waits, they withdraw it first). After approval they can pause or end it, but staff make any other changes. They cannot edit a sponsored article once sent.

## 5. How it was checked

- 20 new automatic tests (`tests/Feature/AdvertiserPortalTest.php`) covering: each permission boundary (an advertiser cannot see another's campaigns, gets "not found" for them and cannot reach the newsroom; staff and unlinked accounts cannot use the advertiser area), the invitation and sign-in, approval, counting limits and the budget cap, clicks that need a view, rate limits, reports and invoices, sponsored articles going through the newsroom's normal steps with their label, and payment and network connections staying off.
- The full test suite, the code checker (Larastan) with no new exceptions, and accessibility checks (axe) on the five new advertiser pages, which run in the automatic checks (CI) of the pull request.

## 6. Turning it off again

Revert the pull request's merge and release. The database change only adds new tables and two new columns to campaigns, so undoing it removes them and touches no existing data.
