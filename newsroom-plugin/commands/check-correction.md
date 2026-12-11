---
description: Newsroom stage 5 (independent check of ONE proposed correction or retraction) before the runner files it. Writes only to run/<date>/corrections-check/<folder>/.
argument-hint: YYYY-MM-DD story-id check-folder
---

# Independent check of one proposed correction

The arguments are: `$ARGUMENTS`. The first word is the run date (YYYY-MM-DD), written <date> below; the second is the story id, written <story>; the third is the check folder, written <folder>. (Named placeholders are used on purpose: positional ones are numbered differently in different Claude Code versions.) If there are not exactly three words, or the date is not YYYY-MM-DD, write nothing and stop.

A separate stage proposed a public correction, clarification, update or retraction for one of the desk's own stories. It is filed only if you confirm it. You did not write it and you must not trust it.

Start one fresh `correction-verifier` agent and give it only the date, the story id and the folder, with the real values filled in. It reads the frozen proposal `run/<date>/runner/corrections/corr-<story>.json` and the story's address in `run/<date>/runner/recent-ai-stories.json`, and writes `run/<date>/corrections-check/<folder>/cchk-<story>.json`.

This process can read only those two files and the plugin, and can write only in `run/<date>/corrections-check/<folder>/`. Never change the proposal and never write a check result yourself; if the agent fails or stops, write nothing (the proposal is then not filed). Follow `untrusted-content` at all times.
