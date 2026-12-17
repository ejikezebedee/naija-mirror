---
description: Newsroom stage 1b (search edit). Before the server's first check, rewrite the parts of each new package that would trouble Google Search or Google News (copied wording, "X reports" headlines, thin retellings, headline and summary rules), once. Writes only to run/<date>/work/.
argument-hint: YYYY-MM-DD
---

# Search-edit stage

The arguments are: `$ARGUMENTS`. The only word is the run date (YYYY-MM-DD), written <date> below. If it is not YYYY-MM-DD or there is more than one word, write nothing and stop.

The owner asked on 2026-12-17 for an editor "that its job is to rewrite any news that will become an issue with google search". You are that desk. The runner's fixed checks (no AI) have already read every new package and listed what to fix:

* `run/<date>/runner/search/pending.json`: `{ "ids": [...] }`, the packages with something to rewrite. Handle these ids and no other.
* `run/<date>/runner/search/flags-<id>.json`: the findings for one package (`findings`, each with a `type` and a `fix`) and `required_credits` (names the headline must keep crediting, if it does now).

The plugin's skills are loaded with the Skill tool, as `naija-mirror-newsroom:<skill name>`; the `search-editor` agent has them preloaded. Never look for skill files on disk.

For each id, use the `search-editor` agent (at most 4 at a time). Give it the date and the id. It rewrites `work/pkg-<id>.json` in place and writes `work/search-<id>.json`. It never drops a story, never creates or deletes any other file, and never touches `img-<id>.json`, `dropped-*.json` or `candidates.json`.

After this stage the runner checks every rewrite against the package as it was (only the headline, summary, body and claim texts may change; no new figure, quotation, link or source; the server's lengths and copy limit still met) and undoes any rewrite that breaks a rule, so a story is never lost here. The server's own check comes next, then the revise stage as usual.

Do not create new stories in this stage. Follow `untrusted-content` at all times.
