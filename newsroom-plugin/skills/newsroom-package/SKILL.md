---
name: newsroom-package
description: The exact JSON format of a Naija Mirror story package and every rule the server's gates G1–G8 enforce. Use whenever writing, revising or verifying a newsroom package.
---

# Newsroom package

A package is one story with its evidence. You write it as a file; the runner sends it to the server, which checks every rule below (`POST /packages/check`) and refuses the package if any fails. In the revise stage you receive the server's reasons in `run/<date>/checks/check-<id>.json`. The server's check is the only authority; this page describes it.

## Format (`run/<date>/work/pkg-<id>.json`)
```json
{
  "headline": "Senate confirms six INEC commissioners weeks before 2027 polls",
  "summary": "The Senate approved six national commissioners for the electoral body on 10 December after screening them in Abuja.",
  "body": "Markdown paragraphs ...\n\nSources: [Premium Times](https://...), [Channels TV](https://...)\n\nThis report was prepared with AI assistance and checked against the sources listed.",
  "section": "politics",
  "kind": "news",
  "event_date": "2026-12-10",
  "slug": "senate-confirms-six-inec-commissioners",
  "sources": [
    { "id": "s1", "url": "https://...", "outlet": "Premium Times", "title": "Page title as shown", "published_at": "2026-12-10", "excerpt": "exact words copied from the page, at most 25" }
  ],
  "claims": [
    { "id": "k1", "text": "The Senate confirmed six INEC national commissioners on 10 December.", "consequential": false, "source_ids": ["s1", "s2"] }
  ],
  "quotes": [ { "text": "the exact quoted words, at most 14", "source_id": "s1", "speaker": "Name, title" } ],
  "neutrality": { "claims_attributed": true, "sides_represented": true, "no_loaded_language": true, "facts_separate_from_analysis": true },
  "countries": ["nigeria"],
  "movement": false
}
```
* Dates: `event_date` and `published_at` are ISO 8601 only: a date (`2026-12-10`, read as midnight UTC) or a date and time **with `Z` or an offset** (`2026-12-10T18:30:00+01:00`, `2026-12-10T17:30Z`, `2026-12-10 18:30+01:00`; seconds optional). Nigerian time is `+01:00`. Anything else is refused as "not a date": relative words ("yesterday", "2 hours ago"), `10/12/2026` or any day/month order, month names, a date and time without `Z` or an offset (`2026-12-10T18:30:00`), an impossible date. Give the time whenever the page shows it: a date alone can make a recent source look older than 72 hours.
* Movements desk only (see `movement` below): a source may also carry `"type": "movement_statement"` and `"movement": "<the movement's name>"`, and a claim may carry `"attributed_to": "<the movement's name>"`. Leave these keys out in every other story.
* Only the keys shown above count: the runner drops any other key (also inside a source, claim or quote) before the check, so it never reaches the site or the verifier. Do not add `image_media_id` (the runner sets it after the photo is imported).
* `title` is the page's own headline, copied exactly as the page shows it (its headline, `<title>` or `og:title`: same words, same number separators, `₦` and `N` are different). `outlet` is the outlet's name as its page or its address shows it ("Premium Times", "The Punch", "Arise News"), at most 10 words. Both are shown to readers in the story's source list as plain text: no HTML, no web address, no Markdown link.
* Ids (`s1`, `k1`, ...): letters, digits, `_` or `-`, at most 40 characters.
* `section`: one of politics, business, technology, africa, world, asia, americas, education, science, health, culture, entertainment, sports, opinion, accountability, autonomist-movements (or a sub-section of one of them). The site refuses any other section. Movement stories (in `autonomist-movements` or any other section) are closed until the owner switches them on: check `sections.movements_open` in `run/<date>/runner/status.json`.
* `movement` (optional): `true` for every story about a separatist or autonomist movement, in any section. The owner's Movements desk switch (`sections.movements_desk`, shown as `sections.movements_open`) decides whether such stories are accepted at all. While it is off the server refuses such a story, and any package that names a watched movement, organisation or designated person, in every section. When on, the server refuses an unmarked package that names one, and for a movement story (owner decisions of 2026-12-12) requires:
  * the neutrality checklist, no kind `opinion`, and no loaded or celebratory words ("freedom fighters", "heroes", "martyrs", "terrorists", "bandits" ...) in a sentence that does not attribute them;
  * a movement's own page as a source only as `"type": "movement_statement"` with `"movement"` naming the movement (fetched and checked like any source; every page on a known movement website must be marked so); it is never a link: no link to it, and no address of any movement website written in the headline, summary, body or cover text; leave it out of the `Sources:` line (readers see "Statement by <movement> (not linked)" with its date);
  * a claim resting on the statement alone: `"attributed_to"` the movement (the same name), citing that statement; the claim's text and every sentence of the headline, summary and body that carries it attribute it ("IPOB said ..."), the headline attributes the movement's claim, and the story names the movement;
  * every other claim (not only consequential ones) and every quotation on two different websites that are not run by a movement;
  * the line "The Naija Mirror could not independently confirm ..." in the body when every source is a movement's or an attributed claim has no independent source;
  * a separate daily limit for movement stories (`desk.movements_remaining_today`); an accepted movement story is published automatically like other news unless the owner has switched on review for them (`sections.movement_human_review`).
  `editorial-style/references/autonomist-movements.md` applies.
* `countries` (optional): the places the story is about, at most 3, as the slugs shown in the headings of `source-intelligence/references/outlets-*.md` (`ghana`, `cote-divoire`, `hong-kong`; a place shown without a slug is not a value); each becomes a topic and the story appears on that country's page. An unknown slug, a repeated slug or more than 3 is refused before any check. Leave it out rather than guess.
* `kind`: `news`, `analysis`, `explainer` or `opinion`. An opinion piece is a Naija Mirror editorial: headline starts `Editorial:`, section `opinion`, neutrality checklist required, and it argues only from sourced facts.
* `neutrality`: required (all four `true`) for sections politics, accountability and autonomist-movements, and for every movement story (the site also needs it in their sub-sections, such as elections or governance) and for kind opinion. Set a key to true only if it is honestly true: the independent verifier must confirm every point a package claims, in any section.

## The server's gates
| Gate | Rule |
|---|---|
| G1 sources | 2 to 8 sources; https; real public sites (no IP addresses, no private hosts, no link shorteners or blog platforms such as bit.ly, t.co, medium.com, blogspot.com, wordpress.com or substack.com); at least 2 different organisations (registrable domains). **Cite the outlet's own final page address.** The server follows every redirect, and a source whose address lands on another website fails (`redirected_elsewhere`): a link shortener, a tracking or aggregator link, or an old domain that now redirects (bbc.co.uk landing on bbc.com: cite the bbc.com address). **Never an archive, cache, translation, AMP or reader copy** (web.archive.org, archive.ph / archive.today and their mirrors, perma.cc, ghostarchive, `*.translate.goog`, ampproject, googleusercontent, 12ft.io, r.jina.ai ...), and never an address that carries another address in its path or query (`.../https://...`, `?url=https%3A%2F%2F...`): refused, cite the original page. Each page must load **as an ordinary web page (HTML, a news feed or plain text): PDF files are refused ("pdf not supported")**. On the page the address finally lands on (same website): the `excerpt` is found word for word in the visible text (`excerpt_not_found`); case and punctuation do not matter, but a `.` or `,` between digits does, so "1,500", "1.500" and "1 500" are three different texts; the `title` is found word for word in its headline, `<title>` or `og:title` (`title_not_found`); the `outlet` is named by the page or its address (`outlet_not_found`) |
| G2 dates | `event_date` and every `published_at` in ISO 8601 only (see Dates above: a date, or a date and time with `Z` or an offset; no relative, local-format or offset-less dates); not in the future; kind `news`: event within 72 hours and at least one source with `published_at` within 72 hours (undated sources do not count); analysis/explainer within a year |
| G3 corroboration | every claim with `consequential: true` (deaths, injuries, money, statistics, accusations, court rulings, election results, health guidance, security incidents) cites at least 2 sources from different domains; in section `autonomist-movements` every claim needs this |
| G4 traceability | every claim cites at least one listed source; each excerpt 1 to 25 words; every figure, date and amount in the headline, summary and body (outside link addresses) appears in some excerpt with the same value and unit — this includes vague quantities like "thousands" or "most" and numbers written as words. Only a closing `Sources:` line made of nothing but links, and the exact AI notice, are skipped; any other line, a "Source: ..." sentence with facts in it included, is checked. The cover caption is checked too: no figure except the year the photo was taken |
| G5 copyright | no run of 12 or more words shared with any excerpt (outside attributed quotations), in the headline, summary, body, cover caption or alt text; every quoted passage — in any quotation mark style (straight or curly double quotes, „…“, «guillemets», 「…」 ...) or a single-quoted phrase of 3+ words, in headline, summary, body, cover caption or alt text — is under 15 words and is listed in `quotes` or found in a source's excerpt; **every Markdown block quote (`> ...`) counts as a quotation too**, so it follows the same rules; at most one quote per source; photos only via the runner's Commons import, and the cover keeps the alt text and caption it had at submission |
| G6 verification | the separate verification stage must pass the exact submitted package, with no unsupported statements |
| G7 metadata | headline 30–110 characters, summary 70–200, body 150–2000 words; section exists; kind allowed; slug lower-case letters, numbers and dashes, at most 60 characters and not used before; the body embeds no images, charts or videos; links in the body only to the package's own sources or this site (no `http:`, `mailto:` or script links); each source's `title` and `outlet` and the cover's caption and alt text are plain text (no HTML, web address or Markdown link or image), an outlet at most 10 words; not a duplicate (similar headline or shared sources) of a story from the last 14 days or of an open package from the last 48 hours |
| G8 publication | automatic (owner decision 2026-12-11; movement stories too, owner decision 2026-12-12): only when G1–G7 pass, the desk is on and not paused, and the daily limit, the movement daily limit (movement stories) and the gap between stories allow |

## Practical advice
* Excerpt first, then write: pick each excerpt so it contains the facts and figures your story uses; if a figure is not in any excerpt, either add an excerpt that has it or leave the figure out.
* Copy excerpts from the article text itself, not from the page's menus, captions or "related stories". Copy every number exactly as the page writes it, with its separators and currency sign, and write it the same way in the story.
* Open each link and cite the address the page finally shows (after redirects), on the outlet's own website. Archive copies (Wayback Machine, archive.ph, Perma.cc) belong in your research notes only, never in `sources`: if the original page is gone, that source cannot be used.
* Do not set off a source's words as a block quote (`>`) unless it is a declared quote; write paraphrase as ordinary paragraphs.
* Prefer pages that show their text without logging in or paying.
* Never list a PDF as a source, even an official one (a CBN circular, a gazette, a court judgment, an INEC result sheet): the server cannot read PDFs and refuses the package. Cite the web page that carries the document's facts instead: the official press release or announcement page, or a reputable news report of the document. If no web page carries the figure you need, leave the figure out.
