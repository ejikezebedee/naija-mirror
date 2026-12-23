# Automated newsroom: operations (v2)

How the daily AI newsroom runs, how to switch it on and off, and what to do when something goes wrong.
Owner decision (2026-12-11): stories are published automatically, without a person approving each one.

## How a daily run works

The Windows scheduled task "Naija Mirror newsroom" runs `newsroom-plugin\runner\newsroom.ps1` every day at 07:00 on the owner's PC.

| Step | Who | Can do | Cannot do |
|---|---|---|---|
| preflight | runner program (`nm-run.mjs`), research key | read desk status and recent stories | — |
| research | Claude (separate process) | search and read the web, write files in `run\<date>\work`; choose only fresh stories (the event within the last 48 hours, a source published within the last 72 hours, checked on the pages) | use a shell, hold any key, reach the website, write anywhere else |
| prepare | runner program, research key | import Commons photos, ask the site to check each story (`/packages/check`); at most today's remaining stories + 5 are checked, and at most 40 photos are imported a day | attach a photo the site refused or did not approve (the story then goes without a cover, and the log says why) |
| revise | Claude (separate process) | fix stories the check refused, in `run\<date>\work` | as for research |
| submit | runner program, research key | submit stories that passed the check, up to today's limit; keep a frozen copy of exactly what it sent, and of the cover photo's details | send a second story about the same event as one already submitted in the run (similar headline or shared sources), which the site would refuse as a duplicate; pass on to verification a story the site recorded differently from what its check passed |
| verify | Claude, **one separate process per story** | read that one frozen story and its photo details, open its sources and the photo page, write a verdict in `run\<date>\verify\<id>` | as for research; it cannot read the research notes, other stories or other verdicts, and cannot write another story's verdict |
| publish | runner program, verify key then publish key | send the verdict, then publish | publish a story unless the verdict is "pass" with no listed problem (no fabricated or unreachable source, date or copying problem, or page that tried to instruct the verifier), the verifier confirmed the neutrality checklist (politics, accountability, opinion and their sub-sections such as elections; in any other section, every point the story itself claims) and the cover photo |
| second chance (only when needed) | runner program, research key; Claude (revise, then a new verify process per story) | once per story per run: a story the verifier refused for listed problems is fixed by a reporter from its sources, checked by the site, submitted as a new story, checked by a **new** verifier (folder `run\<date>\verify-r2\<id>`) and published if it passes | give a story a second chance twice in a run; reuse the first verdict; send an unchanged story again; go past today's limit; run at all when publishing stopped, the desk is off or paused, or there is no room left today |
| corrections | Claude (separate process) | propose corrections for the desk's own stories of the last 7 days | as for research |
| correction check | Claude, **one separate process per proposal** | open the story and every source the proposal cites, write pass or fail | as for research; it cannot change the proposal |
| corrections | runner program, publish key | file only proposals whose check passed: at most 5 corrections a day (all runs of that day together); every checked retraction takes the story down, and the site adds at most 1 retraction note a day | touch stories written by people |
| withdraw | runner program, research key | take back every story submitted in this run that was not published (and any of an earlier run that day whose withdrawal failed) | — |
| report | runner program | append the day's results to `NEWSROOM-LOG.md` | — |

The website re-checks everything (gates G1–G8 in `ARCHITECTURE.md`). The three keys are separate: the research key cannot verify or publish, the verify key cannot publish, and the publish key cannot submit.

**A second chance after the verifier says no.** The verifier often refuses a story for a small problem that can be fixed: a statement credited to two people when only one said it, one background sentence no source supports, "on Tuesday" instead of a date, or the event date a day off. Such a story gets one second chance in the same run: right after publishing, the runner hands the verifier's list of problems back to a reporter, who fixes every one by going back to the sources (or drops the story). The fixed story goes through the site's checks again and is checked by a new, separate verifier that never sees the first verdict. If that verifier also says no, the story is not published that day. When no story needs a second chance, the step is skipped: no Claude process runs and nothing is sent to the site. `NEWSROOM-LOG.md` shows a fixed story with the words `revised once after the verifier refused package <number>`.

**Stories that are not published are withdrawn.** At the end of every run the runner withdraws each story it submitted that day but did not publish: held by the daily limit, stopped because the desk was paused, a minimum gap it could not wait out, no valid verdict, the site still busy with another publication after the retries (`503 busy`), or an unclear answer from the site. When the site gave no clear answer to a submission (still busy, no connection or a server error), the runner never sends that story again under a different request key; at the withdraw step it asks once more with the same key, and if the site did store it, the answer names the story, which is then withdrawn too. A withdrawn story no longer counts as an open duplicate, so the next day's research can pick it up again and write it afresh. Nothing is carried over to the next day by itself. `NEWSROOM-LOG.md` marks these stories `[WITHDRAWN]`.

**Minimum gap between stories.** The runner waits out the gap set in Admin → Newsroom desk, also when it is longer than 15 minutes, for up to 16 hours of waiting in one run. A long gap therefore keeps the run (and the PC) busy through the day: with a 30-minute gap, 20 stories take about 10 hours. Stories that still could not be published when the waiting budget is used up are withdrawn as above.

**Running the task again the same day** (by hand, after a sign-in problem or after resuming a paused desk) starts a fresh round in the same day's folder: the earlier run's story files are first moved to `run\<date>\runner\earlier\run-<n>`, so the new research can reuse the names `c1`, `c2` ... for new stories, and every new story is checked, verified and published on its own. An earlier stop no longer applies; stories published or withdrawn earlier that day are not touched again (a withdrawal that failed earlier is tried again); the daily limit and the correction limits count what was published and filed earlier that day. `NEWSROOM-LOG.md` gets a separate section for each run.

## One-time setup (at release, by the owner)

1. Release the newsroom API to production (owner approval) and switch the desk on in **Admin → Newsroom desk** (or `NEWSROOM_AI_ENABLED=true`).
2. Create the newsroom's system account on the server: `php artisan newsroom:account` (or convert the existing account with `--convert=2 --confirm`, owner approval).
3. On the PC, run `newsroom-plugin\runner\install-tokens.ps1` in PowerShell. It creates the three keys on the server and saves them encrypted (Windows DPAPI) in `%USERPROFILE%\.naija-mirror\tokens`. The keys are never shown. It prints the key names and the date by which to renew them.
4. Create the desk folder `%USERPROFILE%\NaijaMirrorNewsroom` containing `NEWSROOM.md` (standing instructions) and `NEWSROOM-LOG.md`. It must not contain code, `.env` files or anything secret.
5. Point the scheduled task at the v2 runner:
   `powershell.exe -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File "<repo>\newsroom-plugin\runner\newsroom.ps1"`
   In the task's settings, allow it to run for up to 23 hours (a long minimum gap keeps the run open through the day).
6. Run the task once by hand and read `newsroom-runs.log` and `NEWSROOM-LOG.md` in the desk folder.

## Renewing the keys (every 90 days)

The keys expire 90 days after they are made (all three on the same day). About a week before (`install-tokens.ps1` printed the date; the **Expires** column in Admin → Newsroom desk shows it too):

1. Run `install-tokens.ps1` again. It makes three new keys with new names and replaces the saved ones. It works more than once on the same day.
2. Revoke the old keys on the server: `php artisan newsroom:token list` shows the names, then `php artisan newsroom:token revoke <old name>` for each of the three old ones.

If the keys have already expired, every run stops at preflight with `status check failed: unauthenticated` (see below); do the same two steps.

## Stopping and resuming

* **Stop at once:** Admin → Newsroom desk → switch off. Every publish is then refused (423) until switched on.
* **Updates and corrections of live stories** (news engine): at most `NEWSROOM_AI_CHANGE_DAILY_LIMIT` a day (default 30), only for stories of the last 72 hours that no person has edited. Once you save a text yourself, the engine leaves that story alone. Switch: Admin, News engine, "Update and correct stories that are on the site". Every change puts a dated note under the story and a new revision in its history.
* **Automatic pause:** after 5 refusals in a row at submission or at publication, or 25 failed verifications in a row (a failed verification is the checker doing its job, so it takes a longer unbroken run; setting `NEWSROOM_AI_VERIFICATION_REFUSALS_TO_PAUSE`); only a success at the same stage (an accepted story, a passing verification, a publication) sets that stage's count back to 0. Also after any retraction. Resume in Admin → Newsroom desk, or `php artisan newsroom:resume`.
* **Take a story down:** Admin → Newsroom desk → unpublish (the page answers 410 and the takedown is audited).
* **Revoke the keys:** `php artisan newsroom:token revoke <name>`; then run `install-tokens.ps1` again for new ones.

## When something goes wrong

| Symptom in `newsroom-runs.log` | Meaning | Action |
|---|---|---|
| `SIGN-IN PROBLEM` | the Claude sign-in on the PC expired | run `claude auth login` (or set up a long-lived token with `claude setup-token`), then run the task again |
| `token is not installed` | the encrypted key files are missing | run `install-tokens.ps1` |
| `status check failed: unauthenticated` | a key has expired (after 90 days) or was revoked | renew the keys (see "Renewing the keys") |
| `desk is switched off or paused` | the desk is off or paused | read the reason in Admin → Newsroom desk; resume if appropriate |
| `held: daily_limit` | today's limit was reached | nothing; the stories left over are withdrawn at the end of the run, and the next day's research may pick them again |
| `held: min_gap` | the gap between stories could not be waited out within the run's waiting budget | nothing; as above. If it happens often, shorten the gap in Admin → Newsroom desk |
| `outcome unknown` or `outcome unclear` (`idempotency_outcome_unknown`, `idempotency_in_progress`, `network`, a server error other than `busy` and `no_account`) | the connection broke, the site was still busy after every wait, or the site had an error while handling a request, so the runner cannot tell whether it went through; it never repeats it under a new request key that day (a submission is asked about once more with the same key at the withdraw step) | nothing; after a server error the site keeps that request blocked for 24 hours so it can never happen twice. If the log says `the site may hold this story as an open package` or `it was probably published`, check the story in Admin → Newsroom desk |
| `the site was busy with another publication (503 busy ...)` | another publication (for example an editor publishing at the same moment) held the site's publishing lock through every retry; nothing was published | nothing; the story is withdrawn at the end of the run like any unfinished story, and the next day's research may pick it again. If it happens on most runs, report it |
| `no_account` | the newsroom's system account on the server is missing or switched off (for example after `newsroom:before-rollback`); nothing was done, and publishing stops for that run | run `php artisan newsroom:account` on the server if the rollback is not going ahead (see "Rolling the website back") |
| `not submitted: the same story as c1 of this run` | two of the day's stories are about the same event (similar headline or the same sources); only the first is sent | nothing; the site would have refused the second as a duplicate, and that refusal would count toward the automatic pause |
| `recorded a different package from the one its check passed` | the cover photo's caption or alt text changed between the check and the submission (another story of the run used the same photo) | nothing; the story is not verified or published and is withdrawn at the end of the run |
| `RUNNER STEP FAILED` | one runner step stopped with an error (the line above it says why); the rest of the run carried on | read the error; if it repeats on the next run, report it |
| `no revision round: ...` | a story the verifier refused did not get its second chance: publishing had stopped, the desk was off or paused, the desk status could not be read, or there was no room left today | nothing; the story is not published that day |
| `revised once after the verifier refused package ...` and then `refused at verification` | the second verifier also refused the fixed story | nothing; it is final for the day. If the same kind of problem comes back every day, report it |
| many `REFUSED BY CHECK` lines | stories failed the site's checks | read the reasons in `NEWSROOM-LOG.md`; if one rule refuses good stories, adjust it in a reviewed change |
| `not filed: no independent check` or `independent check failed` | a proposed correction was not confirmed by the separate check | nothing; a correction that cannot be confirmed is not published |
| `title_not_found` or `outlet_not_found` in a refusal | a source's title is not the page's own headline, or its outlet is not named by the page or its address (both are shown to readers in the story's source list) | nothing if rare; the revise step copies the headline exactly. If honest stories keep failing, report it |
| photo `text_refused` or `image_in_use` | the photo's caption or alt text broke a rule (no figures except the year, no quotes, no links), or the same photo is already used by another story with different text, or was given other text in the last 24 hours (another story of the same run) | nothing; the story is published without that photo |
| `no cover photo: the site did not approve the photo` | the photo was imported but not approved, usually because its malware scan did not come back clean (scanner down) | nothing; the story is published without that photo. If it happens every day, check the malware scanner on the server |

## Rolling the website back to an older version

Before starting a website image older than the newsroom API release (for example `sha-dd125820138a`), run on the server:

1. `php artisan newsroom:before-rollback` (shows what it would do), then `php artisan newsroom:before-rollback --confirm`. Older images do not know the newsroom's system account; this hands the account back (a converted account gets its former role back, a created one is switched off). From then on the newsroom API answers `no_account`.
2. Roll the image back as usual.
3. If the rollback is not done after all, undo step 1: `php artisan newsroom:account` (a created account), or `php artisan newsroom:account --convert=<id> --confirm` (a converted one).

## Where things are

* Desk folder: `%USERPROFILE%\NaijaMirrorNewsroom` (`run\<date>\...` holds each day's files).
* Plugin: `newsroom-plugin\` (agents, skills, guard, runner).
* Server: `/api/newsroom/v1`, owner screen `/admin/newsroom-desk`, settings `config/newsroom_api.php`.

<!-- global-coverage: begin (owner's request of 2026-12-11) -->
## Global coverage
* Daily rotation, local outlets and movements list: `newsroom-plugin/skills/source-intelligence/references/` (generated from `outlet-registry.json` by `node newsroom-plugin/bin/nm-coverage.mjs write`; `... today` prints today's places). Owner decisions and the legal background for the movements section: `docs/newsroom/COVERAGE-DECISIONS.md`. The section stays closed to the desk until `NEWSROOM_MOVEMENTS_DESK=true`.
<!-- global-coverage: end -->

## Movements desk (owner decisions of 2026-12-12)
* **Switch it on or off**: Admin, Newsroom desk, "Switch the movements desk on", then save. Recorded in the audit log (`newsroom.settings_updated`, `movements_desk=true/false`). `NEWSROOM_MOVEMENTS_DESK` is only the starting value until the switch is first saved. Off stops every movement story on the server at once; the next daily run also skips the movements stage.
* **Daily limit**: "Movement stories per day" on the same screen (default 15 since MV-10, 0 = no separate limit, and then movement stories get no room kept for them), inside the desk's daily limit. `/status` shows `movements_remaining_today`.
* **Human review**: off by default (stories publish automatically). Set `NEWSROOM_MOVEMENT_HUMAN_REVIEW=true` on the server to send movement stories to Review instead.
* **Taking a story down**: as for any AI story (owner screen, unpublish). A statement's address is kept in `article_sources.url` for staff only and is never shown to readers.
* **Run log**: the movements stage writes `run\<date>\work\movement-candidates.json` and `movements-summary.md`; its packages have ids `m1`, `m2`, ...
* **Release note**: one additive migration (`2026_12_12_000200_article_sources_published_on`, nullable column; `down()` drops it).

## Beat desks: several regions at the same time (owner's request of 2026-12-12, task NB)
The owner's words: "assign news publishing to another multiple agents readers are waiting for news from different countries, as you guys are doing what your doing news need to be coming live at the sametime".
* **What it is**: besides the daily main run, extra runs can work at the same time, each on one region ("beat"): `africa` (African countries other than Nigeria, with the Sahel), `asia` (without the Middle East), `americas`, `europe-mideast` (Europe and the Middle East), `nigeria` (national news and the states, without the South-East and the Igbo beat) and `igbo` (the Igbo beat). Since 2026-12-14 also `oceania` (Australia, New Zealand and the Pacific islands), `science` (science, health research, climate and technology news that matters beyond one country) and `accountability` (cross-border investigations, courts and public records, international business and economics); these three are not started by default (name them with `-Beats` to run them), and each run uses your plan's allowance like the others. Each beat looks only at its own places, in every section, local outlets first. One beat run sends at most its **share**: half of the stories the site can still publish today (rounded up), never more than 10, fixed when the run starts. It lists and checks at most its share + 3 candidates. The runner program enforces this, not only the AI's instructions, so while 2 or more stories are left one beat never takes the whole day (with 30 left: 10; with 5 left: 3; with 1 left: 1).
* **Start them**: `powershell -NoProfile -ExecutionPolicy Bypass -File "<repo>\newsroom-plugin\runner\newsroom-beats.ps1"` starts `africa`, `asia`, `americas` and `europe-mideast`, about a minute apart, each in its own hidden window that keeps running when you close yours. Choose others with `-Beats nigeria,igbo`. It prints each beat's process number and log files. One beat by itself: `newsroom.ps1 -Beat <beat>`. An unknown beat is refused and nothing starts.
* **Where the files are**: each beat has its own folder `%USERPROFILE%\NaijaMirrorNewsroom\beats\<beat>` with its own `newsroom-runs.log`, `NEWSROOM-LOG.md` and `run\<date>\`. `NEWSROOM.md` is copied from the main desk at the start of every beat run, so change the instructions only in the main desk. No two runs write the same file, and the main desk's own run is not touched.
* **One run per beat**: a beat that is still running is not started a second time (`run\<date>\runner\beat.lock` names its process; a lock left by a run that died is taken over).
* **Time limit**: a beat run is stopped after 23 hours, like the main run's scheduled task (change it with `newsroom.ps1 -MaxHours`, at most 23). A small watchdog process, started by the run and holding no key, does this: it writes `!!!! BEAT RUN STOPPED` in that beat's `newsroom-runs.log`, stops the run and the programs it started, and then starts a short "finish-only" run (`newsroom.ps1 -Beat <beat> -Finish`) that takes back the stopped run's unpublished stories and writes the owner's log. So a stuck run cannot block its beat, or hold its stories open, for days.
* **What stays with the main run**: the movements desk and corrections run only in the main run, so they never happen twice. The main run still covers every region as before.
* **Same safety**: in every other way a beat run is a normal run: the same three keys handled the same way, the same separate research and verification processes, the same guard. A beat's AI stages can read only their own beat folder and the plugin. The main run's AI stages cannot read, search or list the beat folders: a file search from the main desk folder must start from a named folder such as `run\` (a search such as `**/*` from the desk folder itself is refused).
* **Shared limits, counted on the site**: the daily limit, the minimum gap between stories, the duplicate check (against published stories and every desk's open stories), the photo rules and the automatic pause apply to all desks together. With several desks, expect more `held: daily_limit` and `held: min_gap` lines (the desks share the gap: with a 2-minute gap, at most about 30 stories an hour across all desks), The main run still covers every region, so it and a beat can find the same story. To keep that from pausing the desk, the runner asks the site's check once more just before it sends each story (the check is a dry run and never counts toward the automatic pause); a story another desk has taken meanwhile is then not sent, and the log says `not submitted: the site's check, run again just before submission, now refuses it`. A refusal at submission, which does count toward the pause (5 in a row pause every desk; an accepted story resets the count), can then only happen when two desks send the same story within the same second or so.
* **Stop**: switching the desk off in Admin, Newsroom desk stops publishing on every desk at once. Stopping one beat's process by hand (`Stop-Process -Id <number>`) skips its end-of-run clean-up: its unpublished stories stay open (and count as duplicates, for up to 48 hours) until you run `newsroom.ps1 -Beat <beat> -Finish -Date <that day>`, which takes them back. Let runs finish where possible.

## Covers for live stories (owner, 2026-12-12: "a lot of already published news has no cover image")
* **What it does**: `newsroom-plugin\runner\covers.ps1` lists the desk's live stories that have no image (GET `/stories/uncovered`), lets the photo desk (`image-rights`, cover mode) choose a free Wikimedia Commons photo or honestly none for the stories still waiting (`runner\covers\pending.json`), has each choice checked by its own `cover-verifier` process, and then uses three keys, one per duty, as for a story: the research key proposes the photo (the site imports it with the same licence, author, scan and reuse rules as for new stories and checks the alt text and caption with G4, G5 and G7), the verify key sends the check, bound to exactly what the site holds, and the publish key attaches it as a new revision of the story (its publication time is kept). The site refuses a cover if the story or the photo's text changed after the check. It never replaces an image, never touches a story written or edited by a person, and does nothing while the desk is switched off or paused. At most 12 covers a day: the runner keeps to it, and the site enforces it itself (`NEWSROOM_AI_COVER_DAILY_LIMIT`, default 12). Five refused covers in a row pause the desk, like the other stages ("cover" stage); an added cover sets that count back to 0.
* **Keys**: all three keys. The publish key needs the scope `stories:cover`. Keys made before this release do not have it: run `install-tokens.ps1` again after the release (then revoke the old keys as in "Renewing the keys"). Until then the list and the proposals work but every attachment answers 403 `forbidden`.
* **Run it**: by hand or as its own scheduled task, any time of day (it uses the same date folder as the daily run, in its own sub-folders):
  `powershell.exe -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File "<repo>\newsroom-plugin\runner\covers.ps1"`
* **Adding it to the daily run** (the daily runner `newsroom.ps1` is being changed on another branch, so it is not edited here): after the corrections step, before the `finally` block, add
  `& (Join-Path $Plugin "runner\covers.ps1") -Desk $Desk -Plugin $Plugin -ApiBase $ApiBase -TokenDir $TokenDir -Date $Date | Out-Null`
  It writes to the same `newsroom-runs.log` and appends its own section to `NEWSROOM-LOG.md` ("covers for live stories without a photo").
* **Files**: `run\<date>\runner\covers\` (written by the runner: the list, one `story-<id>.json` per story, frozen choices, `state.json`), `run\<date>\covers\` (the photo desk's `cover-<id>.json`), `run\<date>\covers-check\<id>-<hash>\` (each check's `ccov-<id>.json`).
* **Stories still without a photo** show their section card (`/cards/<section>.svg`) in the image slots: the section name, the site's name and "No photograph is available for this story", in one dark style that reads on the light and the dark site (an image cannot follow the site's Theme switch). Social networks and search engines get the site's own brand image instead, never the card as the story's picture.
* **A photo a person already added to the library** (409 `duplicate`, for example story 56 and media #20): an editor attaches it by hand in Admin, the story's edit screen, "Choose from the library".
