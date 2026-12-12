#!/usr/bin/env node
// newsroom-run.mjs - the server runner of The Naija Mirror automated newsroom (owner's request of 2026-12-12: "running
// on the background even if my computer is off ... without any human around"). It does on a Linux server, in its own
// container, what runner/newsroom.ps1 does on the owner's PC, step for step and in the same order, with the same exit
// codes and log lines. See docs/newsroom/SERVER-RUNNER.md.
//
//   node newsroom-run.mjs [--beat <beat>] [--date YYYY-MM-DD]      one run of the main desk, or of one beat desk
//   node newsroom-run.mjs ... --finish                              only take back the unpublished packages of an
//                                                                   interrupted run and write the log (newsroom.ps1
//                                                                   -Finish); the scheduler starts it after a restart
//   node newsroom-run.mjs --check [--online]                        self-test (offline; --online also asks the site
//                                                                   and Claude once)
//
// Who holds what (stronger than on the PC, where everything runs as one Windows user):
//  * The three newsroom keys and the Claude credential are files the OWNER placed in a root-only folder
//    (/run/newsroom-secrets in the container, /root/newsroom-runner/secrets on the server). This program reads them
//    and refuses files that others could read.
//  * The fixed runner program (bin/nm-run.mjs) runs as its own user (nmrunner) and gets ONLY the keys its step needs,
//    as environment variables of that one process. It cannot read the key files.
//  * The AI stages (claude -p) run as a third user (nmstage) with a cleaned environment: no newsroom key at all, only
//    the folders of their stage and the one Claude credential (which the CLI needs to work, as on the PC). The
//    operating system stops them reading the key files or the runner's environment, even if the guard
//    (hooks/guard.mjs) failed. They run with run-settings.json, the plugin's guard hook and no shell, exactly as on
//    the PC. Never --bare: bare mode skips the plugin hooks, which would switch the guard off.
//  * Before every run the users are checked: if a stage user could read the key folder, the run does not start.
//  * Each desk has one runner at a time (lock in the runner's own state folder); beat desks have their own folders,
//    beside the main desk (not inside it), so the main desk's stages cannot reach them. Every runner step of a beat run
//    gets --beat, so nm-run.mjs holds the beat to its share of the day.
//  * Time limits: 4 hours per AI stage, 23 hours per run. A stopped child is waited for until it has really ended
//    (with its process group); before every run the orchestrator proves it can stop both users' processes.
//
// Exit codes, as newsroom.ps1 and newsroom-beats: 0 run done (or desk off/paused), 1 run failed, 2 bad use or unsafe
// set-up (nothing started), 3 another runner is working this desk (nothing started).
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { testSignInProblem, testCreditProblem, stageText } from './stage-output.mjs';
import * as deskLock from './desk-lock.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
export const VERSION = 'server-runner 1';
// The beat desks of branch feature/newsroom-beats (beat-lock.ps1), same names, same order.
export const BEATS = ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo'];
// The post-verify round starts only while this much of the run's time is left (as newsroom.ps1).
export const ROUND_LATEST_HOUR = 18;
export const TOKEN_ENV = { research: 'NM_TOKEN_RESEARCH', verify: 'NM_TOKEN_VERIFY', publish: 'NM_TOKEN_PUBLISH' };
// Exactly one of these files must be present. Nothing ever switches from one to the other by itself.
export const CLAUDE_FILES = { anthropic_api_key: 'ANTHROPIC_API_KEY', claude_oauth_token: 'CLAUDE_CODE_OAUTH_TOKEN' };
const CLAUDE_KIND = { anthropic_api_key: 'api-key', claude_oauth_token: 'subscription-token' };
// Lists from the runner: ids to verify, or "<story id> <check folder>" pairs (the same rule as newsroom.ps1).
export const LIST_LINE = /^([a-z0-9][a-z0-9-]{0,39}|[0-9]+ [0-9]+-[0-9a-f]{12})$/;
const DATE = /^\d{4}-\d{2}-\d{2}$/;
const TOKEN_FORMAT = /^[A-Za-z0-9_\-.|]{20,200}$/;      // nm-api.mjs tokenFor()
const CREDENTIAL_FORMAT = /^[\x21-\x7e]{20,1000}$/;      // one line, no spaces
const MAX_OUT = 4 * 1024 * 1024;
const LOG_ROTATE_BYTES = 10 * 1024 * 1024;
const LOG_KEEP = 5;
export const KEY_WARNING_DAYS = 14;

export const DEFAULTS = {
  dataRoot: '/var/lib/newsroom',
  secretsDir: '/run/newsroom-secrets',
  configDir: '/etc/newsroom-runner',
  statusDir: '/var/lib/newsroom-status',
  apiBase: 'https://thenaijamirror.com/api/newsroom/v1',
  timeZone: 'Africa/Lagos',
  plugin: path.resolve(HERE, '..', '..'),
  stageTimeoutMs: 4 * 3600 * 1000,
  // A publish step may wait out the owner's minimum gap for up to 16 hours (nm-run LIMITS.maxTotalGapWaitSeconds).
  runnerTimeoutMs: 18 * 3600 * 1000,
  finalStepTimeoutMs: 10 * 60 * 1000,
  // The whole run stops after 23 hours, as the PC's scheduled task (newsroom.ps1) and the beat runs' watchdog
  // (feature/newsroom-beats -MaxHours): the step going then is stopped, and withdraw and the owner's log still run.
  maxRunMs: 23 * 3600 * 1000,
  // A preflight that fails for a reason other than a refused key (the site restarting for a release, a short outage)
  // is tried again after these waits, about an hour in all. Preflight uses no Claude, so retrying costs nothing.
  preflightRetryMs: [2, 5, 10, 15, 30].map((m) => m * 60 * 1000),
};
// A newsroom key the site refused will not start working by waiting: no retry.
const KEY_REFUSED = /status check failed: (unauthenticated|forbidden|token_)/;

// ---------------------------------------------------------------------------------------------------------------
// Small helpers

const parts = (now, timeZone) => Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
  timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
}).formatToParts(now).map((p) => [p.type, p.value]));
export const localDate = (now, timeZone) => { const p = parts(now, timeZone); return `${p.year}-${p.month}-${p.day}`; };
export const localStamp = (now, timeZone) => { const p = parts(now, timeZone); return `${p.year}-${p.month}-${p.day} ${p.hour}:${p.minute}:${p.second}`; };
const oneLine = (s, max = 200) => String(s ?? '').replace(/[\u0000-\u001f\u007f]+/g, ' ').trim().slice(0, max);
const isRoot = () => typeof process.getuid === 'function' && process.getuid() === 0;

export function parseIds(env = process.env) {
  const n = (v) => (v !== undefined && v !== '' && /^\d{1,7}$/.test(String(v)) ? Number(v) : null);
  const runnerUid = n(env.NM_RUNNER_UID); const stageUid = n(env.NM_STAGE_UID); const gid = n(env.NM_DESK_GID);
  if (runnerUid === null && stageUid === null && gid === null) return null;
  if (runnerUid === null || stageUid === null || gid === null || runnerUid === 0 || stageUid === 0 || runnerUid === stageUid) {
    throw new Error('NM_RUNNER_UID, NM_STAGE_UID and NM_DESK_GID must all be set, non-zero, and the two users different');
  }
  return { runnerUid, stageUid, gid };
}

// The plugin's research stage understands "<date> beat=<beat>", and bin/nm-run.mjs understands --beat (and holds the
// beat to its share of the day, beatShare()), only after branch feature/newsroom-beats is merged. A beat run on an
// older plugin would run without that share, so it is not started at all.
export function beatsSupported(plugin) {
  try {
    return /beat=<beat>/.test(fs.readFileSync(path.join(plugin, 'commands', 'research.md'), 'utf8'))
      && /\bbeatShare\b/.test(fs.readFileSync(path.join(plugin, 'bin', 'nm-run.mjs'), 'utf8'));
  } catch { return false; }
}

export function deskPaths({ dataRoot, beat }) {
  const name = beat ?? 'main';
  const desk = beat ? path.join(dataRoot, 'desks', 'beats', beat) : path.join(dataRoot, 'desks', 'main');
  return { name, desk, lockFile: path.join(dataRoot, 'state', 'locks', `${name}.lock`), stageHome: path.join(dataRoot, 'stage-home') };
}

// ---------------------------------------------------------------------------------------------------------------
// Secrets: read only from root-only files that the owner placed. Values are never printed.

function checkPrivate(file, st, what, strict) {
  if (!strict) return;
  if ((st.mode & 0o077) !== 0) throw new Error(`${what} ${file} can be read by other users; run: chmod ${st.isDirectory() ? '700' : '400'} ${file}`);
  if (typeof process.getuid === 'function' && st.uid !== process.getuid()) throw new Error(`${what} ${file} must belong to root`);
}

export function secretsDirOk(dir, strict) {
  let st;
  try { st = fs.lstatSync(dir); } catch { throw new Error(`the secrets folder ${dir} is missing (see SERVER-RUNNER.md, "What you do")`); }
  if (!st.isDirectory()) throw new Error(`the secrets folder ${dir} is not a folder`);
  checkPrivate(dir, st, 'the secrets folder', strict);
}

export function readSecret(dir, name, strict) {
  const file = path.join(dir, name);
  let st;
  try { st = fs.lstatSync(file); } catch { return null; }
  if (!st.isFile()) throw new Error(`${name} in the secrets folder is not a plain file`);
  checkPrivate(file, st, 'the secret file', strict);
  if (st.size > 4096) throw new Error(`${name} in the secrets folder is too large to be a key`);
  return fs.readFileSync(file, 'utf8').trim();
}

export function readToken(dir, role, strict) {
  const v = readSecret(dir, `${role}.token`, strict);
  if (v === null) throw new Error(`the ${role} key is not installed (${path.join(dir, `${role}.token`)}); see SERVER-RUNNER.md`);
  if (!TOKEN_FORMAT.test(v)) throw new Error(`the ${role} key file does not hold a newsroom key (${role}.token)`);
  return v;
}

export function readClaudeCredential(dir, strict) {
  const present = Object.keys(CLAUDE_FILES).filter((f) => readSecret(dir, f, strict) !== null);
  if (present.length === 0) throw new Error('no Claude credential: put either anthropic_api_key or claude_oauth_token in the secrets folder (SERVER-RUNNER.md)');
  if (present.length > 1) throw new Error('both anthropic_api_key and claude_oauth_token are in the secrets folder: remove the one you do not want to use');
  const file = present[0];
  const value = readSecret(dir, file, strict);
  if (!CREDENTIAL_FORMAT.test(value)) throw new Error(`${file} does not hold a single-line credential`);
  return { file, env: CLAUDE_FILES[file], kind: CLAUDE_KIND[file], value };
}

export function redact(text, secrets) {
  let out = String(text ?? '');
  for (const s of secrets) if (s && s.length >= 8) out = out.split(s).join('[REDACTED]');
  return out;
}

// ---------------------------------------------------------------------------------------------------------------
// Child processes. Environments are built from nothing: the runner's own environment is never passed on.

const PASS_THROUGH = ['PATH', 'LANG', 'LC_ALL', 'TZ', 'SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'TMPDIR'];
export function baseEnv(env = process.env) {
  const out = {};
  for (const k of PASS_THROUGH) if (env[k] !== undefined) out[k] = env[k];
  if (!out.PATH) out.PATH = '/usr/local/bin:/usr/bin:/bin';
  return out;
}

// On Linux every child leads its own process group, so stopping it also stops what it started (claude -p starts hook
// processes of its own). Returns 'stopped' (signal sent, or nothing left to signal) or 'denied' (EPERM: this process
// may not signal it, for example when the container lacks the KILL capability; review of 2026-12-12).
const GROUPS = process.platform !== 'win32';
export function signalChild(child, signal) {
  if (!child) return 'stopped';
  if (GROUPS && Number.isInteger(child.pid)) {
    try { process.kill(-child.pid, signal); return 'stopped'; } catch (e) {
      if (e.code === 'ESRCH') return 'stopped';
      if (e.code === 'EPERM') return 'denied';
    }
  }
  if (child.exitCode !== null && child.exitCode !== undefined) return 'stopped';
  try {
    if (Number.isInteger(child.pid)) { process.kill(child.pid, signal); return 'stopped'; }
    child.kill(signal); return 'stopped';
  } catch (e) { return e.code === 'ESRCH' ? 'stopped' : 'denied'; }
}

// Runs one child process. It ends at timeoutMs, or when `signal` (an AbortSignal) fires: SIGTERM, then SIGKILL after
// killGraceMs. The promise resolves only when the child has really ended ('close'), never merely because a stop was
// asked for. If the child cannot be signalled at all, the result says so (stillRunning: true) so the caller can stop
// the run instead of carrying on beside a process that is still working.
export function runProcess(cmd, args, { env, cwd, uid, gid, timeoutMs, track, signal, killGraceMs = 10000 } = {}) {
  return new Promise((resolve) => {
    let child;
    const opts = { env, cwd, stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true, detached: GROUPS };
    if (uid !== undefined && uid !== null) { opts.uid = uid; opts.gid = gid; }
    try { child = spawn(cmd, args, opts); } catch (e) { resolve({ code: 1, out: `could not start: ${e.message}` }); return; }
    const chunks = []; let size = 0; let truncated = false; let stopped = null; let done = false; let spawned = false;
    const take = (b) => { if (size < MAX_OUT) { chunks.push(b); size += b.length; } else truncated = true; };
    child.stdout.on('data', take); child.stderr.on('data', take);
    child.on('spawn', () => { spawned = true; });
    track?.(child);
    let killer = null; let timer = null;
    const finish = (code, extra = '', stillRunning = false) => {
      if (done) return; done = true;
      if (timer) clearTimeout(timer); if (killer) clearTimeout(killer); signal?.removeEventListener('abort', onAbort); track?.(null);
      let out = Buffer.concat(chunks).toString('utf8') + extra;
      if (truncated) out += '\n[output cut off by the runner]';
      if (stillRunning) { resolve({ code, out, stillRunning: true }); return; }
      if (stopped === 'timeout') out += `\n[stopped by the runner after ${Math.round(timeoutMs / 60000)} minutes]`;
      if (stopped === 'abort') out += '\n[stopped by the runner: the run is ending]';
      resolve({ code: stopped === 'timeout' ? 124 : code, out });
    };
    const denied = (sig) => finish(125, `\n[the runner could not stop it with ${sig}: no permission to signal it (EPERM); it may still be running]`, true);
    const stop = (why) => {
      if (done || stopped) return;
      stopped = why;
      if (signalChild(child, 'SIGTERM') === 'denied') { denied('SIGTERM'); return; }
      killer = setTimeout(() => { if (signalChild(child, 'SIGKILL') === 'denied') denied('SIGKILL'); }, killGraceMs);
    };
    function onAbort() { stop('abort'); }
    if (timeoutMs) timer = setTimeout(() => stop('timeout'), timeoutMs);
    if (signal?.aborted) stop('abort'); else signal?.addEventListener('abort', onAbort, { once: true });
    // After a successful start, 'error' can only mean a failed signal; the child is still running, so wait for 'close'.
    child.on('error', (e) => { if (!spawned) finish(1, `could not start: ${e.message}`); });
    child.on('close', (code, sig) => finish(code ?? (sig ? 128 : 1)));
  });
}

// ---------------------------------------------------------------------------------------------------------------
// One run of one desk.

export async function runDesk(input = {}) {
  const o = { ...DEFAULTS, ...input };
  const now = o.now ?? (() => new Date());
  const exec = o.exec ?? runProcess;
  const err = o.stderr ?? ((t) => process.stderr.write(t + '\n'));
  const strict = o.strictPermissions ?? process.platform !== 'win32';
  const beat = o.beat ?? null;

  // Checked before anything is created or written: a bad request starts nothing and touches no folder.
  if (beat !== null && !BEATS.includes(beat)) { err(`Unknown beat. Allowed beats: ${BEATS.join(', ')}. Nothing was started.`); return { exit: 2 }; }
  const date = o.date ?? localDate(now(), o.timeZone);
  if (!DATE.test(date)) { err('The date must be YYYY-MM-DD. Nothing was started.'); return { exit: 2 }; }
  if (beat !== null && !beatsSupported(o.plugin)) {
    err('This plugin version has no beat desks yet (branch feature/newsroom-beats is not merged). Nothing was started.');
    return { exit: 2 };
  }
  let ids;
  try { ids = o.ids !== undefined ? o.ids : parseIds(o.env ?? process.env); } catch (e) { err(`${e.message}. Nothing was started.`); return { exit: 2 }; }
  if (o.requireIdentity ?? true) {
    if (isRoot() && !ids) { err('Running as root without separate runner and stage users would give the AI stages root. Nothing was started.'); return { exit: 2 }; }
    if (ids && !isRoot()) { err('Separate users are configured but this runner is not root, so it cannot switch to them. Nothing was started.'); return { exit: 2 }; }
  }

  const { name: deskName, desk, lockFile, stageHome } = deskPaths({ dataRoot: o.dataRoot, beat });
  if (ids) {
    // The orchestrator joins the desk group so it can create the stage folders that the runner and stage users share.
    try { process.setgroups([ids.gid]); } catch (e) { err(`could not join the desk group: ${e.message}. Nothing was started.`); return { exit: 2 }; }
  }
  process.umask(0o002);
  fs.mkdirSync(desk, { recursive: true });
  // The desk belongs to the desk group even if its parent folder lost its setgid bit: the owner may give its own folder
  // to a group it has joined (no CHOWN capability needed), and only then does chmod keep the setgid bit.
  if (ids) { try { fs.chownSync(desk, -1, ids.gid); } catch { /* not the owner (created by the image) */ } }
  // setgid (new files keep the desk group) + sticky (only a file's owner may delete or rename it, so a stage cannot
  // swap the runner's log or NEWSROOM.md for its own copy).
  try { fs.chmodSync(desk, 0o3775); } catch { /* not the owner (tests, or created by the image) */ }

  if (!deskLock.acquire(lockFile)) {
    err(`Desk ${deskName} already has a runner working (process ${deskLock.holder(lockFile)}). Nothing was started.`);
    return { exit: 3 };
  }

  const runDir = path.join(desk, 'run', date);
  const logFile = path.join(desk, 'newsroom-runs.log');
  const runnerJs = path.join(o.plugin, 'bin', 'nm-run.mjs');
  const settings = path.join(o.plugin, 'runner', 'run-settings.json');
  const secrets = new Set();
  const problems = [];
  const finish = o.finish === true;
  const label = finish ? `${beat ? `beat ${beat} ` : ''}finish-only ` : beat ? `beat ${beat} ` : '';
  const node = o.nodeCmd ?? process.execPath;
  const claude = o.claudeCmd ?? ['claude'];
  const base = baseEnv(o.env ?? process.env);
  // Every runner step gets the beat, so nm-run.mjs holds a beat run to its share of the day (beatShare()), as
  // newsroom.ps1 -Beat does on the PC.
  const beatArgs = beat ? ['--beat', beat] : [];
  // One stop for the whole run: the container shutting down, or the 23-hour time limit. It ends the step that is going
  // (runProcess stops it and waits until it has really ended) and no new step starts, except withdraw and the report.
  const stopRun = new AbortController();
  let stopReason = null;
  let unstoppable = null;
  let summary = null;
  let credentialKind = null;
  let keyExpires = null;
  const endRun = (why) => { if (!stopReason) stopReason = why; stopRun.abort(); };
  const onAbort = () => endRun('the container is shutting down');
  o.signal?.addEventListener('abort', onAbort, { once: true });
  if (o.signal?.aborted) onAbort();
  const checkGoing = () => { if (stopReason) throw new Error(stopReason); };
  // A child that could not be stopped may still be working (writing the run folder, or publishing). Nothing else is
  // started beside it, not even withdraw, and the owner is told.
  const checkStopped = (what, r) => {
    if (!r?.stillRunning) return;
    unstoppable = what;
    problem(`${what} could not be stopped (no permission to signal it) and may still be running: restart the newsroom-runner container`);
    throw new Error(`${what} could not be stopped`);
  };

  rotateLog(logFile);
  const log = (text) => {
    try { fs.appendFileSync(logFile, `${localStamp(now(), o.timeZone)} ${redact(text, secrets)}\n`, { mode: 0o644 }); } catch (e) { err(`log write failed: ${e.message}`); }
  };
  const problem = (text) => { const t = oneLine(text); if (!problems.includes(t)) problems.push(t); };
  const status = writeStatus.bind(null, o.statusDir, deskName);
  const startedAt = now();
  status({ desk: deskName, beat, date, result: 'running', finish_only: finish, started_at: startedAt.toISOString(), started_epoch: Math.floor(startedAt / 1000), problems: [], runner: VERSION });

  const asRunner = ids ? { uid: ids.runnerUid, gid: ids.gid } : {};
  const asStage = ids ? { uid: ids.stageUid, gid: ids.gid } : {};
  const sleep = (ms) => new Promise((resolve) => {
    const t = setTimeout(done, ms);
    function done() { clearTimeout(t); stopRun.signal.removeEventListener('abort', done); resolve(); }
    stopRun.signal.addEventListener('abort', done, { once: true });
  });

  // Runs one step of the fixed runner program with only the keys that step needs (newsroom.ps1 Invoke-Runner). A step
  // that fails is logged loudly (review R2-51); the run goes on, because later steps (withdraw, report) must still run.
  async function runner(step, roles, { final = false, quiet = false } = {}) {
    if (!final) checkGoing();
    let code = 1; let out = ''; let r = null;
    const env = { ...base, NM_API_BASE: o.apiBase };
    try {
      for (const role of roles) { const t = readToken(o.secretsDir, role, strict); secrets.add(t); env[TOKEN_ENV[role]] = t; }
      r = await exec(node, [runnerJs, step, '--desk', desk, '--date', date, ...beatArgs],
        { env, cwd: desk, ...asRunner, timeoutMs: final ? o.finalStepTimeoutMs : o.runnerTimeoutMs, signal: final ? undefined : stopRun.signal, kind: 'runner', step, roles });
      ({ code, out } = r);
    } catch (e) {
      out = `could not start: ${e.message}`; code = 1;
    } finally {
      for (const role of Object.keys(TOKEN_ENV)) delete env[TOKEN_ENV[role]];
    }
    log(`runner ${step} (exit ${code})\n${out}`);
    if (code !== 0 && code !== 10 && !quiet) {
      log(`!!!! RUNNER STEP FAILED: ${step} (exit ${code}). See the lines above; the rest of the run continues.`);
      problem(`RUNNER STEP FAILED: ${step} (exit ${code})${/could not start: (.*)/.exec(out)?.[1] ? ': ' + /could not start: (.*)/.exec(out)[1] : ''}`);
    }
    checkStopped(`runner step ${step}`, r);
    return { code, out };
  }

  // Lists from the runner (no keys at all): ids to verify, or "<story id> <check folder>" pairs.
  async function list(step) {
    checkGoing();
    const r = await exec(node, [runnerJs, step, '--desk', desk, '--date', date, ...beatArgs],
      { env: { ...base, NM_API_BASE: o.apiBase }, cwd: desk, ...asRunner, timeoutMs: o.finalStepTimeoutMs, signal: stopRun.signal, kind: 'runner', step, roles: [] });
    const { code, out } = r;
    log(`runner ${step} (exit ${code})\n${out}`);
    checkStopped(`runner step ${step}`, r);
    if (code !== 0) { log(`!!!! RUNNER STEP FAILED: ${step} (exit ${code})`); problem(`RUNNER STEP FAILED: ${step} (exit ${code})`); return []; }
    return out.split(/\r?\n/).map((l) => l.trim()).filter((l) => LIST_LINE.test(l));
  }

  // Runs one AI stage: no keys in the environment, no shell, writes only into run/<date>/<writeFolder>. With readRoots,
  // the stage may read only those files, the plugin and its own write folder (not the whole desk).
  async function stage(command, writeFolder, args = date, readRoots = []) {
    checkGoing();
    const credential = readClaudeCredential(o.secretsDir, strict);
    secrets.add(credential.value);
    credentialKind = credential.kind;
    const writeRoot = path.join(runDir, writeFolder);
    fs.mkdirSync(writeRoot, { recursive: true });
    const env = {
      ...base,
      HOME: stageHome,
      NM_DESK: desk,
      NM_PLUGIN_ROOT: o.plugin,
      NM_WRITE_ROOT: writeRoot,
      [credential.env]: credential.value,
      DISABLE_AUTOUPDATER: '1',
      DISABLE_TELEMETRY: '1',
      DISABLE_ERROR_REPORTING: '1',
    };
    if (readRoots.length > 0) env.NM_READ_ROOTS = readRoots.join(';');
    const prompt = `/naija-mirror-newsroom:${command} ${args}`;
    const argv = [...claude.slice(1), '-p', prompt, '--output-format', 'json', '--plugin-dir', o.plugin, '--settings', settings,
      '--setting-sources', 'project', '--strict-mcp-config', '--permission-mode', 'dontAsk'];
    const r = await exec(claude[0], argv, { env, cwd: desk, ...asStage, timeoutMs: o.stageTimeoutMs, signal: stopRun.signal, kind: 'stage', step: command });
    const { code, out } = r;
    log(`stage ${command} ${args} (exit ${code})\n${stageText(out)}`);
    checkStopped(`AI stage ${command}`, r);
    // Only the CLI's own output is examined, never the model's text (review R2-24).
    if (testSignInProblem(out, code)) {
      log('!!!! SIGN-IN PROBLEM: the server\'s Claude credential was refused or has expired. Renew it (SERVER-RUNNER.md, "Renewing the Claude credential").');
      problem(`Claude sign-in refused (${credential.kind}): renew the Claude credential on the server`);
      throw new Error('Claude sign-in problem');
    }
    if (testCreditProblem(out, code)) {
      log('!!!! CLAUDE USAGE OR CREDIT PROBLEM: the Claude credential works but its credit, spend limit or usage limit is used up.');
      problem(`Claude usage or credit used up (${credential.kind})`);
      throw new Error('Claude usage or credit problem');
    }
    // Any other failure (time limit, out of memory, a crash of the CLI) is an alert too, so a newsroom that quietly
    // produces nothing every day is noticed (review of 2026-12-12). The run goes on, as on the PC.
    if (code !== 0 && !stopReason) {
      const why = code === 124 ? ', stopped at its time limit' : code === 137 ? ', killed (out of memory?)' : '';
      log(`!!!! AI STAGE FAILED: ${command} (exit ${code}${why}). See the lines above; the rest of the run continues.`);
      problem(`AI STAGE FAILED: ${command} (exit ${code}${why})`);
    }
    return code;
  }

  // A process of the given user that ignores SIGTERM, ended by the runner within seconds: proof that the runner can
  // stop its children (needs the container's KILL capability). It ends by itself after 30 s in any case.
  async function stopCheck(who, as) {
    const r = await exec(node, ['-e', "process.on('SIGTERM',()=>{});setTimeout(()=>process.exit(0),30000);setInterval(()=>{},1000)"],
      { env: baseEnv(o.env ?? process.env), cwd: '/', ...as, timeoutMs: 1500, killGraceMs: 1500, kind: 'probe', step: `stop-${who}` });
    if (r.stillRunning || r.code !== 124) throw new Error(`stop self-check failed: the runner cannot stop a process of the ${who} user (exit ${r.code}; is the container's KILL capability missing?)`);
  }

  // Proof, before every run, that neither child user can read the key folder or any key file, and that the runner can
  // stop both users' processes.
  async function isolationCheck() {
    if (!ids) return;
    const targets = [o.secretsDir, ...fs.readdirSync(o.secretsDir).map((f) => path.join(o.secretsDir, f))];
    const probe = "const fs=require('fs');for(const p of process.argv.slice(1)){try{fs.statSync(p).isDirectory()?fs.readdirSync(p):fs.readFileSync(p);process.exit(3)}catch(e){if(e.code!=='EACCES')process.exit(4)}}process.exit(0)";
    for (const [who, as] of [['runner', asRunner], ['stage', asStage]]) {
      const r = await exec(node, ['-e', probe, ...targets], { env: baseEnv(o.env ?? process.env), cwd: '/', ...as, timeoutMs: 60000, kind: 'probe', step: who });
      if (r.code !== 0) throw new Error(`key isolation self-check failed: the ${who} user can reach the secrets folder (exit ${r.code})`);
      await stopCheck(who, as);
    }
  }

  // Claude Code keeps a record of every session in the stage user's home. Records older than 30 days are deleted (as
  // the stage user, the only one who can), so the data volume does not fill up.
  async function pruneStageHome() {
    if (!ids) return;
    const code = "const fs=require('fs'),p=require('path');const cut=Date.now()-30*864e5;const walk=(d)=>{let es;try{es=fs.readdirSync(d,{withFileTypes:true})}catch{return}for(const e of es){const f=p.join(d,e.name);if(e.isDirectory())walk(f);else{try{if(fs.statSync(f).mtimeMs<cut)fs.unlinkSync(f)}catch{}}}};walk(p.join(process.argv[1],'.claude','projects'))";
    await exec(node, ['-e', code, stageHome], { env: baseEnv(o.env ?? process.env), cwd: '/', ...asStage, timeoutMs: 120000, kind: 'probe', step: 'prune' });
  }

  // Preflight, tried again after a short outage (the site restarting for a release). A refused key is not retried.
  async function preflight() {
    const waits = o.preflightRetryMs ?? [];
    for (let attempt = 0; ; attempt++) {
      const last = attempt >= waits.length;
      const pre = await runner('preflight', ['research'], { quiet: !last });
      if (pre.code === 0 || pre.code === 10 || last || KEY_REFUSED.test(pre.out) || stopReason) {
        if (attempt > 0 && (pre.code === 0 || pre.code === 10)) log(`preflight worked on attempt ${attempt + 1}`);
        return pre;
      }
      log(`preflight failed (exit ${pre.code}); trying again in ${Math.round(waits[attempt] / 60000)} minutes (attempt ${attempt + 2} of ${waits.length + 1})`);
      await sleep(waits[attempt]);
      checkGoing();
    }
  }

  log(`==== newsroom v2 ${label}run for ${date} started (server runner, ${VERSION})`);
  const runStart = now();
  const runLimit = finish || !o.maxRunMs ? null : setTimeout(() => {
    log(`!!!! TIME LIMIT: the run has taken ${Math.round(o.maxRunMs / 3600000)} hours; the step going now is stopped, then unpublished stories are taken back and the log is written.`);
    problem(`run stopped at its ${Math.round(o.maxRunMs / 3600000)}-hour time limit`);
    endRun(`the run reached its ${Math.round(o.maxRunMs / 3600000)}-hour time limit`);
  }, o.maxRunMs);
  let exit = 0;
  let result = finish ? 'finish-only' : 'ok';
  let room = null;
  try {
    secretsDirOk(o.secretsDir, strict);
    await isolationCheck();
    if (finish) {
      // Only the end of a run that was interrupted (container stopped or killed before it ended): the finally block
      // takes back its unpublished packages and writes the owner's log, as newsroom.ps1 -Finish on the PC.
      log(`finish only: taking back the unpublished packages of the ${beat ? `beat ${beat} ` : ''}run of ${date} and writing the owner's log`);
      problem(`the run of ${date} was interrupted before it ended; its unpublished stories were taken back (see the run log)`);
    } else {
      await pruneStageHome();
      // The owner's standing instructions, fresh for every run (as beat desks do on the PC).
      const newsroomMd = path.join(o.configDir, 'NEWSROOM.md');
      if (fs.existsSync(newsroomMd)) {
        const target = path.join(desk, 'NEWSROOM.md');
        try { fs.unlinkSync(target); } catch { /* none yet */ }
        fs.copyFileSync(newsroomMd, target);
        log(`${beat ? `beat desk ${beat}` : 'main desk'} (folder ${desk}): NEWSROOM.md copied from ${newsroomMd}`);
      } else if (fs.existsSync(path.join(desk, 'NEWSROOM.md'))) {
        log(`NEWSROOM.md not found in ${o.configDir}: the desk's own copy is used`);
      } else {
        throw new Error(`NEWSROOM.md is missing (put it in ${o.configDir}; see SERVER-RUNNER.md)`);
      }

      const pre = await preflight();
      keyExpires = keyExpiry(runDir);
      room = deskRoom(runDir);
      if (keyExpires && (new Date(keyExpires) - now()) / 86400000 < KEY_WARNING_DAYS) {
        log(`!!!! NEWSROOM KEYS EXPIRE SOON: ${keyExpires.slice(0, 10)}. Renew them (SERVER-RUNNER.md, "Renewing the newsroom keys").`);
        problem(`newsroom keys expire on ${keyExpires.slice(0, 10)}: renew them`);
      }
      if (pre.code === 10) {
        log('desk is switched off or paused: nothing to do');
        const paused = /desk paused(?:: (.*))?/.exec(pre.out);
        result = paused ? 'desk-paused' : 'desk-off';
        if (paused) problem(`desk paused${paused[1] ? ': ' + paused[1] : ''}`);
      } else {
        if (pre.code !== 0) throw new Error(`preflight failed${KEY_REFUSED.test(pre.out) ? ' (a newsroom key has expired or was revoked)' : ''}`);

        await stage('research', 'work', beat ? `${date} beat=${beat}` : date);
        // Movements desk: a separate stage, only when the saved status says the owner's switch is on. A beat desk never
        // runs it: the main desk owns the movements desk.
        if (beat) log('beat desk: movements stage skipped (the main desk runs it)');
        else if ((await list('movements-desk')).length > 0) await stage('movements', 'work');
        else log('movements desk is off: movements stage skipped');
        await runner('prepare', ['research']);
        await stage('revise', 'work'); // one revision round for packages the server's check refused
        await runner('prepare', ['research']);
        await runner('submit', ['research']);
        // Independent verification: a separate Claude process for each package, one at a time.
        const submitted = path.join(runDir, 'submitted');
        for (const id of await list('to-verify')) {
          await stage('verify', path.join('verify', id), `${date} ${id}`, [path.join(submitted, `pkg-${id}.json`), path.join(submitted, `img-${id}.json`)]);
        }
        await runner('publish', ['verify', 'publish']);
        // Post-verify revision round, at most once per story per run (see newsroom.ps1).
        const elapsed = (now() - runStart) / 3600000;
        if (elapsed >= ROUND_LATEST_HOUR) log(`post-verify revision round skipped: the run has already taken ${elapsed.toFixed(1)} hours`);
        else await runner('post-verify-prepare', ['research']);
        if (elapsed < ROUND_LATEST_HOUR && (await list('post-verify-pending')).length > 0) {
          await stage('revise', 'work', `${date} post-verify`);
          await runner('prepare-revised', ['research']);
          await runner('submit-revised', ['research']);
          for (const id of await list('to-verify-revised')) {
            await stage('verify', path.join('verify-r2', id), `${date} ${id} verify-r2`, [path.join(submitted, `pkg-${id}.json`), path.join(submitted, `img-${id}.json`)]);
          }
          await runner('publish', ['verify', 'publish']);
        }
        // Corrections cover all the desk's stories of the last 7 days: the main desk's work, so a beat desk skips them.
        if (beat) {
          log('beat desk: corrections stages skipped (the main desk runs them)');
        } else {
          await stage('corrections', 'corrections');
          // Independent check of each proposed correction (its own Claude process) before the runner files it.
          for (const pair of await list('corrections-to-check')) {
            const [storyId, folder] = pair.split(' ');
            if (!folder) continue;
            await stage('check-correction', path.join('corrections-check', folder), `${date} ${storyId} ${folder}`,
              [path.join(runDir, 'runner', 'corrections', `corr-${storyId}.json`), path.join(runDir, 'runner', 'recent-ai-stories.json')]);
          }
          await runner('corrections', ['publish']);
        }
      }
    }
  } catch (e) {
    log(`!!!! run failed: ${e.message}`);
    problem(`run failed: ${e.message}`);
    exit = 1;
    result = 'failed';
  } finally {
    if (runLimit) clearTimeout(runLimit);
    if (unstoppable) {
      // Withdraw and report would run beside a step that may still be changing the run's state: not started.
      log(`!!!! ${unstoppable} could not be stopped: withdraw and report are NOT run beside it. Restart the newsroom-runner container; the next start takes back this run's unpublished stories.`);
    } else {
      // Take back every package of this run that was not published, so it does not block tomorrow's research as an
      // open duplicate. Then write the owner's log. Both run even while the container is shutting down.
      if (fs.existsSync(path.join(runDir, 'runner', 'state.json'))) await runner('withdraw', ['research'], { final: true });
      const rep = await runner('report', [], { final: true });
      summary = /(\d+ published, \d+ not published)/.exec(rep.out)?.[1] ?? null;
    }
    // A run that went through every step but produced no story at all, although the desk had room today, is worth an
    // alert: day after day of nothing would otherwise go unnoticed (review of 2026-12-12).
    if (!finish && result === 'ok' && summary === '0 published, 0 not published' && room !== 0 && !stopReason) {
      log('!!!! NO STORIES: the run went through every step but produced no story at all. See the stage lines above.');
      problem('the run produced no stories at all (0 published, 0 not published) although the desk had room today');
    }
    log(`==== newsroom v2 ${label}run for ${date} ended (exit ${exit})`);
    const endedAt = now();
    if (exit === 0 && problems.length > 0 && result === 'ok') result = 'ok-with-problems';
    status({
      desk: deskName, beat, date, result, exit, problems, summary, runner: VERSION, finish_only: finish,
      started_at: startedAt.toISOString(), started_epoch: Math.floor(startedAt / 1000),
      ended_at: endedAt.toISOString(), ended_epoch: Math.floor(endedAt / 1000),
      claude_credential: credentialKind, newsroom_keys_expire: keyExpires,
    });
    o.signal?.removeEventListener('abort', onAbort);
    deskLock.release(lockFile);
  }
  return { exit, problems, result, summary };
}

// The research key's expiry, from the status the preflight step saved (GET /status: token.expires_at). All three keys
// are made together, so one date stands for all of them.
export function keyExpiry(runDir) {
  try {
    const s = JSON.parse(fs.readFileSync(path.join(runDir, 'runner', 'status.json'), 'utf8'));
    const v = s?.token?.expires_at;
    return typeof v === 'string' && !Number.isNaN(Date.parse(v)) ? v : null;
  } catch { return null; }
}

// Stories the desk may still publish today, from the same saved status (desk.remaining_today); null when unknown.
export function deskRoom(runDir) {
  try {
    const v = JSON.parse(fs.readFileSync(path.join(runDir, 'runner', 'status.json'), 'utf8'))?.desk?.remaining_today;
    return Number.isInteger(v) ? v : null;
  } catch { return null; }
}

export function rotateLog(file) {
  try {
    if (fs.statSync(file).size < LOG_ROTATE_BYTES) return;
  } catch { return; }
  for (let i = LOG_KEEP - 1; i >= 1; i--) { try { fs.renameSync(`${file}.${i}`, `${file}.${i + 1}`); } catch { /* gap */ } }
  try { fs.renameSync(file, `${file}.1`); } catch { /* ignore */ }
}

// The desk's status file for the server's health watch (deploy/newsroom-runner/newsroom-runner-checks). Written
// atomically; never holds a secret.
export function writeStatus(statusDir, deskName, data) {
  if (!statusDir) return;
  try {
    fs.mkdirSync(statusDir, { recursive: true });
    const file = path.join(statusDir, `desk-${deskName}.json`);
    const tmp = `${file}.${process.pid}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify({ ...data, problems: (data.problems ?? []).map((p) => oneLine(p)) }, null, 2) + '\n', { mode: 0o644 });
    fs.renameSync(tmp, file);
  } catch { /* the run log still has everything */ }
}

// ---------------------------------------------------------------------------------------------------------------
// Self-test for the owner and for the container's first start: what is installed, never what a key says.

export async function selfCheck(input = {}) {
  const o = { ...DEFAULTS, ...input };
  const exec = o.exec ?? runProcess;
  const strict = o.strictPermissions ?? process.platform !== 'win32';
  const out = o.stdout ?? ((t) => process.stdout.write(t + '\n'));
  let ok = true;
  const line = (good, text) => { out(`${good ? 'ok  ' : 'FAIL'} ${text}`); if (!good) ok = false; };
  let ids = null;
  try { ids = o.ids !== undefined ? o.ids : parseIds(o.env ?? process.env); line(true, ids ? `users: runner ${ids.runnerUid}, stage ${ids.stageUid}, group ${ids.gid}` : 'users: no separate users (development only)'); } catch (e) { line(false, e.message); }
  if (isRoot() && !ids) line(false, 'running as root without separate users');
  line(fs.existsSync(path.join(o.plugin, 'bin', 'nm-run.mjs')) && fs.existsSync(path.join(o.plugin, 'hooks', 'guard.mjs')), `plugin at ${o.plugin}`);
  line(true, `beat desks ${beatsSupported(o.plugin) ? 'available' : 'not in this plugin version yet'}`);
  const claude = o.claudeCmd ?? ['claude'];
  const v = await exec(claude[0], [...claude.slice(1), '--version'], { env: { ...baseEnv(o.env ?? process.env), HOME: path.join(o.dataRoot, 'stage-home'), DISABLE_AUTOUPDATER: '1' }, cwd: o.dataRoot, ...(ids ? { uid: ids.stageUid, gid: ids.gid } : {}), timeoutMs: 60000 });
  line(v.code === 0, `Claude Code: ${oneLine(v.out, 80)}`);
  try {
    secretsDirOk(o.secretsDir, strict);
    line(true, `secrets folder ${o.secretsDir} is private`);
    for (const r of Object.keys(TOKEN_ENV)) {
      try { const t = readToken(o.secretsDir, r, strict); line(true, `${r} key present (${t.length} characters)`); } catch (e) { line(false, e.message); }
    }
    try { const c = readClaudeCredential(o.secretsDir, strict); line(true, `Claude credential: ${c.file} (${c.kind}, ${c.value.length} characters)`); } catch (e) { line(false, e.message); }
    if (ids) {
      const targets = [o.secretsDir, ...fs.readdirSync(o.secretsDir).map((f) => path.join(o.secretsDir, f))];
      const probe = "const fs=require('fs');for(const p of process.argv.slice(1)){try{fs.statSync(p).isDirectory()?fs.readdirSync(p):fs.readFileSync(p);process.exit(3)}catch(e){if(e.code!=='EACCES')process.exit(4)}}process.exit(0)";
      for (const [who, uid] of [['runner', ids.runnerUid], ['stage', ids.stageUid]]) {
        const r = await exec(o.nodeCmd ?? process.execPath, ['-e', probe, ...targets], { env: baseEnv(o.env ?? process.env), cwd: '/', uid, gid: ids.gid, timeoutMs: 60000 });
        line(r.code === 0, `the ${who} user cannot read the secrets folder or any key file`);
        // The runner must be able to stop that user's processes at a time limit (needs the KILL capability).
        const k = await exec(o.nodeCmd ?? process.execPath, ['-e', "process.on('SIGTERM',()=>{});setTimeout(()=>process.exit(0),30000);setInterval(()=>{},1000)"],
          { env: baseEnv(o.env ?? process.env), cwd: '/', uid, gid: ids.gid, timeoutMs: 1500, killGraceMs: 1500 });
        line(k.code === 124 && !k.stillRunning, `the runner can stop a process of the ${who} user${k.stillRunning ? ' (it cannot: is the KILL capability missing?)' : ''}`);
      }
    }
  } catch (e) { line(false, e.message); }
  line(fs.existsSync(path.join(o.configDir, 'NEWSROOM.md')), `NEWSROOM.md in ${o.configDir}`);
  if (o.online) {
    try {
      const token = readToken(o.secretsDir, 'research', strict);
      const code = `import(${JSON.stringify(new URL('../../bin/nm-api.mjs', import.meta.url).href)}).then(async(m)=>{const r=await m.call({role:'research',method:'GET',path:'/status'});const d=r.body&&r.body.desk||{};console.log('site answered '+r.status+'; desk '+(d.enabled?'on':'off')+(d.paused?' (paused)':'')+'; keys expire '+((r.body&&r.body.token&&r.body.token.expires_at)||'never'));process.exit(r.ok?0:1)})`;
      const r = await exec(o.nodeCmd ?? process.execPath, ['--input-type=module', '-e', code], { env: { ...baseEnv(o.env ?? process.env), NM_API_BASE: o.apiBase, NM_TOKEN_RESEARCH: token }, cwd: '/', ...(ids ? { uid: ids.runnerUid, gid: ids.gid } : {}), timeoutMs: 120000 });
      line(r.code === 0, `newsroom API: ${oneLine(redact(r.out, [token]), 160)}`);
    } catch (e) { line(false, `newsroom API: ${e.message}`); }
    try {
      const c = readClaudeCredential(o.secretsDir, strict);
      const r = await exec(claude[0], [...claude.slice(1), '-p', 'Reply with the single word OK.', '--output-format', 'json', '--plugin-dir', o.plugin,
        '--settings', path.join(o.plugin, 'runner', 'run-settings.json'), '--setting-sources', 'project', '--strict-mcp-config', '--permission-mode', 'dontAsk', '--max-turns', '1'],
      { env: { ...baseEnv(o.env ?? process.env), HOME: path.join(o.dataRoot, 'stage-home'), [c.env]: c.value, DISABLE_AUTOUPDATER: '1' }, cwd: o.dataRoot, ...(ids ? { uid: ids.stageUid, gid: ids.gid } : {}), timeoutMs: 300000 });
      const bad = testSignInProblem(r.out, r.code) ? ' (sign-in refused)' : testCreditProblem(r.out, r.code) ? ' (credit or usage used up)' : '';
      line(r.code === 0 && !bad, `Claude answered (exit ${r.code})${bad}`);
    } catch (e) { line(false, `Claude: ${e.message}`); }
  }
  return ok ? 0 : 1;
}

// ---------------------------------------------------------------------------------------------------------------
// Command line

export function parseArgs(argv, env = process.env) {
  const o = {};
  const flags = new Set(['--check', '--online', '--help', '--finish']);
  for (let i = 0; i < argv.length; i++) {
    const a = argv[i];
    if (flags.has(a)) { o[a.slice(2)] = true; continue; }
    const m = /^--(beat|date|data-root|plugin|api-base|secrets|config|status)$/.exec(a);
    if (!m || i + 1 >= argv.length) return { bad: a };
    o[m[1]] = argv[++i];
  }
  return {
    check: !!o.check, online: !!o.online, help: !!o.help, finish: !!o.finish,
    beat: o.beat ?? null,
    date: o.date,
    dataRoot: o['data-root'] ?? env.NM_DATA_ROOT ?? DEFAULTS.dataRoot,
    plugin: path.resolve(o.plugin ?? env.NM_PLUGIN ?? DEFAULTS.plugin),
    apiBase: o['api-base'] ?? env.NM_API_BASE ?? DEFAULTS.apiBase,
    secretsDir: o.secrets ?? env.NM_SECRETS_DIR ?? DEFAULTS.secretsDir,
    configDir: o.config ?? env.NM_CONFIG_DIR ?? DEFAULTS.configDir,
    statusDir: o.status ?? env.NM_STATUS_DIR ?? DEFAULTS.statusDir,
    timeZone: env.NM_TIMEZONE ?? DEFAULTS.timeZone,
  };
}

async function main() {
  const a = parseArgs(process.argv.slice(2));
  if (a.bad || a.help) {
    process.stderr.write('usage: newsroom-run [--beat <beat>] [--date YYYY-MM-DD] [--finish]\n       newsroom-run --check [--online]\n'
      + `beats: ${BEATS.join(', ')}\n`);
    return a.help ? 0 : 2;
  }
  if (a.check) return selfCheck(a);
  const controller = new AbortController();
  for (const sig of ['SIGTERM', 'SIGINT']) process.on(sig, () => controller.abort());
  const r = await runDesk({ ...a, signal: controller.signal });
  return r.exit;
}

if (process.argv[1] && /newsroom-run\.mjs$/.test(process.argv[1])) {
  main().then((code) => process.exit(code), (e) => { process.stderr.write(`server runner error: ${oneLine(e?.message, 500)}\n`); process.exit(1); });
}
