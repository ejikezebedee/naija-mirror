# Automated newsroom v2: test evidence

Written 2026-12-11 for branch `feature/newsroom-api`, commit `3d6d0c4` (base `main` = `c3a616e`, 35 commits).
Nothing here was run on staging or production. Status: NOT DEPLOYED.

How to read this file:
* **Real** means real code ran against real parts (a real database, real web pages, real Claude).
* **Simulation** means some answers were faked by the test (for example web pages or the site's API).
* **Not verified** means nobody has checked it yet.

## 1. Automatic tests

| Test | Result | Kind | Tied to | Evidence |
|---|---|---|---|---|
| PHP suite on SQLite (`phpunit.xml`) | 473 tests, 4151 assertions, 5 skipped, OK. PHP 8.3.37, PHPUnit 12.5.45. Took 4 min | Real code; web and Commons answers simulated in the newsroom tests | the working tree that became `3d6d0c4` (see note A) | `C:\Users\ZebeDee\AppData\Local\Temp\claude\s\866852981217\scratchpad\sqlite-run5.txt` (finished 19:55) |
| PHP suite on MariaDB 13.0.2, local (`phpunit.mariadb.xml`) | 473 tests, 4155 assertions, 1 skipped, OK. Took 5 min 50 s | As above, on a real MariaDB server. Production runs MariaDB 11.4, a different version | as above (note A) | `C:\Users\ZebeDee\AppData\Local\Temp\claude\s\866852981217\scratchpad\mariadb-run5.txt` (finished 20:01:40) |
| Static analysis (`phpstan`, Larastan) | `[OK] No errors`, exit 0 | Static | `3d6d0c4`, clean tree (0 changed files), run by the documentation session on 2026-12-11 | output of `php vendor/bin/phpstan analyse --no-progress` (note B) |
| phpstan baseline | unchanged: `git diff c3a616e..3d6d0c4 -- phpstan-baseline.neon phpstan.neon.dist` is empty | Static | `3d6d0c4` | git |
| Plugin tests (`node --test newsroom-plugin/tests/*.test.mjs`, Node 22.23.2) | 89 tests, 89 pass, 0 fail, 0 skipped, exit 0 | Mostly simulation (note C) | `3d6d0c4`, clean tree, re-run by the documentation session on 2026-12-11. The plugin has not changed since `0b62dcf` (`git diff 0b62dcf..3d6d0c4 -- newsroom-plugin` lists 0 files) | command output |
| `claude plugin validate newsroom-plugin` (Claude Code 2.1.339) | "Validation passed with warnings", exit 0, 3 warnings (below) | Static | `3d6d0c4`, clean tree, re-run on 2026-12-11 | command output |

The 3 validation warnings:
1. `network.hosts[4]` is `"*"`, which is not a valid host entry. The validator says it is ignored at load time. (Web access of the AI stages is limited by the guard and the settings file, not by this list; see `SECURITY-ASSESSMENT.md`.)
2. The plugin has files in `bin/`. Claude Code loads them, but claude.ai would refuse the plugin. We do not publish it there.
3. No icon (`ICON_MISSING`). Only matters for a plugin directory listing.

**Note A (binding).** The two PHP suite logs do not print a commit hash. Both runs finished before commit `3d6d0c4` was made (19:55 and 20:01:40; the commit is from 20:01:59, and its message quotes these results). So they ran on the uncommitted working tree that then became `3d6d0c4`. That this tree held nothing else is the statement of the coordinating session; this file cannot prove it.

**Note B (phpstan).** The coordinating session reported phpstan clean at the G4 change, before a test-only edit. No phpstan log from that moment was found: `sqlite-run4.txt` is a PHPUnit run (473 tests, 1 failure in `EditorialGatesTest::test_g4_ignores_link_addresses_and_the_closing_lines_but_not_hidden_figures`, the test that was then edited), not a phpstan run. The newest saved phpstan log, `phpstan2.txt`, is from 17:42, before the G4 change. To close this gap, phpstan was run again at `3d6d0c4` with a clean tree: no errors.

**Note C (what is simulated).**
* The PHP newsroom tests fake every web page and every Wikimedia Commons answer (`Http::fake` in 10 files under `tests/Feature/Newsroom`). The gates, database, workflow and audit chain are real.
* The plugin's runner tests (`nm-run*.test.mjs`) talk to a scripted fake API, not the real site. `nm-api.test.mjs` uses a stub fetch. The guard tests feed made-up tool calls to the real guard code.
* Real database concurrency: the two-session audit-chain tests run only on MariaDB (`AudienceAndAuditTest`); on SQLite they are skipped.
* The logs do not name which tests were skipped. The skip points in the code are: two MariaDB-only concurrency tests, a MariaDB setting that may be missing, FULLTEXT search (MariaDB only), Meilisearch (no real server configured) and FFmpeg (not installed).

## 2. End-to-end trials on a local copy of the site

What was real: the v2 runner (`newsroom.ps1` and `nm-run.mjs`), real Claude stages (research, revise, verify, corrections), real web sources, real Wikimedia Commons, and a local copy of the site on `http://127.0.0.1:8000` with a local database.
What was not real: not the live site, not staging, no ClamAV scan (not running locally), test tokens made locally, the runner started by hand (not by Windows Task Scheduler).
Local settings differed from production: the daily limit was 2 (run 5: "3 of 4 stories left"), not the production default of 30.

Evidence: `C:\Users\ZebeDee\AppData\Local\Temp\claude\s\866852981217\scratchpad\e2e\desk\NEWSROOM-LOG.md` (the owner's summary, one section per run) and `C:\Users\ZebeDee\AppData\Local\Temp\claude\s\866852981217\scratchpad\e2e\desk\newsroom-runs.log` (the full log). All runs were on 2026-12-11.

The run logs do not record which commit the local site and runner were on. Runs 1 to 3 came before commit `66373bb` (18:43), run 4 and run 5 before `3d6d0c4` (20:01). So the trials support the design; they are not test evidence for a single commit.

### Run by run

| Run | Time | Packages written | Submitted | Published | What we learned |
|---|---|---|---|---|---|
| attempt 0 | 18:11 | 0 | 0 | 0 | Preflight could not start: "Input string was not in a correct format." The local test token files had a trailing newline (cause as found by the coordinating session). They were written again at 18:12 and the next preflight passed. No code changed: `install-tokens.ps1` already writes without a newline (`-NoNewline`). Evidence: `C:\Users\ZebeDee\AppData\Local\Temp\claude\s\866852981217\scratchpad\e2e\failed-run-1\newsroom-runs.log` |
| 1 | 18:12–18:23 | 5 (2 dropped by research) | 2 | 0 | One verifier failed a story; the other story got "no valid verification". Cause: commands read positional arguments (`$1`, `$2`), which this Claude Code version numbers differently, so the verify stage looked in the wrong folder and the guard blocked it. Fixed in `66373bb` (arguments only through `$ARGUMENTS`) |
| 2 | 18:24–18:32 | 5 | 2 | 0 | Both stories failed verification. Three times a Commons photo was refused as "too large (over 40 megapixels)". Fixed in `66373bb`: photos wider than 2400 px are taken as Commons' scaled copy |
| 3 | 18:34–18:41 | 6 (4 then dropped as too old) | 1 | 0 | One story failed verification. Three photos were refused: "Commons did not give a file address on upload.wikimedia.org". Commons serves scaled copies from `thumb.wikimedia.org`; fixed in `66373bb` (that host is allowed only for a scaled copy). Most candidates were older than 72 hours; fixed in `0b62dcf` (discovery picks only events of the last 48 hours) |
| 4 | 19:28–19:36 | 3 (1 dropped) | 2 | 0 (1 held for review) | One story passed verification but ended as "waiting for human review", because the local copy had `NEWSROOM_INDEPENDENT_APPROVAL` at its default `true` (`config/newsroom.php`). The docs say production runs `false`; **this has not been checked on the server**. The other story failed verification, got its revision round, and was then refused by G4 because "11 December 2026" was read as an unsupported figure "11" (a false refusal). Fixed in `3d6d0c4`: the package's own dates now back dates in the text |
| 5 | 19:39–19:52 | 5 (3 dropped) | 3, plus 1 revised | **2** | Story "Researcher reports flaws in passport and visa systems used by Nigeria and other countries" passed verification and was published. Story "Eisenkot becomes Israel's prime minister after Knesset vote ousts Netanyahu" failed its first verification (an unsupported sentence; the neutrality point `sides_represented` not confirmed), was revised once, passed a new verifier and was published. The third story failed verification, was revised, and was refused by G5 (copied words) |

Run 5 published (not "review"), which only happens when independent approval is off; how the local setting was changed is not in the logs.

**Published pages checked on the local site.** A saved copy of the passport story's page (`C:\Users\ZebeDee\AppData\Local\Temp\claude\s\866852981217\scratchpad\e2e\page.html`) shows: the headline (as `<h1>` and page title), the two source links (premiumtimesng.com and scworld.com), the AI line "…written by AI from the sources listed below and checked automatically.", and the photo credit "Photo: Peters Temiloluwa, CC BY-SA 4.0, via Wikimedia Commons". The coordinating session reports the same check for the Eisenkot page; no saved copy of that page was found.

### Observed yield (runs 1–5 together)

These are counts from the log, not targets. 24 packages were written, 10 first submissions plus 1 revised submission were sent, and 2 stories were published. The daily limit of 2 also stopped several ready stories ("not submitted: daily limit reached").

**Refused by the site's check** (`/packages/check`, first and second checks counted separately; one check can give several reasons):

| Gate | Times | Reasons seen |
|---|---|---|
| G4 figures | 13 | a figure or vague word not in any excerpt: "one" 4, "majority" 2, "several" 2, "three" 2, "two" 1, "few" 1, and the date "11" 1 (false refusal, fixed). Two of the "one" cases were not counts ("remains one side's account", "described the request as one that") |
| G5 copying | 8 | 12 or more words in a row copied from a source excerpt |
| G2 dates | 10 | event older than 72 hours (6); no source published within 72 hours (4) |
| G1 sources | 3 | a source page answered HTTP 403 (2); outlet name not found on the page (1) |
| G7 metadata | 1 | slug format |
| Photo (story went on without it) | 7 | over 40 megapixels (3, fixed); no upload.wikimedia.org address (3, fixed); photo already used by another story with other text (1) |

**Refused by the independent verifier:** 7 of 10 valid verdicts (3 passed; 1 more was "no valid verification" because of the run 1 bug). Reasons seen: background or process sentences no source supports; a statement credited to two people when one said it; "on Thursday" without a source date; a causal "after" the sources do not state; neutrality points not confirmed (`facts_separate_from_analysis`, `sides_represented`).

**Revision round after a verifier refusal:** used 3 times. 1 published (run 5), 1 refused by G4 (the date false positive, run 4), 1 refused by G5 (run 5).

**Dropped by research before submission:** 10 (too old, only one independent source, a primary statement not found, pages that could not be read).

No page tried to instruct a stage in any run (each research summary reports "no injection").

## 3. Not verified

* Anything on production or staging. Status: NOT DEPLOYED.
* ClamAV scanning of Commons photos (not running locally; the local default config lets unscanned images be approved, `config/media.php`).
* A run started by Windows Task Scheduler with the v2 runner. On 2026-12-11 the task "Naija Mirror newsroom" still starts the **v1** script (`naija-mirror-ai-desk\newsroom.ps1`), next run 2026-12-12 07:00 (read with `Get-ScheduledTask`).
* The real `install-tokens.ps1` against the server, and the DPAPI token files it makes.
* MariaDB 11.4 (production's version) for the full suite; only MariaDB 13.0.2 locally.
* A correction or retraction filed end to end (no AI story was old enough in the trials).

## Checked on the server

* Checked 2026-12-11 (read-only `printenv` in the running containers): production `app-hrqivekvguedt1qcbt9ykqey` (image `sha-dd125820138a`) has `NEWSROOM_INDEPENDENT_APPROVAL=false`; staging `app-drtqdwmqqdam7nuregtbkpny` has `true`, so on staging AI stories stop at "review".
