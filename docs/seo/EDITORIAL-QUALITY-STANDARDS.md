# Editorial quality standards for search

These standards apply to automatic newsroom stories and to staff stories alike. They describe what the site enforces today and what is advice.

## Owner decisions these standards keep

- **Publishing is automatic.** No story from the automated newsroom waits for a person (owner, 2026-12-13). Search advice never holds or delays a story.
- **No per-story "written by AI" label.** The how-we-work page explains the newsroom. Stories carry the newsroom's collective byline.
- **No invented people.** No human author, credential or bio is created.
- **MV-10.** A movement's statement is attributed, never linked, and its website address is never shown to readers.
- **The "could not independently confirm" line** stays where the newsroom could not confirm a claim.

## Enforced before publication (newsroom gates)

Full detail: `docs/newsroom/ARCHITECTURE.md` §4.

- **G1 sources:** allowlisted outlets, at least two websites, and each page fetched to confirm the excerpt.
- **G2 dates:** news is at most 72 hours old.
- **G3 corroboration:** consequential claims need two independent sources.
- **G4 evidence:** every claim maps to a source excerpt; figures in the headline and text must appear in a source.
- **G5 rights:** own words, short quotes only, freely licensed images with credit and alt text.
- **G6 accuracy:** a separate verifier re-reads the sources, and politics stories pass a neutrality checklist.
- **G7 metadata:** headline 30 to 110 characters, summary 70 to 200, body 150 to 2,000 words; links only to the sources or this site.
- **G8 publication:** limits, the pause switch and the audit trail.

Another AI model's approval is never treated as independent verification. That is why G1 and G4 compare against the fetched pages themselves.

## Advice shown to editors (never a gate)

Shown in the editor's "Search checks" and on `/admin/seo` (PR 67).

**Must fix** (shown first; still never holds an automatic story):

- the headline duplicates another story;
- a news, analysis, fact-check or explainer story has no sources;
- the story links to a story that is not public;
- the body uses an unapproved image.

**Recommendations:**

- search headline up to 65 characters, and description 70 to 170;
- no clickbait: exclamation marks, all-caps runs, "you won't believe";
- stories under 250 words are flagged as short;
- a lead photo at least 1,200 px wide (Google Discover), with alt text, credit and licence.

**Notes:**

- the story is kept out of Google;
- the story has no topics.

## Things never done for search

- Keyword stuffing.
- Invented reviews, ratings, authors or statistics.
- Empty pages made indexable to catch traffic: state and data pages stay noindex until real records exist.
- Upscaled images.
- Fake freshness: dates are first publication and real content updates.
