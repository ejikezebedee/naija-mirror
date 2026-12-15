# AI providers for the newsroom

Owner's brief of 2026-12-14, in short: remove unnecessary dependence on Claude-specific infrastructure, support
configurable providers (including OpenAI-compatible ones) through a secure adapter, and switch on or buy nothing without
his written approval. Publishing stays automatic, with no AI label on stories.

## In short

* **Nothing changes today.** The newsroom keeps using Claude Code with your own Claude Max subscription, exactly as
  before. This was checked: the same daily run, before and after this change, starts the same programs with the same
  settings and writes the same log (see "What was tested").
* **The server runner can now use other AI providers**, chosen in one settings file (`providers.json`):
  * `claude-code`: today's set-up, the default.
  * `openai-compatible`: any service that speaks the common "chat completions" format: a model on your own PC (Ollama,
    LM Studio), OpenAI, and others. Switched off.
  * `codex-cli`: your own ChatGPT sign-in through the Codex program on your PC. **Locked**: it cannot be switched on
    yet, because Codex could use its own command line before the runner can stop it (see "Codex CLI").
* **Every provider gets the same locks.** It can read only the desk and the plugin, write only its own folder, has no
  command line, never sees a newsroom key, and cannot call the website's newsroom API. The website still checks every
  story with the same gates, whichever AI wrote it.
* **New: caps on use.** You can set a most-tokens (and, for a paid service, most-money) limit per run and per day. Every
  provider other than Claude must have them before it can start.
* **Nothing was switched on, bought or signed up for.** No real provider other than Claude was tried (see "What was not
  tested").

## Where the newsroom depended on Claude (the inventory)

| What | Where | Claude-specific? |
|---|---|---|
| Starting an AI step | `runner/newsroom.ps1` (PC) and `runner/linux/newsroom-run.mjs` (server) run `claude -p /naija-mirror-newsroom:<step> ...` with the plugin, `run-settings.json` and no other settings | Yes: the Claude Code program |
| Reading the step's result | `runner/linux/stage-output.mjs` (and `stage-output.ps1`) read Claude Code's JSON result: did it end normally, sign-in refused, usage limit | Yes: Claude Code's result format and wording |
| Signing in | the owner's subscription token (`claude setup-token`), handed only to the AI steps | Yes |
| Refusing pay-per-use | the runner stops if an Anthropic API key or a cloud switch is present | Yes (kept, unchanged) |
| The steps' instructions | `commands/*.md` (one per step), `agents/*.md` (discovery editor, reporter, verifier ...), `skills/*/SKILL.md` | The files are plain Markdown; the way they are loaded (slash commands, sub-agents, skills) is Claude Code's |
| Tools and their limits | `runner/run-settings.json` (allowed tools, no shell) and the guard `hooks/guard.mjs` + `guard-rules.mjs`, run by Claude Code before every tool call | The rules are plain code; the way they are run (a Claude Code hook) is Claude-specific |
| The fixed runner program (`bin/nm-run.mjs`), the newsroom API, the gates, the keys | the website and `bin/` | **No**: they never depended on Claude |

So the parts that tie the newsroom to Claude are only the agent program and how it loads the plugin and runs the guard.
The website's side (the scoped API, the three keys, gates G1 to G8, duplicate check, daily limit, pause and switch) works
with any AI.

## How it works now

```
newsroom-run.mjs (unchanged steps, order, folders, users, time limits)
   └─ for each AI step: the provider adapter (runner/providers/)
        ├─ claude-code       → claude -p ... (exactly as before; guard = the plugin's hook)
        ├─ openai-compatible → runner/agent/stage-agent.mjs → the model server's /chat/completions
        └─ codex-cli         → runner/agent/stage-agent.mjs → codex exec (LOCKED: the settings check refuses it)
```

For the two new providers the runner has its own small agent program (`runner/agent/`). It does what Claude Code does
for a step: it reads the step's instructions (`commands/<step>.md`), offers the plugin's skills and agents, and lets the
model use tools. The difference: **it runs every tool itself, after asking the same guard code** (`guard-rules.mjs`
`check()`), and it has no command-line tool at all. Agents get only the tools their own file lists, and an agent cannot
start another agent, as in Claude Code.

## How to switch providers

You do not need to do anything to keep Claude. To change provider later, an engineer (or you) puts a file
`providers.json` next to `NEWSROOM.md` in the runner's config folder (`/root/newsroom-runner/config/` on the server).
**No file = Claude.** A mistake in the file means nothing starts and you get an email; the runner never falls back to
another provider by itself.

**A model on your own PC (Ollama or LM Studio), free:**

```json
{
  "provider": "openai-compatible",
  "openai_compatible": {
    "enabled": true,
    "base_url": "http://127.0.0.1:11434/v1",
    "model": "qwen3:32b",
    "billing": "local"
  },
  "caps": { "run_tokens": 3000000, "day_tokens": 8000000 }
}
```

(LM Studio's address is usually `http://127.0.0.1:1234/v1`. The model must support tool calls.) Important: the server
cannot reach your PC, so a model on your PC is only usable by a runner on your PC (see "Limits").

**A paid service (for example OpenAI), only with your written approval of the spending:**

```json
{
  "provider": "openai-compatible",
  "openai_compatible": {
    "enabled": true,
    "base_url": "https://api.openai.com/v1",
    "model": "<model name>",
    "billing": "metered",
    "key_file": "openai_compatible.key",
    "price_usd_per_million_tokens": { "input": 0, "output": 0 }
  },
  "caps": { "run_tokens": 3000000, "day_tokens": 8000000, "run_usd": 5, "day_usd": 10 }
}
```

The prices are the service's own prices, written in by hand, so the money caps can be counted. The key goes into the
root-only secrets folder as the file `openai_compatible.key`, put there by you, like the Claude token (never in chat, git
or the settings file). The runner refuses a remote address marked `"billing": "local"`, refuses plain `http` to anything
but your own machine or network, and refuses `"metered"` without money caps and prices.

<a id="codex-cli"></a>**Codex CLI (your ChatGPT sign-in): locked.** The code is there, but the settings check refuses
`"provider": "codex-cli"` whatever else the file says. The reason: Codex runs its own tools (a command line, file
editing, web access) inside its own program, before the runner sees what happened. The runner switches those tools off
with Codex's own settings and stops any step in which Codex used one anyway, but stopping it afterwards is too late if a
command has already run, and the switches have not been shown to work in a real run of Codex. Unlocking it needs a real
test on your PC that proves Codex cannot run a command, then a small code change (`CODEX_CLI_LOCKED` in
`runner/providers/config.mjs`) reviewed like any other.

**Back to Claude:** delete `providers.json` (or set `"provider": "claude-code"`). Nothing else changes.

**Check before a run:** `newsroom-run --check` shows the provider, its caps and whether its key is in place;
`--check --online` also asks the provider once.

### All settings

| Setting | Meaning |
|---|---|
| `provider` | `claude-code` (default), `openai-compatible` or `codex-cli` |
| `openai_compatible.enabled`, `codex_cli.enabled` | the second switch: a chosen provider that is not switched on starts nothing |
| `openai_compatible.base_url` | the service's address, ending in `/v1` for most services |
| `openai_compatible.model` | the model's name at that service |
| `openai_compatible.billing` | `local` (your machine or local network, costs nothing) or `metered` (may bill) |
| `openai_compatible.key_file` | the key's file name in the secrets folder, ending in `.key` (default `openai_compatible.key`; none needed for a local model). A newsroom key or the Claude token is refused, by name and by value |
| `openai_compatible.price_usd_per_million_tokens` | `{ "input": ..., "output": ... }`, required for `metered` |
| `openai_compatible.max_turns`, `codex_cli.max_turns` | most model answers per step and per agent (default 80); a step that uses them all while still working fails (it never counts as finished), and an agent that does tells its step its work is unfinished |
| `openai_compatible.request_timeout_seconds` | how long one model answer may take (default 600) |
| `openai_compatible.max_output_tokens` | the most the model may write in one answer (default 8192). Set it to the model's own output limit: a server refuses a request that asks for more |
| `openai_compatible.max_tokens_param` | the name under which the most a model answer may write is sent: `max_tokens` (default; Ollama, LM Studio and most servers) or `max_completion_tokens` (OpenAI's newer models) |
| `openai_compatible.fetch_max_chars` | how much of a web page the model is shown (default 40,000 characters) |
| `codex_cli.model`, `codex_cli.codex_home`, `codex_cli.command` | Codex's model (default: its own), its sign-in folder, and how to start it (for when Codex is unlocked) |
| `caps.run_tokens`, `caps.day_tokens` | most tokens per run and per day (all desks together); required for every provider but Claude |
| `caps.run_usd`, `caps.day_usd` | most money per run and per day; required for `metered` |

## How each provider is kept in the same box

| Protection | claude-code | openai-compatible |
|---|---|---|
| No newsroom key, no Super Admin, no database or SSH access | the AI step's environment is built from nothing (runner) | the same (runner) |
| Cannot read the key folder | separate operating-system user (server box) | the same user, the same check before every run |
| Reads only the desk and the plugin; writes only its own folder; no secret files | the guard, run by Claude Code as a hook | **the same guard code**, run by the runner's agent program before every tool call |
| No command line | `run-settings.json` and the guard | there is no such tool at all (codex-cli, which has one of its own, is locked) |
| Searching files (Glob, Grep) | the guard checks the folder and the pattern | the same, **plus** every file a search finds is checked like a Read first, so `.env`, `.git`, key and token files and the beat desks are never listed or opened; Grep refuses patterns that can run for hours and stops after 10 seconds |
| Hostile web pages | Claude Code's own fetch | the page is read in one pass (a page built to be slow to read costs milliseconds), at most 3 MB, with an overall time limit |
| Never calls the newsroom API; no private addresses; no keys in web addresses | the guard | the same guard, **plus** every redirect is checked again and the connection itself refuses a name that points to a private address (a gap the Claude path still has, see SERVER-RUNNER.md), and an address written as a private or reserved IP number is refused before connecting |
| The provider's own key never leaves in a request | (Claude's token: the guard's `sk-ant-` check) | any tool request that contains the key, written or encoded, is refused |
| Folder taken back after each step, step time limit, run time limit | runner | the same runner |
| Every story checked by the website | gates G1 to G8, duplicates, daily limit, pause, switch | the same, unchanged |

## The controls you listed, and where each is enforced

The website enforces most of them for every story, whoever wrote it. "Website" means the server checks it and refuses
the story if it fails; nothing the AI does can skip it.

| Control | Enforced by | Where (code / test) |
|---|---|---|
| Discovery | AI step (discovery editor) + website: only fresh news (G2), no duplicates | `agents/discovery-editor.md`; `EditorialGates::g2Dates`, `duplicates` |
| Multilingual research | AI step instructions (search in the place's own language) + website: the excerpt must be found word for word on the page in whatever language it is written (G1), names in another script allowed only as the page writes them (G3) | `skills/source-intelligence`, `skills/newsroom-package`; `EditorialGates::g1SourceAuthenticity`, `g3Corroboration`; `tests/Feature/Newsroom/GroundingTextTest.php`, `MovementRefusalFixesTest::test_an_arabic_name_is_accepted_end_to_end_when_the_source_carries_it` |
| Source credibility | website: https only, real public sites, blocklist, no link shorteners, blogs, archives or copies, at least two organisations (G1) + AI step: outlet trust levels | `EditorialGates::g1SourceAuthenticity`, `urlProblem`; `config/newsroom_api.php`; `skills/source-intelligence` |
| Independent claim verification | website: two websites per serious claim (G3), every claim tied to a source (G4), a verification by a different key bound to the exact text (G6) + runner: a separate AI process per story that can read only that story | `EditorialGates::g3Corroboration`, `g4Traceability`, `g6Verification`; `PublishFlowTest::test_verification_needs_a_different_token_and_the_current_content_hash`; `newsroom-run.mjs` (verify stage read list); `ai-providers.test.mjs` AP-6 |
| Duplicate detection | website | `EditorialGates::duplicates`; `EditorialGatesTest::test_duplicates_by_headline_or_shared_sources` |
| Originality and copyright | website: no run of copied words from any source, quote limits (G5) | `EditorialGates::g5Rights`; `EditorialGatesTest::test_g5_copy_run_and_quotes` |
| Image licence checks | website: Wikimedia Commons only, allowed licences, credit and alt text (G5, Commons import) | `CommonsImporter`, `LicencePolicy`; `CommonsMediaTest.php` |
| SEO fields | website: headline and summary lengths, section, slug, body, links (G7) | `EditorialGates::g7Metadata` |
| Editorial gates | website: G1 to G8 at submission and again at publication | `EditorialGates`; `PublishFlowTest::test_a_failed_gate_at_publication_refuses_the_package` |
| Scheduled publishing | runner: one daily run per desk at a set time, never twice a day; website: daily limit and minimum gap between stories | `runner/linux/scheduler.mjs`; `NewsroomDesk::publishBlock`; `PublishFlowTest::test_daily_limit_and_minimum_gap_hold_publication` |
| Corrections monitoring | runner: a corrections step every run, then a separate AI check of each proposal; website: corrections only to the desk's own stories, with their own key | `commands/corrections.md`, `check-correction.md`; `SystemAccountTest::test_corrections_unpublish_and_restore_of_its_own_story` |
| Emergency kill switch | website: Admin, Newsroom desk, switch off; also an automatic pause after five refusals in a row. Stops the server and the PC alike, whatever the provider | `NewsroomDesk::publishBlock`; `PublishFlowTest::test_switched_off_or_paused_desk_holds_the_package_and_it_can_be_published_later`, `test_five_refusals_in_a_row_pause_the_desk_and_resume_resets` |
| Per-run and per-day cost and token caps | runner (**new**): checked before every AI step; a reached cap stops the run, takes back unpublished stories and emails you. For the other providers each model request inside a step is limited too: a request whose estimated size no longer fits what is left of the step's share is not sent, and the model server is told the most it may write (`max_tokens`, never more than `max_output_tokens`). The estimate counts the instructions, the conversation and the tool descriptions, at a third of their size in bytes, so text in Arabic, Chinese or other scripts is not under-counted. A cap can still be passed by the difference between the runner's estimate and the server's own count, or by a server that ignores the limit; the next check then stops the step. A step that reports no use (stopped, crashed, timed out), or whose model request got no answer or a server error (5xx) at any attempt, even if a later attempt worked or it then ended in a quota or sign-in refusal (it may still have been billed), is charged its whole share; a request the server simply refused (another 4xx, nothing written) is not; a model server that gives no counts is estimated. None of these is ever free | `runner/providers/usage.mjs`, `newsroom-run.mjs`, `agent/loop.mjs`; `ai-providers.test.mjs` AP-3, AP-6, AP-11, AP-17, AP-18, AP-19, AP-22, AP-26 to AP-29 |

No new website (PHP) code was needed: every control on the list already existed on the website except the caps, which
belong in the runner because only the runner knows what the AI used.

## Risks

* **Quality.** The newsroom's instructions were written and tuned for Claude. A local model may write weaker stories,
  call tools badly, or produce nothing. The website's gates refuse bad stories, so the main risk is fewer stories, not
  wrong ones, but a weaker verifier is also a weaker second check. Try any new provider on a quiet day with the daily
  limit low, and read the results.
* **No web search for the new providers.** Claude Code has a built-in web search; the new providers do not (any real
  search service would be a new outside service or a bill). They find stories by reading the outlets' own front pages
  and feeds listed in the plugin, which will find fewer stories.
* **Small models and long pages.** A local model with a short memory may lose track on long steps; older tool results
  are shortened to help.
* **Paid services bill per use.** The caps limit it, but the caps count what the service reports; if a service
  reported less than it bills, the caps would be off by that much. A service that reports nothing is estimated at about
  four characters a token, which is rough. The prices in `providers.json` must be kept up to date by hand.
* **A slow local model can use up a run's share.** A model request that times out may have been processed, so the
  step is charged its whole share of the caps; with a slow local model, set `request_timeout_seconds` generously.
* **"Local" is decided by the address.** `"billing": "local"` is accepted only for this machine or a local-network
  address. If a program at such an address passed the requests on to a paid service, the runner would not know; only
  point it at a model you run yourself.
* **Codex and your ChatGPT plan.** Whether your ChatGPT plan's terms allow unattended, automatic use for a business is
  your decision; check before switching it on. Codex sends the whole conversation every turn, so it uses your plan's
  allowance faster than Claude does.
* **Claude cannot be stopped inside a step by the caps.** For Claude the caps are checked between steps; one long step
  can go past a cap before the run stops. (Your Claude plan's own limits still apply, and "extra usage" must stay off.)
* **Slow searches and pages are limited, not impossible.** Grep refuses the known slow pattern shapes and stops after 10
  seconds, but a pattern can still be slow for up to the step's own time limit. Nothing leaks that way; the step only
  ends sooner.
* **Untried.** No real provider other than Claude was called in this change (below).

## What was tested, and what was not

Tested on this PC (Windows), 2026-12-14:

* **Claude path unchanged (dry run).** The full main-desk run (movements desk on, two stories, a second round, one
  correction) was run through the runner before this change (commit `ff12594`) and after it, with the same pretend
  website and pretend Claude: the same 26 programs started in the same order, the same 9 AI steps, identical command
  lines, folders and environments, the same run log, status file and result, and no usage record written.
  SIMULATION of Claude and the website.
* **New tests** `newsroom-plugin/tests/ai-providers.test.mjs` (40 tests, all pass): the settings rules, Claude's exact
  command and environment, the caps (run, day, all desks), the new providers' environment and key handling, the guard on
  every tool call (writes, shell, secret files, private addresses, the newsroom API, keys in requests), agents' own tool
  lists, budget and turn limits, the model clients' handling of keys, refusals and quotas, Codex locked, searches that
  skip secret files, slow patterns and slow pages, missing usage counted, and one end-to-end run of the agent program as
  a real process against a pretend model server on this PC. All SIMULATION: the model is pretend.
* **Security review.** Another AI agent reviewed the change for ways out of the box. Its findings were fixed (Codex
  locked, searches checked file by file, slow patterns and pages, missing usage charged, usage written after the folder
  is taken back, more private addresses, no redirects to the model server). The Codex review bot on the pull request then
  found two more, also fixed: searches inside a real step were given no folder list and so found nothing, and a model
  request that failed after it was sent was counted as free. A GPT-6-Astra review found the same two plus two more,
  also fixed: a step that ran out of turns while still working was reported as finished, and a server could send a
  negative token count to lower the counted use. A full Claude review with a separate checker then confirmed four
  more, also fixed: one model request could pass the caps by a whole answer (requests are now limited, see the caps
  row), a newsroom key could be named as the provider's key file and sent to the model server (now refused by name and
  value), web addresses written as reserved IP numbers were fetched, and unknown settings were silently ignored. A third round
  confirmed five more, also fixed: the output limit sent was the whole share (servers refuse that; now at most
  `max_output_tokens`), some failed attempts were still free (now any lost or 5xx attempt counts), the estimate left
  out the tool descriptions and under-counted other scripts, a usage record below a higher plain file read as empty on
  Windows, and a typo in an unused provider's settings stopped even Claude runs (now only the chosen provider's
  settings are checked). These are AI reviews, not an independent human review.
* **All runner and plugin tests:** 281 tests, 270 pass, 11 skipped (Linux-only checks, the same 11 as before), 0 fail on Windows; on Linux (WSL Ubuntu) 281, 268 pass, 13 skipped, 0 fail.
* **Website tests and Larastan:** Larastan reports no errors and needed no new baseline entries. The website's 823 tests
  ran on this PC: 817 pass, 5 skipped, and 1 error in `PodcastTest`, a test that runs in a separate PHP process and fails
  here only because this PC's PHP set-up loads some modules twice and prints warnings (no PHP code changed). The
  GitHub checks on the pull request run them all again on a clean machine.

**Not tested:**

* No real Ollama, LM Studio, OpenAI or Codex call was made, and no real newsroom run with any of them. Whether a given
  local model can do the newsroom's work well enough is unknown.
* Codex: nothing real. Its event format was taken from its documentation and earlier versions, not from a real run of
  version 0.177, and the check that refuses Codex's own tools was tried only with pretend events. That is why it is
  locked.
* The Linux server box with a new provider (the GitHub check builds the box and repeats its own tests, but not with a
  new provider).

## Limits of this change

* **The PC runner (`newsroom.ps1`) still uses only Claude.** The provider switch is in the server runner. Your PC's
  Ollama, LM Studio and Codex can only be used by a runner on your PC; adding the same switch to `newsroom.ps1` is a
  separate piece of work (proposed as a follow-up).
* **The server cannot use a model on your PC.** On the server, the choices are Claude (today), a paid service (needs
  your approval), or a model server on the server itself (a server change and a weak fit for its 4 processors and no
  graphics card).
* Not deployed. Nothing on the server or in the production runner settings was changed.

## Decisions only you can make

1. **Which provider.** Recommendation: stay on Claude for now; it is the only one tried with the real newsroom.
2. **A supervised trial with a free local model** on your PC (needs the PC runner switch above first), with a low daily
   limit, before any real use.
3. **Any paid provider** (OpenAI or another): which one, and the money caps per run and per day, in writing.
4. **Codex with your ChatGPT plan:** whether its terms allow this use, and whether to have it tested for real so it can
   be unlocked (it stays locked until then).
5. **A search service for the new providers:** none (today), a self-hosted one on the server (a server change), or a
   paid one.
6. **Caps for Claude too** (optional): for example a token cap per day, so a heavy run cannot use up your plan's
   allowance for your own work.

## Files

| File | What it is |
|---|---|
| `newsroom-plugin/runner/providers/config.mjs` | reads and checks `providers.json` |
| `newsroom-plugin/runner/providers/index.mjs` | the three adapters: how each starts an AI step |
| `newsroom-plugin/runner/providers/usage.mjs` | tokens and money per step, the day's record, the caps |
| `newsroom-plugin/runner/agent/stage-agent.mjs` | one AI step with a non-Claude provider (started by the runner) |
| `newsroom-plugin/runner/agent/loop.mjs` | the agent program: instructions, skills, agents, budget |
| `newsroom-plugin/runner/agent/tools.mjs` | its tools, each behind the guard; safe web fetching |
| `newsroom-plugin/runner/agent/models.mjs` | the OpenAI-compatible client and the Codex turn |
| `newsroom-plugin/runner/agent/plugin-files.mjs` | reads the plugin's commands, agents and skills |
| `newsroom-plugin/runner/linux/newsroom-run.mjs` | the server runner, now asking the adapter for each AI step |
| `newsroom-plugin/tests/ai-providers.test.mjs` | the tests |
