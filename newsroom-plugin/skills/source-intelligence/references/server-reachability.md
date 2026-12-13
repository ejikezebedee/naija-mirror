# Which outlets can be opened (learned from the runs)

Two different programs open a source: **WebFetch** (yours, while you research) and the **server's G1 fetch** (when the
package is checked). Some websites refuse one of them with HTTP 403. A package built on such a page is lost, or costs the
story its only revision round. This list records what the runs saw; it is not a judgement of the outlets' journalism, and
an outlet's tier in `source-intelligence` still applies.

Reporters cannot edit this file. When you meet a refusal of a domain not listed here, or a listed WebFetch domain opens
for you, say so in your `dropped-<id>.json` reason or let the package's server check show it. The desk's maintainer
updates the list from the run's `dropped-*.json` and `checks/` files: a domain is added the first time a refusal is seen
(date and candidate id), and removed once a later run's check finds its excerpt.

## Refused to WebFetch (you cannot open the page, so you cannot take an excerpt)
| Domain | Seen |
|---|---|
| channelstv.com | 2026-12-11 (c2), 2026-12-12 (c23, c29, c34) |
| deccanherald.com | 2026-12-12 (c13) |
| bleepingcomputer.com | 2026-12-12 (c24) |
| crisisgroup.org | 2026-12-12 (c20) |

## Refused to the server's G1 fetch (WebFetch opens them, but the server gets HTTP 403 and refuses the package)
| Domain | Seen |
|---|---|
| dawn.com | 2026-12-12 (c1 s1; c2 s3 and s5) |
| techpoint.africa | 2026-12-12 (c25 s1) |

**Server table: never cite** a page on these domains; the server refused them and the package would be lost.
**WebFetch table: look elsewhere first.** The server's own fetch has never been seen refusing these domains (no package
cited them). Look first for the same report on another outlet (below); if none carries it, try the listed page once with
a targeted quote request, and cite it only when WebFetch opens it and gives you the exact excerpt and headline inside
quotation marks. Otherwise the page is unavailable: you may still read what you can of it to understand the story, but a
fact you take from it needs the usual sources on other websites (two for a consequential claim, G3), or it is left out.

## Rate-limited the server's G1 fetch (HTTP 429: the site asked the server to slow down)
Since 2026-12-13 the server waits as the site asks (a few seconds) and tries again twice, and fetches each address only
once per check. When a check still says HTTP 429, cite another outlet's copy of the same report, and do not repeat one
page in more than two source entries.
| Domain | Seen |
|---|---|
| darfur24.com | 2026-12-13 (m2 s3, m3 s2 and s3) |

## Seen working on the server (excerpt grounded "found" in a check, 2026-12-11 or 2026-12-12)
Use these first when they carry the story. Reachability only: the tiers and the two-independent-sources rule still apply.
* Nigeria: premiumtimesng.com, dailytrust.com, leadership.ng, nairametrics.com, tribuneonlineng.com, newtelegraphng.com,
  gazettengr.com, theeagleonline.com.ng, thenigerialawyer.com, fij.ng, thefact.ng, thestar.ng (Tier 3 leads such as
  legit.ng also opened, but stay leads).
* Nigerian technology: technext24.com, innovation-village.com (and TechCabal as the other usual alternative; not yet seen
  in a check).
* Africa: africanews.com, timeslive.co.za, ewn.co.za, africa.dailynewsegypt.com, africasoccer.com.
* Asia and the Middle East: aljazeera.com, thedailystar.net, tbsnews.net, en.prothomalo.com, naharnet.com, kuwaittimes.com,
  news.detik.com, jpost.com, english.news.cn (state media: attribute only).
* World and others: abc.net.au, france24.com, rferl.org, kyivindependent.com, foreignpolicy.com, reason.com, news.un.org,
  hrw.org, who.int.

## Usual alternatives when a listed outlet carries the story
* Instead of Channels TV: Premium Times, Daily Trust, The Punch (punchng.com), Vanguard, TheCable, The Guardian Nigeria,
  BusinessDay, Arise News, Leadership, Tribune.
* Instead of Dawn: The Express Tribune (tribune.com.pk), Geo News, Al Jazeera, or the wire report on another outlet.
* Instead of Techpoint Africa: TechCabal, Technext24, Nairametrics.
* Instead of Deccan Herald: The Hindu, Hindustan Times, The Indian Express, NDTV.
* Instead of Bleeping Computer: The Record, CyberScoop, SecurityWeek, the vendor's own advisory page.
* Instead of Crisis Group's own page: news reports of the Crisis Group report (attributed to Crisis Group).

Domains in "Usual alternatives" that are not in the "Seen working" list have not been tested by a check yet: open them and
take the excerpt as usual; the server's check is the test.
