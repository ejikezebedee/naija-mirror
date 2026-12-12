# Which outlets can be opened (learned from the runs)

Two different programs open a source: **WebFetch** (yours, while you research) and the **server's G1 fetch** (when the
package is checked). Some websites refuse one of them with HTTP 403. A package built on such a page is lost, or costs the
story its only revision round. This list records what the runs saw; it is not a judgement of the outlets' journalism, and
an outlet's tier in `source-intelligence` still applies.

Update it when a run shows a change: add a domain the first time a refusal is seen (date and candidate id), and remove a
domain once a later run opens it without a refusal.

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

Do not cite a page on a domain in either table, even when WebFetch happens to open it. Look first for the same report
on another outlet (below). If only a listed domain carries the fact, it counts as unavailable: you may still read it to
understand the story, but the fact needs two other websites, or it is left out.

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
