# Outlet merge of 13 December 2026

The newsroom's outlet registry (`newsroom-plugin/skills/source-intelligence/references/outlet-registry.json`) was
extended with the outlets of a second, separate list compiled on 12 December 2026 (`outlets-2026-12-12.json`, the
world-coverage list: 515 local outlets for the same places). Only outlets the registry did not already have were added.

| File | What it is |
|---|---|
| `outlets-2026-12-12.json` | The second list, as compiled (places, movements and their outlets, with each outlet's languages and kind). |
| `merge_outlets.py` | Picks the outlets the registry lacks (not the same website, domain or name for that place, not a website listed anywhere in the registry, not international media, not a website the server refuses) and writes them in the registry's format. |
| `outlet-review-2026-12-13.json` | The outlet-quality review of the 132 merged outlets (13 December 2026): two passes per outlet (an assessment, then an adversarial recheck), read-only web checks, with the evidence and reasons per outlet. 73 approve, 40 approve with caution, 14 hold, 5 reject. |
| `apply_review.py` | Applies a review to the registry: removes rejected outlets, gives held outlets status `hold`, and records `quality`, `quality_kind`, `quality_note` and `quality_reviewed`. |
| `check_homepages.mjs` | Opens each candidate's home page once and records its title and site name; an outlet is confirmed only when one of them names it. `homepage-check-2026-12-13.json` is the result of 13 December 2026. |

Result on 13 December 2026: 135 candidates (387 already listed, 1 international, 1 on a refused website, 3 for
places the registry does not have); 132 added (88 confirmed: the home page answered and its title or site name, not
its address, names the outlet; 44 unconfirmed: refused automated requests, did not answer, or the page's title and
site name do not name the outlet). 3 were left out because their address now lands on another website (one of them a
gambling site). The registry went from 540 to 672
outlets. Each added outlet's notes say "Added on 13 December 2026".

## A new outlet enters automatic publishing only after an outlet-quality review

The newsroom publishes automatically, so no outlet added to the registry may be a source until it has been reviewed the
way the 13 December 2026 outlets were: is it a real, active news outlet at that address, who runs it, and what a reporter
must watch for. Record the review as `tools/coverage/outlet-review-<date>.json` and apply it with `apply_review.py`.
What each verdict does:

- **reject**: removed from the registry. On 13 December these were Agenda.ge (defunct, parked domain), Newsday of
  Trinidad and Tobago (closed in January 2026), abpinfos.com (a casino affiliate site, not the Burundi press agency),
  al-masdaronline.net (parked; almasdaronline.com may be the real site, but it was not added unreviewed) and Searchlight
  (stopped publishing in September 2026).
- **hold**: stays listed with status `hold` and is never a source. The outlet pages show it as "hold: never a source".
  The runner (`nm-run.mjs`, `heldSources`) does not submit a story whose sources include it, matched by website or by
  name. To release a held outlet, review it again and apply the new review.
- **approve with caution**: `quality: "caution"`, with `quality_kind` and `quality_note` (state-owned, party-linked,
  aggregator: credit the original, opinion-heavy...). It may be a lead source. The source-intelligence skill tells the
  reporter to credit it and corroborate its claims under the house rules. A caution outlet never by itself stops a story
  that otherwise qualifies.
- **approve**: `quality: "approved"`.

The server does not read the registry. Its refusal rules (EditorialGates, PackageRules) and the owner's MV-10 decision
are unchanged by the review; the hold is enforced by the newsroom runner before a story is submitted.

The registry after the review: 667 outlets (540 original and 127 kept from the merge), 14 of them on hold.

Repeat (from the repository root):

```sh
python -I tools/coverage/merge_outlets.py candidates <scratch>/candidates.json
node tools/coverage/check_homepages.mjs <scratch>/candidates.json tools/coverage/homepage-check-<date>.json
python -I tools/coverage/merge_outlets.py merge <scratch>/candidates.json tools/coverage/homepage-check-<date>.json
python -I tools/coverage/apply_review.py tools/coverage/outlet-review-<date>.json
node newsroom-plugin/bin/nm-coverage.mjs write
node --test newsroom-plugin/tests/*.test.mjs
```

The check script sends one ordinary request to each outlet's public home page and collects nothing else.

# Worldwide coverage of 14 December 2026

Owner's brief of 14 December 2026: a globally recognised independent outlet for verified news that big international
media under-covers, with Nigeria and Igbo affairs kept strong. This run added Europe and Oceania (Australia, New Zealand
and the Pacific islands) as regions, a `subjects` list (sources that are not about one place), and a `tier` on every
added source.

| File | What it is |
|---|---|
| `world-sources-2026-12-14.json` | The candidate list, compiled by hand from web searches on 14 December 2026: the new places (with the server's neutral notes), the seven subjects, and each candidate's place or subject, language, English availability, ownership, tier, kind and the desk review verdict (`a` approve, `c` caution) with its reason. |
| `add_world_sources.mjs` | `candidates` writes the candidates the registry lacks (not a website already listed, not one the server refuses); `merge` adds only those the home-page check or the manual check confirmed, writes the counts, the review and the list of what was left out. A second `merge` adds nothing. |
| `homepage-check-2026-12-14.json` | `check_homepages.mjs` result: 309 home pages opened once; 226 confirmed by their title or site name. |
| `manual-check-2026-12-14.json` | For the sites that refused automated requests or moved: a confirmation by hand (a browser title, a redirect seen by the checker, or web search results showing that exact address is the outlet's), or the reason it was not confirmed. |
| `outlet-review-2026-12-14.json` | The review of the 295 added sources, applied with `apply_review.py` (it now also reads `subjects`). |
| `not-added-2026-12-14.json` | The 14 left out and why: sites the newsroom's web tools cannot open (Sky News, The Herald, El País, Kathimerini, Expresso, Luxemburger Wort, Libération, New Scientist, Guam Pacific Daily News), a site gone quiet (Saipan Tribune), addresses now used by something else (Kaselehlie Press, Euractiv, Monaco-Matin) and a site with an expired certificate (Volksblatt). |

**Review method, a deviation:** the 13 December review had two passes per outlet (an assessment, then an adversarial
recheck). This one is a single desk review by the coding session that compiled the list, with no second pass. Each
verdict rests on the outlet's own pages or search results about it; reasons are recorded per source. Before relying on
the new sources for automatic publishing, a second, separate pass can be run and applied the same way.

Result: 237 places (65 new), 847 place outlets (180 new), 7 subjects with 115 sources, 54 unconfirmed (none new), 14 on
hold (none new). Places with no local outlet confirmed: Kiribati, the Federated States of Micronesia, Nauru, Tuvalu and
Niue (their notes point to RNZ Pacific, ABC Pacific and the regional newsrooms). No movement website was added (MV-10).

Repeat (from the repository root):

```sh
node tools/coverage/add_world_sources.mjs candidates <scratch>/world-candidates.json
node tools/coverage/check_homepages.mjs <scratch>/world-candidates.json tools/coverage/homepage-check-<date>.json
node tools/coverage/add_world_sources.mjs merge tools/coverage/homepage-check-<date>.json
python -I tools/coverage/apply_review.py tools/coverage/outlet-review-<date>.json
node newsroom-plugin/bin/nm-coverage.mjs write
node --test newsroom-plugin/tests/*.test.mjs
```

**Review of PR 78 (2026-12-15).** `paywall_notes.mjs` adds a `paywall` field to 41 of the sources added on 14 December
(`subscription`, most articles need a subscription: 15, among them Mediapart, Republik, The Saturday Paper, Helsingin
Sanomat, Aftenposten, Dagens Nyheter, NZZ, Denník N, Follow the Money and Nikkei Asia; `partial`, some articles do: 26,
including Nature, Science and The Lancet) and a note the generated pages show. The marks come from reviewer knowledge of
each site's subscription model, not from a page-by-page check; a desk that finds an article free uses it normally. The
same script corrects Les Nouvelles Calédoniennes (the print daily was placed in liquidation in March 2023 and the title
relaunched as a free, online-only news site) in the registry and in `world-sources-2026-12-14.json`; the review record
keeps its original verdict with a `corrected` line. Run it again safely: nothing changes twice.

```sh
node tools/coverage/paywall_notes.mjs
node newsroom-plugin/bin/nm-coverage.mjs write
```
