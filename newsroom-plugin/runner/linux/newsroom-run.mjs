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
// Claude: ONLY the owner's own Claude subscription (owner decision of 2026-12-12: "make use of my already Anthropic
// subscription ... don't put extra bill on me while am using Anthropic Max subscription"). The owner makes the token
// himself with `claude setup-token` and places it in the root-only secrets folder (claude_oauth_token). There is no API
// key path: if ANTHROPIC_API_KEY or ANTHROPIC_AUTH_TOKEN (or a cloud provider switch) is in the environment, or an API
// key file is in the secrets folder, nothing starts, because `claude -p` would prefer the key and bill per token.
//
// Who holds what (stronger than on the PC, where everything runs as one Windows user):
//  * The three newsroom keys and the Claude subscription token are files the OWNER placed in a root-only folder
//    (/run/newsroom-secrets in the container, /root/newsroom-runner/secrets on the server). This program reads them
//    and refuses files that others could read.
//  * The fixed runner program (bin/nm-run.mjs) runs as its own user (nmrunner) and gets ONLY the keys its step needs,
//    as environment variables of that one process. It cannot read the key files and never gets the Claude token.
//  * The AI stages (claude -p) run as a third user (nmstage) with a cleaned environment: no newsroom key at all, only
//    the folders of their stage and the Claude subscription token (which the CLI needs to work, as on the PC). The
//    operating system stops them reading the key files or the runner's environment, even if the guard
//    (hooks/guard.mjs) failed. They run with run-settings.json, the plugin's guard hook and no shell, exactly as on
//    the PC. Never --bare: bare mode ignores the subscription token and skips the plugin hooks (the guard).
//  * Folders (security review of 2026-12-12): the desk folder belongs to root and nobody else may write it (the run
//    log and NEWSROOM.md live there); desk/run and desk/NEWSROOM-LOG.md belong to the runner user and only it may
//    write them (umask 022: 0755 folders, 0644 files). The stage user may write ONLY its own run/<date>/<writeFolder>,
//    which the runner user creates and opens to the work group (0770) just before the stage, and takes back right after
//    it (stage-folder.mjs seal: every file becomes the runner user's own copy, the folder is closed to 0755), so no
//    later stage can change an earlier stage's output (all stages run as the same user). Root never creates or writes a
//    file in a folder that another user can write, never follows a symbolic link there (lstat checks, O_NOFOLLOW), and
//    refuses to run when the layout is not as expected. Before a stage folder is taken back every process of the
//    stage user is stopped (a survivor stops the run), and the AI stages of all desks take turns (one lock), so no
//    stage process is alive while a folder is taken back (stopUserProcesses, withStageLock).
//  * Before every run the users are checked: if a stage user could read the key folder, or write the desk, the runner's
//    folders or the log, the run does not start.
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
import { testSignInProblem, testCreditProblem, testPlanLimit, stageText } from './stage-output.mjs';
import * as deskLock from './desk-lock.mjs';
import { openStageFolder, sealStageFolder } from './stage-folder.mjs';
import { loadProviderConfig, validateProviderConfig } from '../providers/config.mjs';
import { makeProvider } from '../providers/index.mjs';
import { readUsage, noteLimit, USAGE_METER_ENV } from './usage-reader.mjs';
import { usageFromOutput, emptyUsage, addUsage, readDay, recordDay, capReached, remaining, hasCaps } from '../providers/usage.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
export const VERSION = 'server-runner 1';
// The beat desks of branch feature/newsroom-beats (beat-lock.ps1), same names, same order.
export const BEATS = ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo', 'oceania', 'science', 'accountability'];
// The post-verify round starts only while this much of the run's time is left (as newsroom.ps1).
export const ROUND_LATEST_HOUR = 18;
export const TOKEN_ENV = { research: 'NM_TOKEN_RESEARCH', verify: 'NM_TOKEN_VERIFY', publish: 'NM_TOKEN_PUBLISH' };
// The only Claude credential: the owner's subscription token from `claude setup-token`, in this file of the secrets
// folder, handed to the AI stages (and nothing else) as CLAUDE_CODE_OAUTH_TOKEN.
export const CLAUDE_TOKEN_FILE = 'claude_oauth_token';
export const CLAUDE_TOKEN_ENV = 'CLAUDE_CODE_OAUTH_TOKEN';
// In the runner's own environment these would make Claude Code bill per use (an API key wins over the subscription
// token in `claude -p`) or send the bill to a cloud provider: the runner refuses to start when one is present.
export const PAID_ENV = ['ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'CLAUDE_CODE_USE_BEDROCK', 'CLAUDE_CODE_USE_VERTEX', 'CLAUDE_CODE_USE_FOUNDRY'];
// The token belongs in its root-only file, never in the container's environment (visible to docker inspect and to
// every process the scheduler starts).
export const TOKEN_NOT_IN_ENV = [CLAUDE_TOKEN_ENV];
// A file in the secrets folder that looks like an API key (placed by mistake) also stops the runner: by its name, or
// because it holds an Anthropic API key (sk-ant-api...), whatever its name. Copies of the owner's own token file
// (claude_oauth_token.bak, .claude_oauth_token.swp ...) are not API key files: that name is taken out before the name
// test (it contains "auth_token"), and their content is still checked.
const PAID_FILE = /api[_-]?key|auth[_-]?token/i;
const API_KEY_VALUE = /sk-ant-api/i;
const PAID_CONTENT_MAX = 64 * 1024;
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
const myUid = () => (typeof process.getuid === 'function' ? process.getuid() : null);
const NOFOLLOW = fs.constants.O_NOFOLLOW ?? 0;
const NONBLOCK = fs.constants.O_NONBLOCK ?? 0;

// The two users and their one shared group (the work group). Node starts a child as another user with only that one
// group (libuv drops supplementary groups), so both users have it as their main group, and the folders keep them apart
// by owner: the runner's files are 0644/0755 (the group may only read), the stage's write folder is 0770.
export function parseIds(env = process.env) {
  const n = (v) => (v !== undefined && v !== '' && /^\d{1,7}$/.test(String(v)) ? Number(v) : null);
  const runnerUid = n(env.NM_RUNNER_UID); const stageUid = n(env.NM_STAGE_UID); const gid = n(env.NM_WORK_GID);
  if (runnerUid === null && stageUid === null && gid === null) return null;
  if (runnerUid === null || stageUid === null || gid === null || runnerUid === 0 || stageUid === 0 || gid === 0 || runnerUid === stageUid) {
    throw new Error('NM_RUNNER_UID, NM_STAGE_UID and NM_WORK_GID must all be set, non-zero, and the two users different');
  }
  return { runnerUid, stageUid, gid };
}

// ---------------------------------------------------------------------------------------------------------------
// Claude: the owner's subscription only. Checked before anything starts.

// Reasons the runner must not start because Claude could be billed per use (or the token is in the environment).
// Never prints a value, only names.
export function paidAccessProblems(env = process.env, secretsDir = null) {
  const out = [];
  for (const k of PAID_ENV) {
    if (env[k] !== undefined) out.push(`${k} is set in the runner's environment. Claude Code would use it instead of the owner's subscription and bill per use. Remove it from the container's environment; only the owner's subscription token (${CLAUDE_TOKEN_FILE}) is allowed`);
  }
  for (const k of TOKEN_NOT_IN_ENV) {
    if (env[k] !== undefined) out.push(`${k} is set in the runner's environment. The token belongs only in the root-only file ${CLAUDE_TOKEN_FILE} of the secrets folder (OWNER-STEPS.md); remove the variable`);
  }
  if (secretsDir) {
    let names = [];
    try { names = fs.readdirSync(secretsDir); } catch { /* a missing folder is reported by secretsDirOk */ }
    for (const f of names) {
      if (PAID_FILE.test(f.split(CLAUDE_TOKEN_FILE).join(''))) {
        out.push(`${f} in the secrets folder looks like an API key file. Remove it: this runner uses only the owner's subscription token (${CLAUDE_TOKEN_FILE})`);
      } else if (holdsApiKey(path.join(secretsDir, f))) {
        out.push(`${f} in the secrets folder holds an Anthropic API key (sk-ant-api...), which would be billed per use. Remove it: this runner uses only the owner's subscription token (${CLAUDE_TOKEN_FILE})`);
      }
    }
  }
  return out;
}

// True when a plain file (never a link) holds an Anthropic API key. Only the first 64 KB are read; the value is never
// returned or printed.
function holdsApiKey(file) {
  let fd;
  try {
    if (!fs.lstatSync(file).isFile()) return false;
    fd = fs.openSync(file, fs.constants.O_RDONLY | NOFOLLOW | NONBLOCK);
    if (!fs.fstatSync(fd).isFile()) return false;
    const buf = Buffer.alloc(PAID_CONTENT_MAX);
    const n = fs.readSync(fd, buf, 0, PAID_CONTENT_MAX, 0);
    return API_KEY_VALUE.test(buf.subarray(0, n).toString('latin1'));
  } catch { return false; } finally { if (fd !== undefined) fs.closeSync(fd); }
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

// The newsroom keys installed in the secrets folder (whichever exist), so a provider key file holding one is refused.
export function newsroomKeys(dir, strict) {
  return ['research', 'verify', 'publish'].map((role) => readSecret(dir, `${role}.token`, strict)).filter(Boolean);
}

export function readToken(dir, role, strict) {
  const v = readSecret(dir, `${role}.token`, strict);
  if (v === null) throw new Error(`the ${role} key is not installed (${path.join(dir, `${role}.token`)}); see SERVER-RUNNER.md`);
  if (!TOKEN_FORMAT.test(v)) throw new Error(`the ${role} key file does not hold a newsroom key (${role}.token)`);
  return v;
}

// The owner's Claude subscription token. Refused when missing, readable by anyone but root (strict), not a plain file,
// or not a subscription token (an API key in this file is refused by name, because it would bill per use).
export function readClaudeToken(dir, strict) {
  const file = path.join(dir, CLAUDE_TOKEN_FILE);
  const value = readSecret(dir, CLAUDE_TOKEN_FILE, strict);
  if (value === null) {
    throw new Error(`the Claude subscription token is not installed (${file}). The owner makes it on his PC with "claude setup-token" and places it himself (deploy/newsroom-runner/OWNER-STEPS.md)`);
  }
  if (/^sk-ant-api/i.test(value)) {
    throw new Error(`${CLAUDE_TOKEN_FILE} holds an Anthropic API key, which would be billed per use. Only the subscription token from "claude setup-token" is accepted`);
  }
  if (!/^sk-ant-oat/.test(value) || !CREDENTIAL_FORMAT.test(value)) {
    throw new Error(`${CLAUDE_TOKEN_FILE} does not hold a Claude subscription token (one line that starts with sk-ant-oat, as "claude setup-token" prints it)`);
  }
  return { file: CLAUDE_TOKEN_FILE, env: CLAUDE_TOKEN_ENV, kind: 'subscription-token', value };
}

// ---------------------------------------------------------------------------------------------------------------
// Folders (security review of 2026-12-12, findings 1 and 2). Root never follows a symbolic link and never writes in a
// folder another user can write. Every check uses lstat (a link is reported, never followed).

// One path: what it must be (dir or file), who must own it, and that only its owner may write it. strict = the
// owner and mode checks (Linux); a symbolic link is refused everywhere. Returns a problem text or null.
export function pathProblem(p, { type = 'dir', uid = null, optional = false, ownerOnly = true, strict = true, lstat = fs.lstatSync } = {}) {
  let st;
  try { st = lstat(p); } catch (e) {
    if (e.code === 'ENOENT') return optional ? null : `${p} is missing`;
    return `${p} cannot be checked (${e.code})`;
  }
  if (st.isSymbolicLink()) return `${p} is a symbolic link`;
  if (type === 'dir' && !st.isDirectory()) return `${p} is not a folder`;
  if (type === 'file' && !st.isFile()) return `${p} is not a plain file`;
  if (!strict) return null;
  if (uid !== null && st.uid !== uid) return `${p} belongs to user ${st.uid}, not ${uid}`;
  if (ownerOnly && (st.mode & 0o022) !== 0) return `${p} can be written by other users (mode ${(st.mode & 0o7777).toString(8)})`;
  return null;
}

// Who owns what. In the container: root (this process) owns the data root, desks/, desks/beats and the desk; the runner
// user owns desk/run and desk/NEWSROOM-LOG.md. Without separate users (development, tests) this user owns everything.
export function owners(ids, me = myUid()) {
  return { root: me, runner: ids ? ids.runnerUid : me, stage: ids ? ids.stageUid : me };
}

// The desk's folders and files, outermost first, with who must own them.
export function deskLayout({ dataRoot, beat = null, ids = null, me = myUid() }) {
  const own = owners(ids, me);
  const { desk } = deskPaths({ dataRoot, beat });
  const desks = path.join(dataRoot, 'desks');
  return [
    { p: dataRoot, type: 'dir', uid: own.root, create: true },
    { p: desks, type: 'dir', uid: own.root, create: true },
    ...(beat ? [{ p: path.join(desks, 'beats'), type: 'dir', uid: own.root, create: true }] : []),
    { p: desk, type: 'dir', uid: own.root, create: true },
    // The runner user's: root cannot hand a folder to another user (no CHOWN in the container), so the image makes
    // them; without separate users this process makes them.
    { p: path.join(desk, 'run'), type: 'dir', uid: own.runner, create: !ids },
    { p: path.join(desk, 'NEWSROOM-LOG.md'), type: 'file', uid: own.runner, optional: !ids },
    // Root's own files in the desk: never links.
    { p: path.join(desk, 'newsroom-runs.log'), type: 'file', uid: own.root, optional: true },
    { p: path.join(desk, 'NEWSROOM.md'), type: 'file', uid: own.root, optional: true },
  ];
}

// Problems with the desk's layout. Also refuses a .claude folder in the desk: project settings there (for example an
// apiKeyHelper) could change how Claude signs in, and nothing in the runner ever makes one.
export function deskLayoutProblems({ dataRoot, beat = null, ids = null, strict = true, me = myUid(), lstat = fs.lstatSync }) {
  const out = [];
  const { desk } = deskPaths({ dataRoot, beat });
  for (const item of deskLayout({ dataRoot, beat, ids, me })) {
    const why = pathProblem(item.p, { ...item, strict, lstat });
    if (why) { out.push(why); if (item.type === 'dir') break; } // nothing below a bad folder is checked
  }
  if (out.length === 0) {
    try { lstat(path.join(desk, '.claude')); out.push(`${path.join(desk, '.claude')} exists: Claude project settings in the desk are not allowed`); } catch { /* none: good */ }
  }
  return out;
}

// Makes what is missing of the desk's layout, never through a link: each folder is checked with lstat before the next
// one is made inside it, and mkdir itself never follows a link. In the container only root's own folders can be made;
// the runner user's (desk/run, desk/NEWSROOM-LOG.md) come from the image, and a desk without them is refused.
export function ensureDeskLayout({ dataRoot, beat = null, ids = null, strict = true, me = myUid() }) {
  for (const item of deskLayout({ dataRoot, beat, ids, me })) {
    if (item.type !== 'dir' || !item.create) continue;
    let exists = true;
    try { fs.lstatSync(item.p); } catch (e) { if (e.code === 'ENOENT') exists = false; else throw e; }
    if (!exists) fs.mkdirSync(item.p, { mode: 0o755 });
    const why = pathProblem(item.p, { ...item, strict });
    if (why) return [why];
  }
  return deskLayoutProblems({ dataRoot, beat, ids, strict, me });
}

// The runner's state that later runner steps trust (runner/, submitted/, checks/ of the run folder): no link, nothing
// of the stage user, nothing the work group or others may write. runner/earlier and runner/superseded only keep old
// stage files aside and are never read back as state, so they are not checked.
const RUNNER_STATE = ['runner', 'submitted', 'checks'];
const NOT_STATE = new Set(['earlier', 'superseded']);
// Everything below `root` must be the runner's alone: no link, nothing of the stage user, nothing the work group or
// others may write. `skip(dir, name, depth)` leaves an entry out.
function treeProblems(root, { ids = null, strict = true, lstat = fs.lstatSync, readdir = fs.readdirSync, skip = () => false, out = [] } = {}) {
  let seen = 0;
  const walk = (p, depth) => {
    if (out.length >= 5 || seen++ > 20000) return;
    let st;
    try { st = lstat(p); } catch { return; }
    if (st.isSymbolicLink()) { out.push(`${p} is a symbolic link`); return; }
    if (strict && ids && st.uid === ids.stageUid) out.push(`${p} belongs to the AI stage user`);
    else if (strict && (st.mode & 0o022) !== 0) out.push(`${p} can be written by the work group or others (mode ${(st.mode & 0o7777).toString(8)})`);
    if (!st.isDirectory() || depth > 12) return;
    let names = [];
    try { names = readdir(p); } catch (e) { out.push(`${p} cannot be listed (${e.code})`); return; }
    for (const n of names) if (!skip(p, n, depth)) walk(path.join(p, n), depth + 1);
  };
  walk(root, 1);
  return out;
}

export function runnerStateProblems(runDir, { ids = null, strict = true, lstat = fs.lstatSync, readdir = fs.readdirSync } = {}) {
  const out = [];
  const skip = (p, n, depth) => depth === 1 && path.basename(p) === 'runner' && NOT_STATE.has(n);
  for (const d of RUNNER_STATE) treeProblems(path.join(runDir, d), { ids, strict, lstat, readdir, skip, out });
  return out;
}

// A stage's write folder after it was taken back (stage-folder.mjs seal): checked by root the same way, so a seal that
// did not work stops the run before any runner step reads the stage's output.
export function sealedFolderProblems(dir, { ids = null, strict = true, lstat = fs.lstatSync, readdir = fs.readdirSync } = {}) {
  return treeProblems(dir, { ids, strict, lstat, readdir });
}

// Appends to a log file of root's own, never through a link (O_NOFOLLOW; lstat as well where O_NOFOLLOW is missing).
export function appendNoFollow(file, text) {
  try { if (fs.lstatSync(file).isSymbolicLink()) throw new Error(`${file} is a symbolic link`); } catch (e) { if (e.code !== 'ENOENT') throw e; }
  const fd = fs.openSync(file, fs.constants.O_WRONLY | fs.constants.O_APPEND | fs.constants.O_CREAT | NOFOLLOW, 0o644);
  try {
    if (!fs.fstatSync(fd).isFile()) throw new Error(`${file} is not a plain file`);
    fs.writeSync(fd, text);
  } finally { fs.closeSync(fd); }
}

// Puts a copy of src at dir/name: written to a new temporary file (O_EXCL, O_NOFOLLOW) in dir, then renamed over the
// target. rename replaces a link instead of writing through it.
export function installCopy(src, dir, name) {
  const data = fs.readFileSync(src);
  const tmp = path.join(dir, `.${name}.${process.pid}.tmp`);
  try { fs.unlinkSync(tmp); } catch { /* none */ }
  const fd = fs.openSync(tmp, fs.constants.O_WRONLY | fs.constants.O_CREAT | fs.constants.O_EXCL | NOFOLLOW, 0o644);
  try { fs.writeSync(fd, data); } finally { fs.closeSync(fd); }
  fs.renameSync(tmp, path.join(dir, name));
}

// Run as the runner user (it owns desk/run and everything the runner made below it): opens the stage's write folder
// before the stage and takes it back after it (stage-folder.mjs).
export const STAGE_FOLDER = path.join(HERE, 'stage-folder.mjs');

// Run as the stage user before every run: it must not be able to write the desk, the runner's folder, the run log, the
// owner's instructions or the runner's daily log. Exit 3 = it could. Files are opened without creating or truncating.
export const WRITE_PROBE = "const fs=require('fs'),p=require('path');for(const t of process.argv.slice(1)){let st;try{st=fs.lstatSync(t)}catch{continue}"
  + "try{if(st.isDirectory()){const f=p.join(t,'.nm-write-probe-'+process.pid);fs.writeFileSync(f,'',{flag:'wx'});try{fs.unlinkSync(f)}catch{}}else{fs.closeSync(fs.openSync(t,'r+'))}process.exit(3)}"
  + "catch(e){if(e.code!=='EACCES'&&e.code!=='EPERM'&&e.code!=='EROFS')process.exit(4)}}process.exit(0)";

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
// umask: the child's file mode mask (the runner's steps 022, the stage 007). A child inherits it when it is started, so
// it is set just around the (synchronous) start and put back at once.
export function runProcess(cmd, args, { env, cwd, uid, gid, timeoutMs, track, signal, killGraceMs = 10000, umask } = {}) {
  return new Promise((resolve) => {
    let child;
    const opts = { env, cwd, stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true, detached: GROUPS };
    if (uid !== undefined && uid !== null) { opts.uid = uid; opts.gid = gid; }
    const before = umask !== undefined ? process.umask(umask) : null;
    try { child = spawn(cmd, args, opts); } catch (e) { resolve({ code: 1, out: `could not start: ${e.message}` }); return; } finally { if (before !== null) process.umask(before); }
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

// Run as each child user: it must not be able to read the secrets folder or any key file. Exit 3 = it could.
export const KEY_PROBE = "const fs=require('fs');for(const p of process.argv.slice(1)){try{fs.statSync(p).isDirectory()?fs.readdirSync(p):fs.readFileSync(p);process.exit(3)}catch(e){if(e.code!=='EACCES')process.exit(4)}}process.exit(0)";

// Run as the stage user: deletes its own Claude Code session records older than 30 days (never through a link).
export const PRUNE_CODE = "const fs=require('fs'),p=require('path');const cut=Date.now()-30*864e5;const walk=(d)=>{let es;try{es=fs.readdirSync(d,{withFileTypes:true})}catch{return}for(const e of es){const f=p.join(d,e.name);if(e.isDirectory())walk(f);else if(e.isFile()){try{if(fs.lstatSync(f).mtimeMs<cut)fs.unlinkSync(f)}catch{}}}};walk(p.join(process.argv[1],'.claude','projects'))";

// What the stage user must never be able to write.
export function stageMustNotWrite(desk, runDir = null) {
  return [desk, path.join(desk, 'run'), path.join(desk, 'newsroom-runs.log'), path.join(desk, 'NEWSROOM.md'), path.join(desk, 'NEWSROOM-LOG.md'),
    ...(runDir ? [runDir, ...RUNNER_STATE.map((d) => path.join(runDir, d)), path.join(runDir, 'runner', 'state.json')] : [])];
}

// ---------------------------------------------------------------------------------------------------------------
// The AI stage user's processes (security review of 2026-12-12, TOCTOU finding in stage-folder.mjs seal). Before a
// stage's folder is taken back, no process of the stage user may be alive: one that escaped the stage's process group
// (or another desk's stage, which runs as the same user) could otherwise swap a checked folder for a link while the
// runner user copies and deletes in it. So (1) every process of the stage user is stopped and the seal is refused if
// any survives, and (2) the AI stages of all desks take turns: one lock (state/locks/stage-user.lock) is held from just
// before a stage's folder is opened until it has been taken back, and around every other process run as the stage
// user (the isolation probes, the session-record prune, the self-test). Separate stage users per desk were the other
// option; one lock needs no new users in the image and also keeps two desks from spending the plan's usage at once.

// Run as the stage user: sends the signal to every process of that user except itself. kill(-1) is a single call in
// the kernel, which a process cannot outrun by forking.
export const KILL_ALL_CODE = "try{process.kill(-1,process.argv[1])}catch(e){if(e.code!=='ESRCH')process.exit(4)}";

// The live processes that have `uid` as their real, effective, saved or file-system user (/proc/<pid>/status). A
// zombie that runs nothing (the container's init reaps it) is not counted. A process whose main thread has ended while
// its other threads run on (pthread_exit) also shows as a zombie, and its live threads have no /proc/<pid> of their own,
// so a zombie is counted when its status says it has more than one thread, or when any of its threads
// (/proc/<pid>/task/*) is not a zombie (verification of 2026-12-12). A process or thread whose status cannot be read
// for another reason than having ended is counted (unknown is not safe). null when the process list cannot be read.
export function processesOfUser(uid, { procRoot = '/proc', readdir = fs.readdirSync, readFile = fs.readFileSync } = {}) {
  let names;
  try { names = readdir(procRoot); } catch { return null; }
  const out = [];
  for (const n of names) {
    if (!/^\d+$/.test(String(n))) continue;
    let text;
    try { text = String(readFile(path.join(procRoot, String(n), 'status'), 'utf8')); } catch (e) {
      if (e.code !== 'ENOENT' && e.code !== 'ESRCH') out.push(Number(n));
      continue;
    }
    if (ended(text) && !liveThreads(text, path.join(procRoot, String(n), 'task'), { readdir, readFile })) continue;
    const u = /^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m.exec(text);
    if (!u || u.slice(1, 5).map(Number).includes(uid)) out.push(Number(n));
  }
  return out;
}

const ended = (status) => /^State:\s+[ZX]/m.test(status);

// For a zombie process: whether any of its threads still runs (see processesOfUser).
function liveThreads(status, taskDir, { readdir, readFile }) {
  if (Number(/^Threads:\s+(\d+)/m.exec(status)?.[1] ?? 1) > 1) return true;
  let tids;
  try { tids = readdir(taskDir); } catch (e) { return e.code !== 'ENOENT' && e.code !== 'ESRCH'; }
  for (const t of tids) {
    if (!/^\d+$/.test(String(t))) continue;
    try { if (!ended(String(readFile(path.join(taskDir, String(t), 'status'), 'utf8')))) return true; } catch (e) {
      if (e.code !== 'ENOENT' && e.code !== 'ESRCH') return true;
    }
  }
  return false;
}

// Root's own SIGKILL for one listed process, after checking once more that it is still that user's (a process id
// could have been reused meanwhile). Used when the stage user cannot start the kill-all itself (a full process table).
function rootKill(pid, uid) {
  try {
    const u = /^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m.exec(fs.readFileSync(`/proc/${pid}/status`, 'utf8'));
    if (u && u.slice(1, 5).map(Number).includes(uid)) process.kill(pid, 'SIGKILL');
  } catch { /* ended */ }
}

const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Stops every process of user `uid`: SIGTERM to all of them (kill(-1) as that user), a grace period, then SIGKILL (as
// that user, and by root for each one still listed), twice. Returns { found, left }: how many were alive at first and
// which are still alive at the end (left null: the process list could not be read, so nothing can be promised).
// When none is listed, one SIGKILL to all of them (kill(-1) as that user) is still sent: it is called only while no
// process of that user should run (the stage turn is held), and it also ends one the list could not see (verification
// of 2026-12-12: a zombie main thread with live threads was once missed). The list is then read again.
export async function stopUserProcesses({ uid, gid, exec = runProcess, node = process.execPath, env = baseEnv(), list = (u) => processesOfUser(u), kill = rootKill, pollMs = 200, termGraceMs = 3000, killWaitMs = 3000 } = {}) {
  const killAll = (sig) => exec(node, ['-e', KILL_ALL_CODE, sig], { env, cwd: '/', uid, gid, timeoutMs: 30000, kind: 'probe', step: 'kill-stage-user' });
  let first = list(uid);
  if (first === null) return { found: 0, left: null };
  if (first.length === 0) {
    await killAll('SIGKILL');
    first = list(uid);
    if (first === null) return { found: 0, left: null };
    if (first.length === 0) return { found: 0, left: [] };
  }
  let left = first;
  for (const [sig, waitMs] of [['SIGTERM', termGraceMs], ['SIGKILL', killWaitMs], ['SIGKILL', killWaitMs]]) {
    await killAll(sig);
    if (sig === 'SIGKILL') for (const pid of left) kill(pid, uid);
    const end = Date.now() + waitMs;
    for (;;) {
      left = list(uid);
      if (left === null) return { found: first.length, left: null };
      if (left.length === 0) return { found: first.length, left };
      if (Date.now() >= end) break;
      await pause(pollMs);
    }
  }
  return { found: first.length, left };
}

// The one lock for every process run as the stage user (see above). Waits for it (every pollMs, at most maxWaitMs);
// `check` is called after each wait and may throw to give up (the run is ending). Returns fn's result, or
// { locked: false, holder } when the lock was not had within maxWaitMs.
export const STAGE_LOCK = 'stage-user.lock';
export const stageLockFile = (dataRoot) => path.join(dataRoot, 'state', 'locks', STAGE_LOCK);
export async function withStageLock(dataRoot, fn, { pollMs = 5000, maxWaitMs = Infinity, onWait = () => {}, check = () => {}, wait = pause } = {}) {
  const file = stageLockFile(dataRoot);
  const start = Date.now();
  let told = false;
  while (!deskLock.acquire(file)) {
    if (Date.now() - start >= maxWaitMs) return { locked: false, holder: deskLock.holder(file) };
    if (!told) { onWait(deskLock.holder(file)); told = true; }
    await wait(pollMs);
    check();
  }
  try { return await fn(); } finally { deskLock.release(file); }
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
  const finish = o.finish === true;
  const refuse = (why) => { err(`${why}. Nothing was started.`); return { exit: 2, problems: [oneLine(why, 400)], result: 'not-started' }; };

  // The owner's subscription only: nothing starts if Claude could bill per use, or if the token is missing or could be
  // read by anyone but root. A finish-only run uses no Claude, so it needs no token (a token that is there must still
  // be root-only), but it is refused with a paid variable too.
  const paid = paidAccessProblems(o.env ?? process.env, o.secretsDir);
  if (paid.length > 0) { paid.slice(1).forEach((p) => err(p)); return refuse(paid[0]); }
  // Which AI provider the stages use (docs/newsroom/AI-PROVIDERS.md). No providers.json: claude-code, exactly as before.
  const prov = o.providerConfig !== undefined ? { ...validateProviderConfig(o.providerConfig), source: 'given' } : loadProviderConfig(o.configDir);
  if (prov.errors.length > 0) return refuse(`The AI provider settings (${prov.source}) are not usable: ${prov.errors.join('; ')}`);
  const cfg = prov.config;
  if (cfg.provider === 'codex-cli' && ids) return refuse('Provider codex-cli uses the owner\'s own Codex sign-in and runs only on his PC, not in the server box');
  const provider = makeProvider(cfg, { plugin: o.plugin, settings: path.join(o.plugin, 'runner', 'run-settings.json'), claudeCmd: o.claudeCmd ?? ['claude'], nodeCmd: o.nodeCmd ?? process.execPath });
  const read = { claudeToken: () => readClaudeToken(o.secretsDir, strict), secret: (n) => readSecret(o.secretsDir, n, strict), newsroomKeys: () => newsroomKeys(o.secretsDir, strict) };
  let token = null;
  let otherCredential = null;
  try {
    secretsDirOk(o.secretsDir, strict);
    if (provider.usesClaude) {
      if (!finish || readSecret(o.secretsDir, CLAUDE_TOKEN_FILE, strict) !== null) token = readClaudeToken(o.secretsDir, strict);
    } else if (!finish) {
      otherCredential = provider.credential(read, o.env ?? process.env);
    }
  } catch (e) { return refuse(e.message); }
  // Caps (usage.mjs): checked before every AI stage, for this run and for the day (all desks). With claude-code and no
  // caps set, nothing is counted or written: the run is exactly as before.
  const tracking = !provider.usesClaude || hasCaps(cfg.caps);
  let runUsage = emptyUsage();
  let dayUsage = emptyUsage();

  // Root's own files are written with umask 022 (only their owner may write them), and so are the runner's (its steps
  // inherit this mask); a stage gets 007 for its own write folder.
  process.umask(0o022);
  const layout = ensureDeskLayout({ dataRoot: o.dataRoot, beat, ids, strict });
  if (layout.length > 0) {
    return refuse(`The ${deskName} desk's folders are not laid out safely: ${layout.join('; ')} (see SERVER-RUNNER.md, "Folders")`);
  }

  // A lock folder that cannot be made or used (for example state/ is a plain file) refuses the run with a plain
  // reason instead of an uncaught error (found while testing PR 77).
  let locked;
  try { locked = deskLock.acquire(lockFile); } catch (e) {
    return refuse(`The runner's lock folder ${path.dirname(lockFile)} could not be made or used (${e.code ?? e.message}); check that every folder on that path is a folder`);
  }
  if (!locked) {
    err(`Desk ${deskName} already has a runner working (process ${deskLock.holder(lockFile)}). Nothing was started.`);
    return { exit: 3 };
  }

  const runDir = path.join(desk, 'run', date);
  const logFile = path.join(desk, 'newsroom-runs.log');
  const runnerJs = path.join(o.plugin, 'bin', 'nm-run.mjs');
  const secrets = new Set([...(token ? [token.value] : []), ...(otherCredential?.secretValues ?? [])]);
  const problems = [];
  const label = finish ? `${beat ? `beat ${beat} ` : ''}finish-only ` : beat ? `beat ${beat} ` : '';
  const node = o.nodeCmd ?? process.execPath;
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
  let credentialKind = token ? token.kind : otherCredential ? otherCredential.kind : null;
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
    try { appendNoFollow(logFile, `${localStamp(now(), o.timeZone)} ${redact(text, secrets)}\n`); } catch (e) { err(`log write failed: ${e.message}`); }
  };
  const problem = (text) => { const t = oneLine(text); if (!problems.includes(t)) problems.push(t); };
  const status = writeStatus.bind(null, o.statusDir, deskName);
  const startedAt = now();
  status({ desk: deskName, beat, date, result: 'running', finish_only: finish, started_at: startedAt.toISOString(), started_epoch: Math.floor(startedAt / 1000), problems: [], runner: VERSION });

  // The runner's steps write with umask 022 (only the runner user may change what it wrote); a stage with 007 (its
  // files stay readable and movable by the runner user through the work group, and by nobody else).
  const asRunner = { ...(ids ? { uid: ids.runnerUid, gid: ids.gid } : {}), umask: 0o022 };
  const asStage = { ...(ids ? { uid: ids.stageUid, gid: ids.gid } : {}), umask: 0o007 };
  const sleep = (ms) => new Promise((resolve) => {
    const t = setTimeout(done, ms);
    function done() { clearTimeout(t); stopRun.signal.removeEventListener('abort', done); resolve(); }
    stopRun.signal.addEventListener('abort', done, { once: true });
  });

  // The stage user's lock (withStageLock above): waits while another desk's AI stage runs; gives up when the run ends.
  const stageTurn = (fn) => withStageLock(o.dataRoot, fn, {
    pollMs: o.stageLockPollMs ?? 5000,
    onWait: (pid) => log(`waiting for the AI stage user: another desk's AI stage is running (process ${pid}); the AI stages of all desks take turns`),
    check: checkGoing,
    wait: sleep,
  });

  // No process of the stage user may be alive when its folder is opened or taken back (stopUserProcesses above). Without
  // separate users there is no stage user to stop (kill(-1) would hit the runner itself), and the stage could change
  // the runner's files directly anyway: development only.
  async function stopStageUser(when) {
    if (!ids) return;
    if (process.platform !== 'linux' && !o.stageProcesses) return;
    const r = await stopUserProcesses({
      uid: ids.stageUid, gid: ids.gid, exec, node, env: baseEnv(o.env ?? process.env),
      list: o.stageProcesses ?? ((u) => processesOfUser(u)), kill: o.killProcess ?? rootKill,
      pollMs: o.stagePollMs ?? 200, termGraceMs: o.stageTermGraceMs ?? 3000, killWaitMs: o.stageKillWaitMs ?? 3000,
    });
    if (r.left === null) {
      problem(`the AI stage user's processes could not be listed ${when} (/proc): the run was stopped`);
      throw new Error(`the AI stage user's processes could not be listed ${when}`);
    }
    if (r.found > 0) log(`${r.found} process(es) of the AI stage user were still running ${when}; they were stopped`);
    if (r.left.length > 0) {
      log(`!!!! AI STAGE USER NOT STOPPED ${when}: ${r.left.length} process(es) still running (${r.left.slice(0, 10).join(', ')}). Its folder is not taken back.`);
      problem(`${r.left.length} process(es) of the AI stage user could not be stopped ${when}: the stage's folder was not taken back and the run was stopped; restart the newsroom-runner container`);
      throw new Error(`processes of the AI stage user still running ${when}`);
    }
  }

  // The runner's state must still be the runner's alone before a runner step trusts it (finding 1 of the review of
  // 2026-12-12). If not, the run stops, and withdraw and the report are not run on that state either (they act on the
  // site with the research key): the owner is told instead.
  function checkRunnerState(step) {
    const bad = runnerStateProblems(runDir, { ids, strict });
    if (bad.length === 0) return;
    log(`!!!! RUNNER STATE NOT SAFE before ${step}: ${bad.join('; ')}`);
    problem(`runner state could be changed by another user (${bad[0]}): the run was stopped`);
    throw new Error(`runner state not safe before ${step}`);
  }

  // The stage's write folder run/<date>/<writeFolder> (finding 2): every folder on the way must already be a real
  // folder of the runner user that the stage cannot write (checked by root with lstat, never followed); the runner user
  // makes what is missing and opens only the last folder to the work group. Root makes nothing there.
  const folderParts = (writeFolder) => {
    const parts = ['run', date, ...writeFolder.split(/[\\/]+/)];
    if (parts.some((x) => !x || x === '.' || x === '..')) throw new Error(`bad write folder ${writeFolder}`);
    return parts;
  };
  // The runner user's folder helper (stage-folder.mjs): as that user in the container, in this process otherwise.
  async function folderHelper(what, parts) {
    if (ids) {
      return exec(node, [STAGE_FOLDER, what, desk, ...parts], { env: baseEnv(o.env ?? process.env), cwd: '/', ...asRunner, timeoutMs: 600000, kind: 'probe', step: `${what}-folder` });
    }
    try {
      const r = what === 'open' ? openStageFolder(desk, parts) : sealStageFolder(desk, parts);
      return { code: 0, out: what === 'seal' ? JSON.stringify({ files: r.files, dropped: r.dropped.slice(0, 20) }) : '' };
    } catch (e) { return { code: e.exitCode ?? 4, out: oneLine(e.message, 300) }; }
  }
  async function writeFolderFor(writeFolder) {
    const parts = folderParts(writeFolder);
    const own = owners(ids);
    let p = desk;
    for (const x of parts.slice(0, -1)) {
      p = path.join(p, x);
      const why = pathProblem(p, { type: 'dir', uid: own.runner, optional: true, strict });
      if (why) throw new Error(`the stage's write folder cannot be made safely: ${why}`);
    }
    const writeRoot = path.join(desk, ...parts);
    const r = await folderHelper('open', parts);
    if (r.code !== 0) throw new Error(`the stage's write folder ${parts.slice(2).join('/')} could not be made safely (exit ${r.code}${r.out ? `: ${oneLine(r.out, 120)}` : ''})`);
    const why = pathProblem(writeRoot, { type: 'dir', uid: own.runner, ownerOnly: false, strict });
    if (why) throw new Error(`the stage's write folder is not safe: ${why}`);
    return writeRoot;
  }

  // Right after a stage ended (review of 2026-12-12): the runner user takes its write folder back (every file becomes
  // the runner user's own copy, the folder is closed to 0755), then root checks that the stage user owns nothing there
  // and nobody else can write it. All AI stages run as the same user, so without this a later stage (of this desk or
  // another) could still change this stage's output, for example an earlier verifier's verdict. A seal that did not
  // work stops the run.
  async function sealFolder(writeFolder) {
    const parts = folderParts(writeFolder);
    const writeRoot = path.join(desk, ...parts);
    const r = await folderHelper('seal', parts);
    if (r.code !== 0) {
      log(`!!!! STAGE FOLDER NOT TAKEN BACK: ${writeRoot} (exit ${r.code}) ${oneLine(r.out, 300)}`);
      problem(`the AI stage's folder ${parts.slice(2).join('/')} could not be taken back after the stage (exit ${r.code}): the run was stopped`);
      throw new Error(`stage folder ${parts.slice(2).join('/')} could not be taken back`);
    }
    const dropped = /"dropped":\[(.+?)\]/.exec(r.out)?.[1];
    if (dropped) log(`stage folder ${parts.slice(2).join('/')}: links or special files the stage made were removed: ${oneLine(dropped, 300)}`);
    const bad = sealedFolderProblems(writeRoot, { ids, strict });
    if (bad.length > 0) {
      log(`!!!! STAGE FOLDER NOT SAFE after it was taken back: ${bad.join('; ')}`);
      problem(`the AI stage's folder ${parts.slice(2).join('/')} is still open to the stage user (${bad[0]}): the run was stopped`);
      throw new Error(`stage folder ${parts.slice(2).join('/')} not safe after the stage`);
    }
  }

  // Runs one step of the fixed runner program with only the keys that step needs (newsroom.ps1 Invoke-Runner). A step
  // that fails is logged loudly (review R2-51); the run goes on, because later steps (withdraw, report) must still run.
  async function runner(step, roles, { final = false, quiet = false } = {}) {
    if (!final) checkGoing();
    checkRunnerState(step);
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
    checkRunnerState(step);
    const r = await exec(node, [runnerJs, step, '--desk', desk, '--date', date, ...beatArgs],
      { env: { ...base, NM_API_BASE: o.apiBase }, cwd: desk, ...asRunner, timeoutMs: o.finalStepTimeoutMs, signal: stopRun.signal, kind: 'runner', step, roles: [] });
    const { code, out } = r;
    log(`runner ${step} (exit ${code})\n${out}`);
    checkStopped(`runner step ${step}`, r);
    if (code !== 0) { log(`!!!! RUNNER STEP FAILED: ${step} (exit ${code})`); problem(`RUNNER STEP FAILED: ${step} (exit ${code})`); return []; }
    return out.split(/\r?\n/).map((l) => l.trim()).filter((l) => LIST_LINE.test(l));
  }

  // The caps of providers/usage.mjs, before an AI stage starts: the day's record is read again (another desk may have
  // used some), and a reached cap stops the run (withdraw and the report still run). Inside the stage turn, so no other
  // desk's stage adds to the record meanwhile.
  function checkCaps(command) {
    if (!tracking) return;
    const day = readDay(o.dataRoot, date);
    if (day.problem) { problem(day.problem); throw new Error(day.problem); }
    dayUsage = day.usage;
    const why = capReached(cfg.caps, runUsage, dayUsage);
    if (!why) return;
    log(`!!!! COST CAP: ${why}. The AI stage ${command} and every later AI stage of this run are not started.`);
    problem(`cost or token cap reached (${why}): the AI stage ${command} was not started`);
    throw new Error(`cap reached: ${why}`);
  }
  // What one stage used, added to the run and the day (providers/usage.mjs). A stage that reports nothing (it was
  // stopped, crashed or timed out) or says its counts are incomplete (a model request whose use is unknown) is charged
  // its whole share of the caps (budget, what was left when it started), or its own counts if they are higher, so a
  // killed or failed stage is never free (security review of 2026-12-14, review of PR 77).
  function countUsage(command, out, budget) {
    let u = usageFromOutput(out);
    let note = u.estimated ? ' (estimated: the model server gave no counts)' : '';
    if (!u.reported) {
      const partial = u.tokens > 0 || u.usd > 0;
      const tokens = Math.max(u.tokens, budget?.tokens ?? 0);
      u = { input: tokens, output: 0, tokens, usd: Math.max(u.usd, budget?.usd ?? 0), reported: false };
      note = partial ? ' (the stage\'s counts were incomplete, so its whole share of the caps was counted)' : ' (the stage reported no usage, so its whole share of the caps was counted)';
    }
    runUsage = addUsage(runUsage, u);
    try { dayUsage = recordDay(o.dataRoot, date, deskName, provider.name, u); } catch (e) { problem(`the day's usage record could not be written: ${e.message}`); throw e; }
    log(`usage of stage ${command}: ${u.tokens} tokens${u.usd ? `, $${u.usd.toFixed(4)}` : ''}${note}; run ${runUsage.tokens} tokens, day ${dayUsage.tokens} tokens (${provider.name})`);
  }

  // One AI stage, inside its turn (stage() below).
  async function stageInTurn(command, writeFolder, args, readRoots) {
    // Read again for every stage (the owner may have renewed it); still root-only and, for claude-code, still a
    // subscription token (providers/index.mjs).
    const credential = provider.credential(read, o.env ?? process.env);
    credential.secretValues.forEach((v) => secrets.add(v));
    credentialKind = credential.kind;
    const writeRoot = await writeFolderFor(writeFolder);
    const budget = remaining(cfg.caps, runUsage, dayUsage);
    const inv = provider.invocation({ command, args, budget });
    // Built from nothing: no newsroom key, no API key, nothing of the runner's own environment.
    const env = {
      ...base,
      HOME: stageHome,
      NM_DESK: desk,
      NM_PLUGIN_ROOT: o.plugin,
      NM_WRITE_ROOT: writeRoot,
      ...credential.env,
      DISABLE_AUTOUPDATER: '1',
      DISABLE_TELEMETRY: '1',
      DISABLE_ERROR_REPORTING: '1',
      ...inv.env,
    };
    if (readRoots.length > 0) env.NM_READ_ROOTS = readRoots.join(';');
    const stageStart = Date.now();
    const r = await exec(inv.cmd, inv.argv, { env, cwd: desk, ...asStage, timeoutMs: o.stageTimeoutMs, signal: stopRun.signal, kind: 'stage', step: command });
    const { code, out } = r;
    log(`stage ${command} ${args} (exit ${code})\n${stageText(out)}`);
    // The usage is counted after the folder is taken back (a failed usage write must not leave it open), and also
    // when the run was stopped meanwhile; the first failure is the one raised.
    let failure = null;
    try {
      checkStopped(`AI stage ${command}`, r);
      // Taken back before anything else, also after a failed stage: the stage has really ended (runProcess waited), and
      // now every other process of the stage user is stopped too (a seal with one still alive is refused).
      await stopStageUser(`after the AI stage ${command}`);
      await sealFolder(writeFolder);
    } catch (e) { failure = e; }
    if (tracking) { try { countUsage(command, out, budget); } catch (e) { failure ??= e; } }
    if (failure) throw failure;
    // Written down by the runner itself: the weekly allowance believes a limit message only when a step really ended on one.
    if (provider.usesClaude && testPlanLimit(out, code)) {
      try { noteLimit(o.dataRoot, stageStart); } catch (e) { log(`the limit could not be written down: ${oneLine(e.message)}`); }
    }
    // For the weekly allowance (allowance.mjs): how much of the plan is used now, while this run still has the stage
    // user's turn. Never a reason to stop a run.
    if (provider.usesClaude && (o.env ?? process.env)[USAGE_METER_ENV] === '1') {
      try { await readUsage({ dataRoot: o.dataRoot, ids, exec, node, env: baseEnv(o.env ?? process.env), signal: stopRun.signal }); } catch (e) { log(`the plan's usage could not be read after the stage: ${oneLine(e.message)}`); }
    }
    return { code, out };
  }

  // Runs one AI stage: no keys in the environment, no shell, writes only into run/<date>/<writeFolder>. With readRoots,
  // the stage may read only those files, the plugin and its own write folder (not the whole desk). The AI stages of all
  // desks take turns (stageTurn), from before the folder is opened until it has been taken back.
  async function stage(command, writeFolder, args = date, readRoots = []) {
    checkGoing();
    const { code, out } = await stageTurn(async () => {
      checkGoing();
      checkCaps(command);
      await stopStageUser(`before the AI stage ${command}`);
      return stageInTurn(command, writeFolder, args, readRoots);
    });
    // Only the CLI's own output is examined, never the model's text (review R2-24).
    if (testSignInProblem(out, code)) {
      if (provider.usesClaude) {
        log('!!!! SIGN-IN PROBLEM: the owner\'s Claude subscription token was refused or has expired. The owner renews it (deploy/newsroom-runner/OWNER-STEPS.md, "Renewing the token").');
        problem('Claude sign-in refused (subscription token): the owner renews the token on the server (OWNER-STEPS.md)');
        throw new Error('Claude sign-in problem');
      }
      log(`!!!! SIGN-IN PROBLEM: the AI provider ${provider.name} refused its key or sign-in (docs/newsroom/AI-PROVIDERS.md).`);
      problem(`AI provider ${provider.name}: sign-in or key refused`);
      throw new Error(`${provider.name} sign-in problem`);
    }
    if (testCreditProblem(out, code)) {
      if (provider.usesClaude) {
        log('!!!! CLAUDE USAGE LIMIT: the subscription token works but the plan\'s usage limit is reached (shared with the owner\'s own Claude use). The next run tries again.');
        problem('Claude subscription usage limit reached: the run stopped; the next run tries again');
        throw new Error('Claude usage limit reached');
      }
      log(`!!!! USAGE LIMIT: the AI provider ${provider.name} says its usage limit or quota is reached. The next run tries again.`);
      problem(`AI provider ${provider.name}: usage limit or quota reached; the run stopped`);
      throw new Error(`${provider.name} usage limit reached`);
    }
    if (provider.usesClaude && testPlanLimit(out, code)) {
      log('!!!! CLAUDE USAGE LIMIT: Claude cut this AI step off (the plan\'s weekly or session limit, shared with the owner\'s own Claude use). Stories already verified are still published.');
      problem('Claude subscription usage limit reached: AI steps were cut off; stories already verified are still published');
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

  // Proof, before every run, that neither child user can read the key folder or any key file, that the stage user
  // cannot write the desk, the runner's folders, the run log, NEWSROOM.md or the daily log, and that the runner can stop
  // both users' processes.
  async function isolationCheck() {
    if (!ids) return;
    const targets = [o.secretsDir, ...fs.readdirSync(o.secretsDir).map((f) => path.join(o.secretsDir, f))];
    for (const [who, as] of [['runner', asRunner], ['stage', asStage]]) {
      const r = await exec(node, ['-e', KEY_PROBE, ...targets], { env: baseEnv(o.env ?? process.env), cwd: '/', ...as, timeoutMs: 60000, kind: 'probe', step: who });
      if (r.code !== 0) throw new Error(`key isolation self-check failed: the ${who} user can reach the secrets folder (exit ${r.code})`);
      await stopCheck(who, as);
    }
    const w = await exec(node, ['-e', WRITE_PROBE, ...stageMustNotWrite(desk, runDir)], { env: baseEnv(o.env ?? process.env), cwd: '/', ...asStage, timeoutMs: 60000, kind: 'probe', step: 'stage-write' });
    if (w.code !== 0) throw new Error(`folder isolation self-check failed: the stage user can write the desk, the runner's folders or a log (exit ${w.code})`);
  }

  // Claude Code keeps a record of every session in the stage user's home. Records older than 30 days are deleted (as
  // the stage user, the only one who can), so the data volume does not fill up.
  async function pruneStageHome() {
    if (!ids) return;
    await exec(node, ['-e', PRUNE_CODE, stageHome], { env: baseEnv(o.env ?? process.env), cwd: '/', ...asStage, timeoutMs: 120000, kind: 'probe', step: 'prune' });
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
  if (!provider.usesClaude) log(`AI provider: ${provider.label} (providers.json); caps ${JSON.stringify(cfg.caps)}`);
  else if (tracking) log(`caps for the AI stages: ${JSON.stringify(cfg.caps)}`);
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
    // The probes run as the stage user too, so they take the stage user's turn (and stop nothing of another desk's).
    if (ids) await stageTurn(() => isolationCheck());
    if (finish) {
      // Only the end of a run that was interrupted (container stopped or killed before it ended): the finally block
      // takes back its unpublished packages and writes the owner's log, as newsroom.ps1 -Finish on the PC.
      log(`finish only: taking back the unpublished packages of the ${beat ? `beat ${beat} ` : ''}run of ${date} and writing the owner's log`);
      problem(`the run of ${date} was interrupted before it ended; its unpublished stories were taken back (see the run log)`);
    } else {
      if (ids) await stageTurn(() => pruneStageHome());
      // The owner's standing instructions, fresh for every run (as beat desks do on the PC).
      // Root's own copy in root's own desk folder, written to a new file and renamed into place (never through a link).
      const newsroomMd = path.join(o.configDir, 'NEWSROOM.md');
      if (fs.existsSync(newsroomMd)) {
        installCopy(newsroomMd, desk, 'NEWSROOM.md');
        log(`${beat ? `beat desk ${beat}` : 'main desk'} (folder ${desk}): NEWSROOM.md copied from ${newsroomMd}`);
      } else if (pathProblem(path.join(desk, 'NEWSROOM.md'), { type: 'file', strict: false }) === null) {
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
        // Search editor (owner, 2026-12-17): before the server's first check, the runner lists what would trouble
        // Google Search or Google News in each new package; the search-edit stage rewrites only those parts, once; the
        // runner then undoes any rewrite that breaks a rule (bin/nm-search.mjs). No keys in either runner step.
        if ((await list('search-flags')).length > 0) {
          await stage('search-edit', 'work');
          await runner('search-review', []);
        } else log('search editor: nothing to rewrite');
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
      // open duplicate. Then write the owner's log. Both run even while the container is shutting down, but never on
      // runner state another user could have changed (checkRunnerState in runner(); review of 2026-12-12): withdraw
      // would act on the site with the research key for whatever that state lists.
      try {
        if (isPlainFile(path.join(runDir, 'runner', 'state.json'))) await runner('withdraw', ['research'], { final: true });
        const rep = await runner('report', [], { final: true });
        summary = /(\d+ published, \d+ not published)/.exec(rep.out)?.[1] ?? null;
      } catch (e) {
        if (!/runner state not safe/.test(e.message)) throw e;
        log(`!!!! withdraw and report were NOT run: the runner state of ${date} could have been changed by another user. An engineer checks ${path.join(runDir, 'runner')} before anything is taken back (newsroom-run --finish).`);
        problem(`this run's unpublished stories were NOT taken back: the runner state could have been changed by another user; it must be checked first`);
        if (exit === 0) { exit = 1; result = 'failed'; }
      }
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
      ...(provider.usesClaude ? {} : { ai_provider: provider.name }),
      ...(tracking ? { usage: { run: runUsage, day: dayUsage } } : {}),
    });
    o.signal?.removeEventListener('abort', onAbort);
    deskLock.release(lockFile);
  }
  return { exit, problems, result, summary };
}

// Reads a small JSON file of the runner user's as root (review of 2026-12-12): never through a link (O_NOFOLLOW, and
// lstat first where that flag is missing), never blocking on a FIFO (O_NONBLOCK), only a plain file, at most `max`
// bytes. Anything else gives null.
export function readJsonNoFollow(file, max = 1024 * 1024) {
  let fd;
  try {
    if (!fs.lstatSync(file).isFile()) return null;
    fd = fs.openSync(file, fs.constants.O_RDONLY | NOFOLLOW | NONBLOCK);
    const st = fs.fstatSync(fd);
    if (!st.isFile() || st.size > max) return null;
    const buf = Buffer.alloc(st.size);
    const n = fs.readSync(fd, buf, 0, st.size, 0);
    return JSON.parse(buf.subarray(0, n).toString('utf8'));
  } catch { return null; } finally { if (fd !== undefined) fs.closeSync(fd); }
}

// A plain file (not a link, not a FIFO), checked with lstat.
export function isPlainFile(file) {
  try { return fs.lstatSync(file).isFile(); } catch { return false; }
}

// The status the preflight step saved (runner/status.json), read only when runner/ is a real folder, not a link.
function savedStatus(runDir) {
  const dir = path.join(runDir, 'runner');
  try { const st = fs.lstatSync(dir); if (st.isSymbolicLink() || !st.isDirectory()) return null; } catch { return null; }
  return readJsonNoFollow(path.join(dir, 'status.json'));
}

// The research key's expiry, from the status the preflight step saved (GET /status: token.expires_at). All three keys
// are made together, so one date stands for all of them.
export function keyExpiry(runDir) {
  const v = savedStatus(runDir)?.token?.expires_at;
  return typeof v === 'string' && !Number.isNaN(Date.parse(v)) ? v : null;
}

// Stories the desk may still publish today, from the same saved status (desk.remaining_today); null when unknown.
export function deskRoom(runDir) {
  const v = savedStatus(runDir)?.desk?.remaining_today;
  return Number.isInteger(v) ? v : null;
}

export function rotateLog(file) {
  try {
    const st = fs.lstatSync(file);
    if (!st.isFile() || st.size < LOG_ROTATE_BYTES) return;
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
  // The checks run as the AI stage user take its turn (withStageLock), so they never run beside a desk's AI stage
  // (whose take-back would stop them). If a stage holds the turn for longer than a minute, they are skipped (FAIL).
  let users = null;
  try { users = o.ids !== undefined ? o.ids : parseIds(o.env ?? process.env); } catch { /* reported below */ }
  if (!users) return selfCheckIn(o, { turn: true });
  const got = await withStageLock(o.dataRoot, () => selfCheckIn(o, { turn: true }), { maxWaitMs: o.stageLockWaitMs ?? 60000, pollMs: 2000 });
  return got && got.locked === false ? selfCheckIn(o, { turn: false, holder: got.holder }) : got;
}

async function selfCheckIn(o, { turn, holder = 0 }) {
  const exec = o.exec ?? runProcess;
  const strict = o.strictPermissions ?? process.platform !== 'win32';
  const out = o.stdout ?? ((t) => process.stdout.write(t + '\n'));
  let ok = true;
  const line = (good, text) => { out(`${good ? 'ok  ' : 'FAIL'} ${text}`); if (!good) ok = false; };
  let ids = null;
  try { ids = o.ids !== undefined ? o.ids : parseIds(o.env ?? process.env); line(true, ids ? `users: runner ${ids.runnerUid}, stage ${ids.stageUid}, group ${ids.gid}` : 'users: no separate users (development only)'); } catch (e) { line(false, e.message); }
  if (isRoot() && !ids) line(false, 'running as root without separate users');
  // Claude only through the owner's subscription.
  const paid = paidAccessProblems(o.env ?? process.env, o.secretsDir);
  for (const p of paid) line(false, p);
  if (paid.length === 0) line(true, 'no API key or other pay-per-use Claude access in the environment or the secrets folder');
  // The desk folders (the image makes them): root's desk, the runner's run folder and daily log.
  for (const beat of [null, ...BEATS]) {
    const bad = deskLayoutProblems({ dataRoot: o.dataRoot, beat, ids, strict });
    line(bad.length === 0, `${beat ?? 'main'} desk folders${bad.length ? `: ${bad.join('; ')}` : ' laid out safely'}`);
  }
  line(fs.existsSync(path.join(o.plugin, 'bin', 'nm-run.mjs')) && fs.existsSync(path.join(o.plugin, 'hooks', 'guard.mjs')), `plugin at ${o.plugin}`);
  line(true, `beat desks ${beatsSupported(o.plugin) ? 'available' : 'not in this plugin version yet'}`);
  // The AI provider (docs/newsroom/AI-PROVIDERS.md): providers.json, or claude-code when there is none.
  const prov = o.providerConfig !== undefined ? { ...validateProviderConfig(o.providerConfig), source: 'given' } : loadProviderConfig(o.configDir);
  if (prov.errors.length > 0) line(false, `AI provider settings (${prov.source}): ${prov.errors.join('; ')}`);
  const provider = makeProvider(prov.errors.length ? validateProviderConfig({}).config : prov.config, { plugin: o.plugin, settings: path.join(o.plugin, 'runner', 'run-settings.json'), claudeCmd: o.claudeCmd ?? ['claude'], nodeCmd: o.nodeCmd ?? process.execPath });
  if (prov.errors.length === 0) line(!(provider.name === 'codex-cli' && ids), `AI provider: ${provider.label}${prov.source === 'built-in' ? ' (built-in default, no providers.json)' : ` (${prov.source})`}${provider.name === 'codex-cli' && ids ? ': codex-cli runs only on the owner\'s PC' : ''}`);
  if (!provider.usesClaude) line(true, `caps: ${JSON.stringify(prov.config.caps)}`);
  const claude = o.claudeCmd ?? ['claude'];
  if (!turn) line(false, `an AI stage is running now (process ${holder}): the checks run as the AI stage user were skipped; run the self-test again when it has ended`);
  const v = !turn ? null : await exec(claude[0], [...claude.slice(1), '--version'], { env: { ...baseEnv(o.env ?? process.env), HOME: path.join(o.dataRoot, 'stage-home'), DISABLE_AUTOUPDATER: '1' }, cwd: o.dataRoot, ...(ids ? { uid: ids.stageUid, gid: ids.gid } : {}), timeoutMs: 60000 });
  if (v) line(v.code === 0, `Claude Code: ${oneLine(v.out, 80)}`);
  try {
    secretsDirOk(o.secretsDir, strict);
    line(true, `secrets folder ${o.secretsDir} is private`);
    for (const r of Object.keys(TOKEN_ENV)) {
      try { const t = readToken(o.secretsDir, r, strict); line(true, `${r} key present (${t.length} characters)`); } catch (e) { line(false, e.message); }
    }
    try { const c = readClaudeToken(o.secretsDir, strict); line(true, `Claude subscription token present (${c.file}, ${c.value.length} characters; made by the owner with claude setup-token)`); } catch (e) {
      if (provider.usesClaude) line(false, e.message); else line(true, `Claude subscription token not installed (not needed while the provider is ${provider.name})`);
    }
    if (!provider.usesClaude) {
      try {
        const c = provider.credential({ claudeToken: () => readClaudeToken(o.secretsDir, strict), secret: (n) => readSecret(o.secretsDir, n, strict), newsroomKeys: () => newsroomKeys(o.secretsDir, strict) }, o.env ?? process.env);
        line(true, `${provider.name} credential: ${c.kind}${c.secretValues.length ? ` (${c.secretValues[0].length} characters)` : ''}`);
      } catch (e) { line(false, `${provider.name} credential: ${e.message}`); }
    }
    if (ids) {
      const targets = [o.secretsDir, ...fs.readdirSync(o.secretsDir).map((f) => path.join(o.secretsDir, f))];
      for (const [who, uid] of [['runner', ids.runnerUid], ...(turn ? [['stage', ids.stageUid]] : [])]) {
        const r = await exec(o.nodeCmd ?? process.execPath, ['-e', KEY_PROBE, ...targets], { env: baseEnv(o.env ?? process.env), cwd: '/', uid, gid: ids.gid, timeoutMs: 60000 });
        line(r.code === 0, `the ${who} user cannot read the secrets folder or any key file`);
        // The runner must be able to stop that user's processes at a time limit (needs the KILL capability).
        const k = await exec(o.nodeCmd ?? process.execPath, ['-e', "process.on('SIGTERM',()=>{});setTimeout(()=>process.exit(0),30000);setInterval(()=>{},1000)"],
          { env: baseEnv(o.env ?? process.env), cwd: '/', uid, gid: ids.gid, timeoutMs: 1500, killGraceMs: 1500 });
        line(k.code === 124 && !k.stillRunning, `the runner can stop a process of the ${who} user${k.stillRunning ? ' (it cannot: is the KILL capability missing?)' : ''}`);
      }
      const desks = [null, ...BEATS].map((beat) => deskPaths({ dataRoot: o.dataRoot, beat }).desk);
      const w = !turn ? { code: 0 } : await exec(o.nodeCmd ?? process.execPath, ['-e', WRITE_PROBE, ...desks.flatMap((d) => stageMustNotWrite(d))], { env: baseEnv(o.env ?? process.env), cwd: '/', uid: ids.stageUid, gid: ids.gid, timeoutMs: 60000 });
      if (turn) line(w.code === 0, 'the stage user cannot write the desks, the runner\'s folders or the logs');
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
    if (provider.name === 'openai-compatible' && prov.errors.length === 0) {
      try {
        const c = provider.credential({ claudeToken: () => null, secret: (n) => readSecret(o.secretsDir, n, strict), newsroomKeys: () => newsroomKeys(o.secretsDir, strict) }, o.env ?? process.env);
        const p = prov.config.openai_compatible;
        const { openAiCompatible } = await import('../agent/models.mjs');
        const m = (o.modelFactory ?? openAiCompatible)({ baseUrl: p.base_url, model: p.model, key: c.env.NM_OPENAI_COMPATIBLE_KEY ?? null, timeoutMs: 120000, retryWaitsMs: [] });
        const r = await m.turn({ messages: [{ role: 'user', content: 'Reply with the single word OK.' }], tools: [] });
        line(true, `${provider.name} answered (${r.usage.input + r.usage.output} tokens)`);
      } catch (e) { line(false, `${provider.name}: ${oneLine(e.message, 160)}`); }
    }
    if (provider.usesClaude) try {
      if (paid.length > 0) throw new Error('not asked: pay-per-use access is present (see the FAIL lines above)');
      if (!turn) throw new Error('not asked: an AI stage is running now (see above)');
      const c = readClaudeToken(o.secretsDir, strict);
      const r = await exec(claude[0], [...claude.slice(1), '-p', 'Reply with the single word OK.', '--output-format', 'json', '--plugin-dir', o.plugin,
        '--settings', path.join(o.plugin, 'runner', 'run-settings.json'), '--setting-sources', 'project', '--strict-mcp-config', '--permission-mode', 'dontAsk', '--max-turns', '1'],
      { env: { ...baseEnv(o.env ?? process.env), HOME: path.join(o.dataRoot, 'stage-home'), [c.env]: c.value, DISABLE_AUTOUPDATER: '1' }, cwd: o.dataRoot, ...(ids ? { uid: ids.stageUid, gid: ids.gid } : {}), timeoutMs: 300000 });
      const bad = testSignInProblem(r.out, r.code) ? ' (sign-in refused: the owner renews the token)' : testCreditProblem(r.out, r.code) || testPlanLimit(r.out, r.code) ? ' (the plan\'s usage limit is reached)' : '';
      line(r.code === 0 && !bad, `Claude answered through the owner's subscription (exit ${r.code})${bad}`);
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
