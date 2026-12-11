---
name: newsroom-package
description: The exact JSON format of a Naija Mirror story package, the server's quality gates G1–G8 and the self-check to run before submitting. Use whenever writing, checking or submitting a newsroom package.
---

# Newsroom package

A package is one story with its evidence. The server (`POST /api/newsroom/v1/packages`) re-checks every rule below and refuses the story if any fails; check them yourself first so effort is not wasted.

## Format (`run/<date>/pkg-<id>.json`)
```json
{
  "headline": "Senate confirms six INEC commissioners weeks before 2027 polls",
  "summary": "One or two sentences, 70 to 200 characters, saying what happened and why it matters.",
  "body": "Markdown. Paragraphs, optional ## subheadings, quotes in \"double quotes\" with attribution.\n\nSources: [Premium Times](https://...), [Channels TV](https://...)\n\nThis report was prepared with AI assistance and checked against the sources listed.",
  "section": "politics",
  "kind": "news",
  "event_date": "2026-12-10",
  "slug": "senate-confirms-six-inec-commissioners",
  "sources": [
    { "id": "s1", "url": "https://...", "outlet": "Premium Times", "title": "...", "published_at": "2026-12-10", "excerpt": "exact words from the page, at most 25 words" }
  ],
  "claims": [
    { "id": "k1", "text": "The Senate confirmed six INEC national commissioners on 10 December.", "consequential": false, "source_ids": ["s1", "s2"] }
  ],
  "quotes": [ { "text": "under 15 words", "speaker": "Name, title", "source_id": "s1" } ],
  "neutrality": { "parties_or_sides_named": ["..."], "each_side_given_response": true, "loaded_words_checked": true },
  "image_media_id": null
}
```

* `section`: politics, business, technology, africa, world, education, science, health, culture, entertainment, sports, opinion, accountability.
* `kind`: news, analysis, opinion, explainer. Opinion = a clearly labelled Naija Mirror editorial, never words put in a real person's mouth.
* `neutrality` is required for politics, accountability and opinion.

## Gates (the server's rules)
| Gate | Rule |
|---|---|
| G1 sources | ≥ 2 sources; https only; no IP addresses or private hosts; from at least 2 different organisations/domains; each must load |
| G2 dates | `event_date` not in the future; kind `news` not older than 72 hours |
| G3 corroboration | every `consequential: true` claim (deaths, injuries, money, accusations, court rulings, election results, health guidance) has ≥ 2 source ids from different domains |
| G4 traceability | every claim has ≥ 1 valid source id; excerpts ≤ 25 words; every number and date in the body appears in some excerpt |
| G5 copyright | no run of 12+ consecutive words shared with any excerpt; quotes < 15 words, at most one per source; image only from an approved free licence |
| G6 accuracy and neutrality | an independent verification (different agent, different token) with verdict pass and no unsupported statements, matching the package's content hash |
| G7 SEO | headline 30–110 characters, a complete sentence; summary 70–200; slug ≤ 60, lowercase words and hyphens; section and kind valid; not a duplicate of a story from the last 14 days |
| G8 publication | automatic (Owner decision 2026-12-11): published only when G1–G7 pass, the desk is on and not paused, and the daily limit and gap allow |

## Self-check before submitting
Run `node "$NM_SELFCHECK" run/<date>/pkg-<id>.json`. It prints the content hash and every rule it can check locally (G2, G3, G4, G5 copy-run and quote length, G7). Fix every failure before handing the package on. The verifier copies the printed `content_hash`.
