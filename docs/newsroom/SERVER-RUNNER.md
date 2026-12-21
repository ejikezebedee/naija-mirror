# The newsroom on the server (server runner)

Owner's request, 2026-12-12, in his words: "i will like this automatic publishing my agent to be able to be running on
the background even if my computer is off, that nothing will make it fail if my system is offline, and i dont need to be
sign in before thing should be done, so build your own direct connection into the platform to carry on with your task
without any human around".

## In short

Today the newsroom runs on your PC every morning at 07:00. If the PC is off, asleep or signed out, nothing is published.

The server runner does the same daily run on the server (kvm4) instead, in its own sealed box (a Docker container). Your
PC can then be off. Nobody needs to be signed in. It uses the same steps, the same safety checks and the same website
rules as the PC.

**State today: built and tested on the PC only. It is NOT on the server and NOTHING has been switched on.** Putting it on
the server needs your approval first (see "What you approve").

## What it does each day

1. At 07:00 Lagos time the server's clock starts the run of the main desk.
2. The run does exactly what the PC does, in the same order: it checks the desk is on, researches stories, (if your
   Movements desk switch is on) runs the movements desk, checks and fixes packages, files them, has each one checked by a
   separate verifier, publishes those that pass, gives refused stories one second chance, looks for corrections, takes
   back anything unpublished, and writes the daily log.
3. If something goes wrong, you get an email at newsroom@ from the server's existing health watch (the same one that
   tells you when the website is down). No new outside service is used.

The beat desks (africa, asia, americas, europe-mideast, nigeria, igbo, and since 2026-12-14 oceania, science and accountability) can run on the server too, but they are switched
off until you decide (see "Beat desks").

## What it uses (no extra bill while your plan's extra usage is off)

Your decision of 2026-12-12: "make use of my already Anthropic subscription ... don't put extra bill on me while am
using Anthropic Max subscription".

* **Claude: only your own Claude Max subscription.** You make a token for it yourself with `claude setup-token` on your
  PC and put it on the server yourself (`deploy/newsroom-runner/OWNER-STEPS.md`). There is no API key, no pay-per-use,
  no Console workspace and no new paid service.
* **Your plan's "extra usage" must stay off.** Claude plans can have an "extra usage" setting (claude.ai, Settings,
  Usage) that keeps your account working past the plan's limits and charges you for it. The runner cannot see or
  change it. While it is off, a run that reaches the limit stops with "usage limit reached" and nothing is charged;
  if it were on, the runs could go on and be charged to you without any email. Check it is off before switching the
  runner on (OWNER-STEPS.md, step 0).
* **It refuses pay-per-use.** Nothing starts, and you get an email, if the box's settings hold ANTHROPIC_API_KEY,
  ANTHROPIC_AUTH_TOKEN or a cloud provider switch, or if the key folder holds a file whose name looks like an API key
  file (for example `anthropic_api_key`) or any file that holds an Anthropic API key (`sk-ant-api...`), whatever its
  name. Copies of your own token file (`claude_oauth_token.bak` and the like) are not taken for API keys. It never
  switches to paid use by itself.
* **Things to know.** The token lasts about a year; you renew it. The runs share your plan's usage limits with your own
  Claude work, so on a heavy day of your own use the morning run can stop with "usage limit reached" (you get an email;
  the next run tries again).
* **The server itself is already paid for.** The runner is limited to 3 GB of memory and 1.5 of the server's 4
  processors, so the website keeps priority.

## How it stays safe

* **The keys stay with you.** You create every key, and the Claude token, yourself and put them into a folder on the
  server that only the server's administrator account (root) can open. Nobody else sees them: not the agent, not the
  chat, not git, not the logs. The runner never prints a key; the self-test shows only how many characters each key
  has. If the Claude token file is missing, or others could read it, nothing starts.
* **Three separate users inside the box.** The part that reads your key files hands each key only to the one small
  fixed program step that needs it. The AI writing and checking stories runs as a different user that the operating
  system itself stops from reading the key folder, even if every other safety check failed. Only the AI steps get the
  Claude token; the program that talks to the website never does. Before every run the runner tests this; if the AI's
  user could read the keys, the run does not start.
* **The AI can write only its own folder, and only while its step runs.** The desk folder, the run log and your
  instructions belong to root; the runner program's own records belong to its user. The AI's user may write only the
  one folder of the step it is doing. As soon as the step ends, the runner program takes that folder back (every file in
  it becomes the runner program's own copy, and the folder is closed), so a later AI step cannot change an earlier
  step's work, for example a verifier's verdict. Before every run the runner checks this too (see "Folders").
* **Same guard as on the PC.** The AI has no command line, may read only its desk and the plugin, may write only its own
  stage folder, and can never call the website's newsroom API. The website still checks every story (gates G1 to G8,
  daily limit, duplicates, automatic pause), exactly as for the PC.
* **Sealed box.** The container has its own network, no access to Docker or Coolify, a read-only system, and only three
  permissions: two to switch to the separate users, and one to stop those users' programs (without it, a stuck AI step
  could not be stopped and would keep running and using your allowance). Before every run the runner proves it can stop them; if
  it cannot, the run does not start and you get an email.
* **Time limits.** Each AI step stops after 4 hours and the whole run after 23 hours (as the PC's scheduled task). When a
  limit is reached, the step going is stopped, nothing new starts, unpublished stories are taken back and the log is
  written.
* **Short website outages do not cost the day.** If the website does not answer the first check (for example while it is
  restarting for a release), the runner tries again after 2, 5, 10, 15 and 30 minutes. A refused key is not retried.
* **Interrupted runs are cleaned up.** If the box is stopped or restarted in the middle of a run, the next start marks
  that run as interrupted (you get an email) and takes back its unpublished stories, without using Claude.
* **No crash loops.** Each desk can start at most once a day by the clock (the start is written down before it begins), so
  a crash or restart can never make it run again and use up your plan's allowance. At most two runs at once.
* **Off by default.** Installing it publishes nothing until you switch it on.

## What you approve

Nothing below happens until you say so in chat:

1. **Putting the runner on the production server kvm4** (a new container next to the website). This is a production
   change.
2. **The alert line in the health watch** (a one-line change to `/root/bin/naija-mirror-watch`, a server setting).
3. Your decisions: how long the newsroom keys last (90 days today), and whether the beat desks run daily on the server.

## What you do (step by step, once approved)

You type these yourself. Each box is copy and paste. Steps 3, 4 and 5 handle keys: do them yourself, never paste a key
into chat, email or a file on your PC.

**1. Open the server and make the folders**

```bash
ssh kvm4
install -d -m 700 /root/newsroom-runner/secrets
install -d -m 755 /root/newsroom-runner/config
```

**2. Copy your standing instructions (NEWSROOM.md) from the PC to the server.** In PowerShell on the PC:

```powershell
scp "$env:USERPROFILE\NaijaMirrorNewsroom\NEWSROOM.md" kvm4:/root/newsroom-runner/config/NEWSROOM.md
```

When you change NEWSROOM.md later, copy it again the same way. Every run reads it fresh.

**3. Your Claude token** (your Max subscription only). Follow `deploy/newsroom-runner/OWNER-STEPS.md`, steps 1 and 2:
you run `claude setup-token` on your PC and put the token into `/root/newsroom-runner/secrets/claude_oauth_token`
yourself. Put a reminder in your calendar 11 months from today to renew it.

**4. The three newsroom keys for the server** (new keys, separate from the PC's). On the server:

```bash
umask 077
for r in research verify publish; do
  docker exec app-hrqivekvguedt1qcbt9ykqey php artisan newsroom:token create "server-$r-$(date +%Y%m%d-%H%M%S)" --role=$r --days=90 --plain > /root/newsroom-runner/secrets/$r.token
  chmod 400 /root/newsroom-runner/secrets/$r.token; wc -c /root/newsroom-runner/secrets/$r.token
done
```

The keys go straight into the files; only their lengths are shown (each should be more than 20).

**5. Get the code and start the box** (the approved version; the commit is named in the approval):

```bash
git clone https://github.com/ejikezebedee/naija-mirror.git /root/newsroom-runner/src
cd /root/newsroom-runner/src && git checkout <approved commit>
docker compose -f deploy/newsroom-runner/docker-compose.yml up -d --build
```

**6. Self-test.** The first one checks everything offline; the second also asks the website and Claude once (a tiny
part of your plan's allowance):

```bash
docker exec newsroom-runner newsroom-run --check
docker exec newsroom-runner newsroom-run --check --online
```

Every line must start with `ok`. If one says `FAIL`, it says what to fix.

**7. Alerts** (only after you approved step 2 of "What you approve"):

```bash
install -m 755 /root/newsroom-runner/src/deploy/newsroom-runner/newsroom-runner-checks /root/bin/newsroom-runner-checks
cp /root/bin/naija-mirror-watch /root/bin/naija-mirror-watch.bak-$(date +%Y%m%d)
```

Then add this one line to `/root/bin/naija-mirror-watch`, directly under the line that mentions `glp1clearly-checks`:

```bash
while IFS= read -r l; do [ -n "$l" ] && problems+=("$l"); done < <(/root/bin/newsroom-runner-checks)
```

**8. Switch on, then switch the PC task off** (so the two never run the same desk on the same day):

```bash
docker exec newsroom-runner newsroom-ctl on
```

```powershell
schtasks /Change /TN "Naija Mirror newsroom" /DISABLE
```

Switching on takes effect from the next 07:00. If 07:00 has already passed today, the server waits until tomorrow, so a
day the PC already ran is never run twice. To run today anyway: `docker exec newsroom-runner newsroom-ctl run main`.

## The PC and the server must never both run the same desk on the same day

Two ways were considered:

1. **A simple rule (recommended, works today):** the server is off until you switch it on, and when you switch it on you
   switch the PC task off (step 8). To go back to the PC: `newsroom-ctl off` on the server, then
   `schtasks /Change /TN "Naija Mirror newsroom" /ENABLE` on the PC. The server also never catches up a run whose time had
   already passed when you switched it on.
2. **A claim on the website (not built):** both runners would ask the website "may I run desk X today?" before starting,
   and the website would say yes only once a day. That needs a change to the website and a release, so it was not built.
   Even if both did run, the website's duplicate check and daily limit still stop double publishing; the risk is wasted
   allowance, not wrong stories.

## Daily use

* **Did it run?** `ssh kvm4 docker exec newsroom-runner newsroom-ctl status` shows the timetable, what is running, and the
  last run of each desk with its result (for example `ok (2 published, 5 not published)`) and any problems.
* **The day's log for you:** `ssh kvm4 docker exec newsroom-runner cat /var/lib/newsroom/desks/main/NEWSROOM-LOG.md`
* **The detailed run log:** `ssh kvm4 docker exec newsroom-runner tail -n 100 /var/lib/newsroom/desks/main/newsroom-runs.log`
* **Emails** come from the health watch when: a run failed; a step failed (`RUNNER STEP FAILED`); an AI step failed
  (`AI STAGE FAILED`, for example it ran out of memory or hit its 4-hour limit); a run produced no stories at all
  although the desk had room; a run hit its 23-hour limit; a run was interrupted (box stopped or restarted); the Claude
  token was refused or your plan's usage limit was reached; an API key or other pay-per-use setting was found (nothing
  starts until it is removed); a desk's folders are not laid out safely; the desk was paused automatically; the
  newsroom keys expire within 14 days; no run started in the last 26 hours; or the box stopped reporting. You get one
  more email when it is fine again.
* **Stop publishing at once:** as always, Admin, Newsroom desk, switch off. That stops the server and the PC alike.

## Start, stop, update, roll back

| To | Do (on the server) |
|---|---|
| Pause the timetable (a running run finishes) | `docker exec newsroom-runner newsroom-ctl off` |
| Resume | `docker exec newsroom-runner newsroom-ctl on` |
| Run one desk now | `docker exec newsroom-runner newsroom-ctl run main` (or a beat name) |
| Stop the box | `cd /root/newsroom-runner/src && docker compose -f deploy/newsroom-runner/docker-compose.yml stop` (a running run withdraws its unpublished stories first; allow up to 3 minutes. If that is not enough, the next start finishes the job) |
| Update to a new approved version | `docker tag naija-mirror-newsroom-runner:local naija-mirror-newsroom-runner:previous`, then `git fetch && git checkout <commit>` and `docker compose -f deploy/newsroom-runner/docker-compose.yml up -d --build` |
| Roll back an update | `docker tag naija-mirror-newsroom-runner:previous naija-mirror-newsroom-runner:local` and `docker compose -f deploy/newsroom-runner/docker-compose.yml up -d --no-build` |
| Remove it completely | `newsroom-ctl off`, then `docker compose -f deploy/newsroom-runner/docker-compose.yml down` (the data volume with the desk logs stays; add `-v` to delete it), delete `/root/newsroom-runner/secrets` (this also removes your Claude token from the server), revoke the three server keys (`docker exec app-hrqivekvguedt1qcbt9ykqey php artisan newsroom:token revoke <name>`, names from `docker exec app-hrqivekvguedt1qcbt9ykqey php artisan newsroom:token list`), remove the alert line, and switch the PC task back on |

Nothing on the website changes when you start, stop or remove the runner.

## Renewing the newsroom keys

They last 90 days. The runner emails you 14 days before. Do step 4 again (it replaces the three files), then revoke the
old ones: `docker exec app-hrqivekvguedt1qcbt9ykqey php artisan newsroom:token list` shows the names; revoke each old
`server-...` name with `docker exec app-hrqivekvguedt1qcbt9ykqey php artisan newsroom:token revoke <name>` (the website
runs inside its container, so every `php artisan` command goes through `docker exec`).

## Renewing the Claude token

About once a year, or when an email says "Claude sign-in refused": follow "Renewing the token" in
`deploy/newsroom-runner/OWNER-STEPS.md`. There is nothing else to switch: the runner has no other way to sign in to
Claude, on purpose.

## Folders

Security review of 2026-12-12 (findings 1 and 2): the AI's user must not be able to change what the runner program or
root later trusts. Inside the box's data volume (`/var/lib/newsroom`):

| Folder or file | Belongs to | Who may write it |
|---|---|---|
| `desks/`, `desks/beats/`, each desk folder (`desks/main`, `desks/beats/<beat>`) | root | root only |
| `<desk>/newsroom-runs.log`, `<desk>/NEWSROOM.md` | root | root only (never written through a link) |
| `<desk>/run/` and everything the runner program makes in it | the runner user | the runner user only |
| `<desk>/NEWSROOM-LOG.md` (your daily log) | the runner user | the runner user only |
| `<desk>/run/<date>/<the step's folder>` (for example `work`, `verify/<story>`) | the runner user | the runner user, and the AI's user only while that step runs |
| `stage-home/` | the AI's user | the AI's user only |
| `state/` (timetable switch, locks) | root | root only |

After each AI step the runner user takes its folder back (`stage-folder.mjs seal`): every file the AI wrote is replaced by
the runner user's own copy, links and other special files the AI made are removed (never followed), and the folder is
closed again. Root then checks that the AI's user owns nothing there; if that fails the run stops. Without this, every
AI step, which all run as the same user, could still change every earlier step's files.

Before the take-back, every process of the AI's user is stopped (security review of 2026-12-12): first politely, then
by force, as that user and by root. Even when the process list shows none, one forced stop of all of that user's
processes is still sent, and a process whose main part has ended while other parts of it still run (it looks dead in
the process list) is counted as running (check of 2026-12-12). If even one is still running after that, the folder is
not taken back and the run stops with an alert ("could not be stopped"): restart the container. The take-back itself also refuses to go on if
anything in the folder changes while it works (a folder replaced by a link, a file removed or added): it never follows a
link, and on Linux it works inside the folders it has opened, so a swapped name cannot send it elsewhere. That also
stops the run ("changed while it was taken back").

The AI steps of all desks take turns: while one desk's AI step runs (from just before its folder is opened until it has
been taken back), another desk waits for its own AI step, and the run log says so ("waiting for the AI stage user").
The runner program's steps (checking, filing, publishing) of two desks can still run at the same time. This is what
lets the runner stop every process of the AI's user without stopping another desk's AI step.

The image makes these folders for the main desk and all nine beat desks. Before every run the runner checks them (a
folder that is a link, belongs to the wrong user or can be written by others stops the run before anything starts) and
proves, as the AI's user, that it cannot write the desk, the runner's folders or the logs. The self-test
(`newsroom-run --check`) shows the same checks. If a run says a desk's folders are "not laid out safely", do not change
them by hand: tell the agent.

## Weekly allowance

Your decision of 2026-12-21, after your Claude plan's weekly limit ran out on Thursday 18 December and no desk could work
until Monday: the runner spreads your plan over the week, so the site gets news every day.

* **Nigeria runs every day.** What it needs until the end of the week is kept aside first. The runner's own estimate never
  stops it; only Claude's own limit can. So in a week in which the runs cost much more than usual, the week can go above
  the figure in `units`.
* **All other desks, the main desk too, take turns.** The one that has waited longest is first. Each day gets an even
  share of what is left of the week. The first in line runs even when it needs more than the day's share; the next days
  then get a little less. With the figures of December 2026 each of them, the main desk too, runs about every
  three to four days.
* **A desk whose turn it is not** is shown as "held: weekly allowance". That is normal: no alert, no failure.
* **A desk that ends without doing anything** (for example its folders are refused) gives its share to the others the same
  day. When that happens to it twice in a row, or a limit cuts it off early twice in a row, it goes behind the others.
* **When Claude says the weekly limit is reached**, the desks wait until the reset it names, and then they go on by
  themselves. Only one desk (Nigeria) still starts, once a day at its time. While the limit holds, its AI steps fail at once
  and nothing new is written, and you get the usual email that the usage limit was reached. If it can work (Claude lifted the
  limit early, or you changed your plan), all desks go on. To try sooner: `newsroom-ctl run <desk>`. A desk that is
  working is never stopped for the allowance.
* **It is an estimate.** The runner counts what its own desks used, in "units" (input + cache writes + a tenth of cache
  reads + five times output). Claude's own meter cannot be seen from here, and your own use of Claude counts against the
  same limit. In a week in which you use Claude a lot, the limit can still come early.
* If the usage cannot be read, all desks run by the timetable as before, and the container log says so once.

`docker exec newsroom-runner newsroom-ctl status` shows how much of the week is used, today's desks, the held desks and the
next reset. `newsroom-ctl run <desk>` still runs a held desk, also while the limit holds; it counts against the week.

**To change it**, edit `/root/newsroom-runner/config/schedule.json` on the server. It is read again within a minute; no
restart. Without the block, the values below are used:

```json
"weekly_allowance": { "enabled": true, "units": 95000000, "always": ["nigeria"], "week_start": "monday 02:00" }
```

| To | Change |
|---|---|
| Let the desks use more or less each week | `units`. 95 million is nine tenths of the 105 million the desks used in the week that ran out (14 to 18 December 2026). Raise it if a week ends with the limit never reached; lower it if the limit comes before Monday |
| Choose the desks that run every day | `always`, for example `["nigeria", "main"]`. Every desk here leaves less for the others (main alone needs about 90 million a week). Keep at least one desk here that is switched on: only these are sure to run every day |
| Follow another reset time of your plan | `week_start`, a weekday and a time in Lagos (Claude, Settings, Usage shows it) |
| Turn it off | `"enabled": false`: every desk runs at its time every day, as before 2026-12-21, also after the limit is reached |

A mistake in the block never stops the desks: the wrong setting is named in `newsroom-ctl status` and in the container log,
and its default is used.

## Beat desks

The runner knows the same nine beats as the PC (africa, asia, americas, europe-mideast, nigeria, igbo, oceania, science,
accountability), each in its own
folder beside the main desk, with its own log and lock. Every step of a beat run tells the runner program its beat, so
a beat can use only its share of the day's stories (at most half of what is left, never more than 10), as on the PC. A
beat run needs the beat-desk version of the plugin (branch `feature/newsroom-beats`, with that share rule); with an
older plugin a beat run is refused and nothing starts. Movement stories and corrections stay with the main desk.

They are switched off in the timetable. To switch some on, copy `deploy/newsroom-runner/schedule.example.json` to
`/root/newsroom-runner/config/schedule.json`, set `"enabled": true` for the beats you want and keep `max_parallel` at 2.
Each beat desk uses roughly as much of your plan's allowance as one main-desk run (estimate), so every beat you switch
on makes it likelier that your plan's usage limit is reached. The timetable starts at most 7 desks a day
(`max_starts_per_day`); to run more than six beats beside the main desk, raise it (at most 14).

**The three beats added on 2026-12-14 (oceania, science, accountability) on a server installed earlier:** Docker copies
the image's folders only into a new data volume, so an existing volume has no folders for them. Until they are made,
the self-test reports those three desks' folders as missing, and a run of one of them is refused before anything
starts (the other desks are not affected). Before switching one on, make its folders once, as the image does, from the server itself, because the container may not change file
owners (this is a change on the server: only with your approval; done on the live server on 2026-12-15):

```sh
B=$(docker volume inspect -f '{{.Mountpoint}}' naija-mirror-newsroom-runner_newsroom-data)/desks/beats
for d in oceania science accountability; do install -d -o root -g root -m 755 $B/$d && install -d -o 10001 -g 10000 -m 755 $B/$d/run && { [ -e $B/$d/NEWSROOM-LOG.md ] || install -o 10001 -g 10000 -m 644 /dev/null $B/$d/NEWSROOM-LOG.md; }; done
```

Then run the self-test again.

## What is not done, and limits

* **Not installed, not switched on.** Everything in "What you do" is waiting for your approval.
* **Checked only on the PC so far:** the tests run the real runner program against a pretend website and a pretend
  Claude; they prove the order of the steps, that the AI never holds a newsroom key, that the runner refuses to start
  with an API key present, and that the Claude token reaches only the AI steps. The separate users, the folder rules
  and the reduced permissions were also tried on the PC's Linux (WSL) as root with only the box's permissions (an
  imitation of the box, not Docker): the end-to-end test passed as the three users, and the AI's user could not write
  the desk, the runner's folders or the logs. The image build itself could not be tried (no Docker here); a GitHub
  check (`.github/workflows/newsroom-runner.yml`) builds the image and repeats the test inside it once the branch is on
  GitHub. Until that check is green, treat the box as untested.
* **Not checked:** a real Claude run on the server with your subscription token (only a pretend Claude was used), and
  how much of your plan's allowance one daily run uses.
* **Not checked:** that the box can reach thenaijamirror.com through the server's own public address (the self-test
  `--check --online` shows it); how much memory Claude uses per run on Linux.
* **Same server as the website.** The runner reads web pages chosen by an AI on the same machine as the website, Coolify
  and the mail server. It is sealed off as far as Docker allows, but its network is a plain Docker network: the AI's web
  reading could reach the server itself through the network's gateway address and any service listening on the server.
  The guard refuses private addresses written as such, but not a public name that points to a private address (review
  of 2026-12-12, not tested in a container). A firewall rule that stops the box reaching the server's private addresses
  is recommended and would need your approval (a server setting); it is not part of this change.
* **Two desks at the same time.** Up to two desks can run at once, but their AI steps take turns (see "Folders"), so
  one desk's AI step never runs beside another's. A desk whose AI step waits for the other desk's takes longer; the
  23-hour limit of a run still applies while it waits.
* **The guard's web-address check is a second line, not a wall.** The AI steps hold the subscription token (the Claude
  program needs it), and the guard stops them reading their own environment. Since the review of 2026-12-12 the
  web-address and search check refuses anything with the token's `sk-ant-` beginning (however often it is encoded, and
  also in the host name), newsroom keys, and runs of 40 or more random-looking letters and digits. Shorter random
  pieces pass on purpose: YouTube, Spotify, Google Drive and share links carry ids that look like that (a shorter limit
  refused them, check of 2026-12-12). A link refused only because of a tracking part such as `fbclid` gets a reason
  that says to leave it out. Data cut into small pieces would still pass; the real protection is that the AI cannot
  read the token file or other keys.
* **The health watch runs on the same server**, so it cannot tell you if the whole server is down. An outside check
  remains open (it would be a new outside service, so your decision).
* **Covers for live stories** (`covers.ps1`, branch `feature/newsroom-covers`) are a separate PC script and are not part
  of the server runner yet.

## Files

| File | What it is |
|---|---|
| `newsroom-plugin/runner/linux/newsroom-run.mjs` | the run, step for step as `newsroom.ps1`; also the self-test |
| `newsroom-plugin/runner/linux/scheduler.mjs` | the clock and the `newsroom-ctl` commands |
| `newsroom-plugin/runner/linux/allowance.mjs` | the weekly allowance: the week, the usage, the day's plan, the limit message (no files, no clock) |
| `newsroom-plugin/runner/linux/usage-scan.mjs`, `usage-reader.mjs` | read the desks' usage from Claude Code's session records, as the AI's user |
| `newsroom-plugin/runner/linux/stage-output.mjs` | reads Claude's output for sign-in and usage-limit problems (as `stage-output.ps1`) |
| `newsroom-plugin/runner/providers/`, `newsroom-plugin/runner/agent/` | the AI provider adapter (Claude by default; other providers off) and the caps on use: see `docs/newsroom/AI-PROVIDERS.md` |
| `newsroom-plugin/runner/linux/desk-lock.mjs` | one run per desk at a time |
| `newsroom-plugin/runner/linux/stage-folder.mjs` | opens an AI step's folder before the step and takes it back after it |
| `deploy/newsroom-runner/Dockerfile`, `Dockerfile.dockerignore`, `docker-compose.yml` | the box |
| `deploy/newsroom-runner/newsroom-runner-checks` | the health-watch check |
| `deploy/newsroom-runner/schedule.example.json` | the timetable (same as the built-in one) |
| `deploy/newsroom-runner/OWNER-STEPS.md` | how you make your Claude token and put it on the server yourself |
| `newsroom-plugin/tests/server-runner.test.mjs`, `server-runner-e2e.test.mjs` | the tests |
| `.github/workflows/newsroom-runner.yml` | the GitHub check (build and test only, never publishes an image) |
