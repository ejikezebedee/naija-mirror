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
  "neutrality": { "claims_attributed": true, "sides_represented": true, "no_loaded_language": true, "facts_separate_from_analysis": true }
}
```
* Dates: `event_date` and `published_at` may be a date (`2026-12-10`, read as midnight UTC) or a full date and time (`2026-12-10T18:30:00+01:00`). Give the time whenever the page shows it: a date alone can make a recent source look older than 72 hours.
* No other keys: unknown keys are refused. Do not add `image_media_id` (the runner sets it after the photo is imported).
* Ids (`s1`, `k1`, ...): letters, digits, `_` or `-`, at most 40 characters.
* `section`: one of politics, business, technology, africa, world, education, science, health, culture, entertainment, sports, opinion, accountability.
* `kind`: `news`, `analysis`, `explainer` or `opinion`. An opinion piece is a Naija Mirror editorial: headline starts `Editorial:`, section `opinion`, neutrality checklist required, and it argues only from sourced facts.
* `neutrality`: required (all four `true`) for sections politics and accountability and for kind opinion. Set a key to true only if it is honestly true.

## The server's gates
| Gate | Rule |
|---|---|
| G1 sources | 2 to 8 sources; https; real public sites (no IP addresses, no private hosts, no link shorteners or blog platforms); at least 2 different organisations (domains); each page must load, **and each `excerpt` must be found word for word in the page's visible text** |
| G2 dates | `event_date` (YYYY-MM-DD) not in the future; kind `news`: event within 72 hours and at least one source with `published_at` within 72 hours; analysis/explainer within a year |
| G3 corroboration | every claim with `consequential: true` (deaths, injuries, money, statistics, accusations, court rulings, election results, health guidance, security incidents) cites at least 2 sources from different domains |
| G4 traceability | every claim cites at least one listed source; each excerpt 1 to 25 words; every figure, date and amount in the headline, summary and body (outside links and the Sources line) appears in some excerpt — this includes vague quantities like "thousands" or "most" and numbers written as words |
| G5 copyright | no run of 12 or more words shared with any excerpt (outside attributed quotations); every quoted passage — in double quotes, curly quotes, «guillemets» or a single-quoted phrase of 3+ words, in headline, summary or body — is under 15 words and is listed in `quotes` and found in that source's excerpt; at most one quote per source; photos only via the runner's Commons import |
| G6 verification | the separate verification stage must pass the exact submitted package, with no unsupported statements |
| G7 metadata | headline 30–110 characters, summary 70–200, body 150–2000 words; section exists; kind allowed; slug lower-case letters, numbers and dashes, at most 60 characters and not used before; links in the body only to the package's own sources; not a duplicate (similar headline or shared sources) of a story from the last 14 days |
| G8 publication | automatic (owner decision 2026-12-11): only when G1–G7 pass, the desk is on and not paused, and the daily limit and the gap between stories allow |

## Practical advice
* Excerpt first, then write: pick each excerpt so it contains the facts and figures your story uses; if a figure is not in any excerpt, either add an excerpt that has it or leave the figure out.
* Copy excerpts from the article text itself, not from the page's menus, captions or "related stories".
* Prefer pages that show their text without logging in or paying.
