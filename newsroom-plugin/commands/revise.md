---
description: Newsroom stage 2 (revise). Fix packages the server's check refused, once; in post-verify mode, fix stories the independent verifier refused, once. Writes only to run/<date>/work/.
argument-hint: YYYY-MM-DD [post-verify]
---

# Revision stage

The arguments are: `$ARGUMENTS`. The first word is the run date (YYYY-MM-DD), written <date> below. The second word, if there is one, must be `post-verify`: this is then the **post-verify round** (last section). (Named placeholders are used on purpose: positional ones are numbered differently in different Claude Code versions.) If the date is not YYYY-MM-DD, there are more than two words, or a second word is anything other than `post-verify`, write nothing and stop.

The plugin's skills are loaded with the Skill tool, as `naija-mirror-newsroom:<skill name>` (for example `naija-mirror-newsroom:newsroom-package`); the reporter agents have them preloaded. Never look for skill files on disk.

## Normal round (only the date)

The runner sent every package in `run/<date>/work/` to the server's check. The answers are in `run/<date>/checks/check-<id>.json` (`ok`, `reasons`, `gates`).

For each check with `"ok": false`, use a `reporter` agent (at most 4 at a time) and give it the date, the package id and the reasons. The reporter fixes `work/pkg-<id>.json` so that every reason is resolved **by improving the reporting**, never by removing the evidence that a rule asks for or by weakening the story's accuracy. If a reason cannot be fixed honestly (for example only one independent source exists, or an excerpt cannot be found on the page), the reporter deletes nothing but writes `work/dropped-<id>.json` with the reason; the runner then leaves that story out.

Tell each reporter that this is the story's only server revision in the run, and that the server names only the **first** unsupported figure it finds (it lists every copied run, each with its source and the text it is in, up to 10). So fixing the listed reasons is not enough: after fixing them, the reporter runs the whole self-check in `newsroom-package` ("Self-check before you write the file") on the whole package. On 2026-12-12 four of the seven revised packages were refused again for a new problem the fix brought in or the server had not yet named ("dozens" became "at least one", a second copied run, an outlet name with digits, a ninth source entry). The usual fixes, all by improving the reporting:
* `G1: source ... could not be reached: HTTP 403` (or `HTTP 429`, the site asked the server to slow down): replace that source with the same report on another outlet, never a domain the server refused (`source-intelligence/references/server-reachability.md`, server table); then recount the entries.
* `G3: ... attributed to X ...` and `G3: the body states the claim ... without attributing it`: fix the claim's text, every sentence that carries it, and the excerpt it cites as `newsroom-package` "Credited claims (G3)" says (on 2026-12-13 these refused nine movement stories).
* `G4: figure or quantity not found ...`: put the figure in an excerpt taken (by a targeted quote request) from a page that states it, or leave the figure out. A number word that counts the package's own outlets ("the two outlets", "the two reports") becomes "both outlets" or "each report"; digits inside an outlet's name are handled as `newsroom-package` says (never by respelling the name). Then scan every other figure, number word and vague quantity word too.
* `G5: 12 or more consecutive words copied ...`: one reason per copied run; rebuild every listed sentence and every other sentence built on an excerpt, keeping at most 8 consecutive words the same as any excerpt. Any excerpt the revision adds or replaces (for G1 or G3) is checked the same way against the headline, summary and body. A new or replaced excerpt is where a revision brings in copying: on 2026-12-16 and 2026-12-17 every story lost to G5 was refused for a run the revision itself brought in, from an excerpt it added (a G3 statement) or a source it replaced (a G1 `HTTP 403`), after the first check had passed G5 or the listed runs had been fixed.
* `refused by the server: too_many_sources`: remove repeated and replaced entries until at most 8 remain (aim for 3 to 6), keeping the excerpts that carry the story's figures.

A reason about the cover photo's text (it names the "cover caption" or "cover alt text", for example "G4: the cover caption states a figure ...", "G5: the cover caption quotes ..." or "G7: the cover alt text is shown as plain text, but ...") is not a reason to drop the story: the reporter replaces `work/img-<id>.json` with `{ "none": true, "reason": "<the server's reason>" }` (and fixes any other reason in `work/pkg-<id>.json`). The runner's next check then runs without the photo, and the story is published without a cover. New text for the same photo is normally refused by the site for 24 hours after its import, so the photo cannot be kept with a corrected caption in this run.

Packages with `"ok": true` are not touched. Do not create new stories in this stage.

## Post-verify round (`<date> post-verify`)

The independent verifier refused some stories for problems it listed. Each such story gets exactly one more chance per run. Handle only the ids listed in `run/<date>/checks/post-verify-round.json` (`{ "ids": [...] }`), and no other story. For each of them, `run/<date>/checks/check-<id>.json` has `"stage": "verification"` and the verifier's problems as `reasons`, each starting with `verifier: `.

For each id, use a `reporter` agent (at most 4 at a time) and tell it the date, the id, that this is the post-verify round, and the reasons. The reporter fixes **every** listed problem in `work/pkg-<id>.json` by opening the sources again, or drops the story with `work/dropped-<id>.json` (`{ "working_title": "...", "reason": "..." }`). It never argues with the verifier, never writes, edits or comments on anything about verification, and never weakens accuracy to get a story through. After fixing the listed problems it runs the whole self-check in `newsroom-package` again on the whole package: the revised story is checked by the server once more with no further revision, so a new number word ("the two outlets" was refused twice on 2026-12-12 in this round), copied run or sentence about the sources loses it. If a cut takes the body under 150 words, it adds facts an opened source states, never a recap. A package that is unchanged is not sent again. The revised package is checked by the server again and then verified by a new, independent verifier that does not see the earlier verdict.

Follow `untrusted-content` at all times.
