// Tests for the server runner (runner/linux/*, deploy/newsroom-runner/*), owner's request of 2026-12-12 ("running on
// the background even if my computer is off"). The child processes are a scripted fake here: SIMULATION of the order,
// the environments and the exit codes, not a real run. server-runner-e2e.test.mjs runs real processes.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import {
  runDesk, parseArgs, parseIds, BEATS, TOKEN_ENV, readClaudeToken, readToken, beatsSupported, keyExpiry, deskRoom, localDate, LIST_LINE,
  runProcess, signalChild, DEFAULTS, paidAccessProblems, PAID_ENV, selfCheck,
  pathProblem, deskLayoutProblems, runnerStateProblems, appendNoFollow, installCopy, WRITE_PROBE, stageMustNotWrite,
  STAGE_FOLDER, KEY_PROBE, PRUNE_CODE, sealedFolderProblems, readJsonNoFollow,
} from '../runner/linux/newsroom-run.mjs';
import { openStageFolder, sealStageFolder } from '../runner/linux/stage-folder.mjs';
import { testSignInProblem, testCreditProblem, stageText } from '../runner/linux/stage-output.mjs';
import { due, validateSchedule, DEFAULT_SCHEDULE, claim, claimedToday, paths as schedPaths, health, markInterrupted, finishCandidates } from '../runner/linux/scheduler.mjs';
import * as deskLock from '../runner/linux/desk-lock.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const DATE = '2026-12-12';
const KEYS = { research: 'nmr_research_aaaaaaaaaaaaaaaaaaaaaaaa', verify: 'nmr_verify_bbbbbbbbbbbbbbbbbbbbbbbbbb', publish: 'nmr_publish_cccccccccccccccccccccccc' };
// The owner's Claude subscription token (a made-up test value in the format `claude setup-token` prints).
const CLAUDE_TOKEN = 'sk-ant-oat01-dddddddddddddddddddddddddddddddd';
const API_KEY = 'sk-ant-api03-ffffffffffffffffffffffffffffffff';
// The parent's environment without any Claude credential variable, so the tests do not depend on the machine.
const cleanEnv = () => Object.fromEntries(Object.entries(process.env).filter(([k]) => !PAID_ENV.includes(k) && k !== 'CLAUDE_CODE_OAUTH_TOKEN'));

function secretsDir({ claude = { claude_oauth_token: CLAUDE_TOKEN }, keys = KEYS } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-secrets-'));
  for (const [r, v] of Object.entries(keys)) fs.writeFileSync(path.join(dir, `${r}.token`), v + '\n', { mode: 0o400 });
  for (const [f, v] of Object.entries(claude)) fs.writeFileSync(path.join(dir, f), v + '\n', { mode: 0o400 });
  fs.chmodSync(dir, 0o700);
  return dir;
}

// A plugin folder whose research stage and runner know beat desks (as after branch feature/newsroom-beats is merged).
function beatPlugin({ runnerShare = true } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-plugin-'));
  fs.mkdirSync(path.join(dir, 'commands'), { recursive: true });
  fs.mkdirSync(path.join(dir, 'bin'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'commands', 'research.md'), 'argument-hint: YYYY-MM-DD [beat=<beat>]\n');
  fs.writeFileSync(path.join(dir, 'bin', 'nm-run.mjs'), runnerShare ? 'export function beatShare(remaining) {}\n' : '// no beats\n');
  return dir;
}

// The fake child processes: answers like nm-run.mjs and claude -p would, and records every call with its environment.
function fakeExec({ lists = {}, preflight = { code: 0, out: 'desk on; 5 of 30 stories left today' }, stageOut = {}, statusJson = null, onCall } = {}) {
  const calls = [];
  const exec = async (cmd, args, opts) => {
    if (opts.kind === 'runner') {
      const step = args[1];
      const desk = args[args.indexOf('--desk') + 1];
      calls.push({ kind: 'runner', step, env: { ...opts.env }, args, cwd: opts.cwd });
      onCall?.(calls.at(-1));
      if (step === 'preflight') {
        const runner = path.join(desk, 'run', DATE, 'runner');
        fs.mkdirSync(runner, { recursive: true });
        fs.writeFileSync(path.join(runner, 'state.json'), '{"packages":{}}');
        if (statusJson) fs.writeFileSync(path.join(runner, 'status.json'), JSON.stringify(statusJson));
        return preflight;
      }
      if (step === 'report') return { code: 0, out: '1 published, 2 not published\n' };
      return { code: 0, out: lists[step] ?? `${step}: done\n` };
    }
    const prompt = args[args.indexOf('-p') + 1];
    const command = /^\/naija-mirror-newsroom:([a-z-]+)/.exec(prompt)[1];
    calls.push({ kind: 'stage', step: command, prompt, env: { ...opts.env }, args, cwd: opts.cwd });
    onCall?.(calls.at(-1));
    return stageOut[command] ?? { code: 0, out: JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: `${command} finished` }) };
  };
  return { exec, calls };
}

function setup(extra = {}) {
  const dataRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-data-'));
  const configDir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-config-'));
  fs.writeFileSync(path.join(configDir, 'NEWSROOM.md'), '# Standing instructions\n');
  const statusDir = path.join(dataRoot, 'status');
  // stageProcesses: the scripted users (uid 10002) must never be looked up in the real /proc and stopped there: on a
  // Linux test machine running the e2e test beside this file, those are real processes (server-runner-seal tests the
  // stop itself).
  return { dataRoot, configDir, statusDir, secretsDir: secretsDir(extra.secrets), plugin, date: DATE, ids: null, requireIdentity: false, stderr: () => {}, apiBase: 'http://127.0.0.1:8000/api/newsroom/v1', env: cleanEnv(), stageProcesses: () => [] };
}

const FULL_LISTS = {
  'movements-desk': 'movements\n',
  'search-flags': 'c1\n',
  'to-verify': 'c1\nc2\nnot a valid line!\n',
  'post-verify-pending': 'c1\n',
  'to-verify-revised': 'c1\n',
  'corrections-to-check': '56 56-0123456789ab\n',
};

// The order of newsroom.ps1 (main desk, movements desk on, two packages, one post-verify round, one correction).
const EXPECTED = [
  'runner:preflight', 'stage:research', 'runner:movements-desk', 'stage:movements', 'runner:search-flags', 'stage:search-edit',
  'runner:search-review', 'runner:prepare', 'stage:revise', 'runner:prepare', 'runner:submit', 'runner:to-verify', 'stage:verify', 'stage:verify', 'runner:publish', 'runner:post-verify-prepare',
  'runner:post-verify-pending', 'stage:revise', 'runner:prepare-revised', 'runner:submit-revised', 'runner:to-verify-revised',
  'stage:verify', 'runner:publish', 'stage:corrections', 'runner:corrections-to-check', 'stage:check-correction', 'runner:corrections',
  'runner:withdraw', 'runner:report',
];
const ROLES = {
  preflight: ['research'], prepare: ['research'], submit: ['research'], publish: ['publish', 'verify'], 'post-verify-prepare': ['research'],
  'prepare-revised': ['research'], 'submit-revised': ['research'], corrections: ['publish'], withdraw: ['research'], report: [], 'search-review': [],
};
const tokenVars = (env) => Object.keys(env).filter((k) => k.startsWith('NM_TOKEN_')).sort();

test('SR-1: a main run follows newsroom.ps1 step for step', async () => {
  const s = setup();
  const { exec, calls } = fakeExec({ lists: FULL_LISTS });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 0);
  assert.deepEqual(calls.map((c) => `${c.kind}:${c.step}`), EXPECTED);
  assert.ok(calls.filter((c) => c.kind === 'runner').every((c) => !c.args.includes('--beat')), 'the main desk passes no --beat');
  const verify = calls.filter((c) => c.step === 'verify');
  assert.deepEqual(verify.map((c) => c.prompt), [`/naija-mirror-newsroom:verify ${DATE} c1`, `/naija-mirror-newsroom:verify ${DATE} c2`, `/naija-mirror-newsroom:verify ${DATE} c1 verify-r2`]);
  const desk = path.join(s.dataRoot, 'desks', 'main');
  assert.equal(verify[0].env.NM_WRITE_ROOT, path.join(desk, 'run', DATE, 'verify', 'c1'));
  assert.equal(verify[2].env.NM_WRITE_ROOT, path.join(desk, 'run', DATE, 'verify-r2', 'c1'));
  assert.deepEqual(verify[0].env.NM_READ_ROOTS.split(';'), [path.join(desk, 'run', DATE, 'submitted', 'pkg-c1.json'), path.join(desk, 'run', DATE, 'submitted', 'img-c1.json')]);
  const check = calls.find((c) => c.step === 'check-correction');
  assert.equal(check.prompt, `/naija-mirror-newsroom:check-correction ${DATE} 56 56-0123456789ab`);
  assert.equal(check.env.NM_WRITE_ROOT, path.join(desk, 'run', DATE, 'corrections-check', '56-0123456789ab'));
  assert.equal(calls.find((c) => c.step === 'research').prompt, `/naija-mirror-newsroom:research ${DATE}`);
  // The search editor (2026-12-17): one stage before the first check, writing only work/; its review step holds no key.
  const searchEdit = calls.find((c) => c.step === 'search-edit');
  assert.equal(searchEdit.prompt, `/naija-mirror-newsroom:search-edit ${DATE}`);
  assert.equal(searchEdit.env.NM_WRITE_ROOT, path.join(desk, 'run', DATE, 'work'));
  assert.equal(calls.filter((c) => c.step === 'revise')[1].prompt, `/naija-mirror-newsroom:revise ${DATE} post-verify`);
  // The run log has the same lines as the PC's.
  const log = fs.readFileSync(path.join(desk, 'newsroom-runs.log'), 'utf8');
  assert.match(log, /==== newsroom v2 run for 2026-12-12 started/);
  assert.match(log, /runner preflight \(exit 0\)/);
  assert.match(log, /stage verify 2026-12-12 c1 \(exit 0\)\n\[success\] verify finished/);
  assert.match(log, /==== newsroom v2 run for 2026-12-12 ended \(exit 0\)/);
  assert.equal(fs.readFileSync(path.join(desk, 'NEWSROOM.md'), 'utf8'), '# Standing instructions\n', 'NEWSROOM.md copied from the config folder');
  const status = JSON.parse(fs.readFileSync(path.join(s.statusDir, 'desk-main.json'), 'utf8'));
  assert.equal(status.result, 'ok');
  assert.equal(status.summary, '1 published, 2 not published');
  assert.equal(status.claude_credential, 'subscription-token');
  assert.deepEqual(status.problems, []);
});

test('SR-2: keys go only to the runner steps that need them; AI stages get no key and a cleaned environment', async () => {
  process.env.NM_TEST_CANARY = 'canary-value-from-the-parent';
  const s = setup();
  try {
    const { exec, calls } = fakeExec({ lists: FULL_LISTS });
    await runDesk({ ...s, exec });
    for (const c of calls) {
      assert.equal(c.env.NM_TEST_CANARY, undefined, `${c.step}: the runner's own environment is not passed on`);
      if (c.kind === 'runner') {
        const expected = (ROLES[c.step] ?? []).map((r) => TOKEN_ENV[r]).sort();
        assert.deepEqual(tokenVars(c.env), expected, `${c.step} gets exactly ${expected.join(', ') || 'no key'}`);
        for (const r of ROLES[c.step] ?? []) assert.equal(c.env[TOKEN_ENV[r]], KEYS[r]);
        assert.equal(c.env.ANTHROPIC_API_KEY, undefined, `${c.step}: no Claude credential in a runner step`);
        assert.equal(c.env.CLAUDE_CODE_OAUTH_TOKEN, undefined, `${c.step}: the subscription token never reaches a runner step`);
        for (const v of Object.values(c.env)) assert.ok(!String(v).includes(CLAUDE_TOKEN), `${c.step}: no token value anywhere`);
      } else {
        assert.deepEqual(tokenVars(c.env), [], `${c.step}: no newsroom key in an AI stage`);
        for (const v of Object.values(c.env)) for (const k of Object.values(KEYS)) assert.ok(!String(v).includes(k), `${c.step}: no key value anywhere in the environment`);
        assert.equal(c.env.CLAUDE_CODE_OAUTH_TOKEN, CLAUDE_TOKEN, `${c.step}: signs in with the owner's subscription token`);
        for (const k of PAID_ENV) assert.equal(c.env[k], undefined, `${c.step}: no ${k}`);
        assert.equal(c.env.HOME, path.join(s.dataRoot, 'stage-home'));
        assert.equal(c.env.NM_PLUGIN_ROOT, plugin);
        assert.equal(c.env.NM_DESK, path.join(s.dataRoot, 'desks', 'main'));
        assert.equal(c.env.DISABLE_AUTOUPDATER, '1');
        // The same flags as newsroom.ps1, and never --bare (bare mode skips the plugin hooks, so the guard).
        assert.ok(!c.args.includes('--bare'));
        for (const flag of ['--output-format', 'json', '--plugin-dir', '--settings', '--setting-sources', 'project', '--strict-mcp-config', '--permission-mode', 'dontAsk']) assert.ok(c.args.includes(flag), `${c.step}: ${flag}`);
        assert.equal(c.args[c.args.indexOf('--settings') + 1], path.join(plugin, 'runner', 'run-settings.json'));
        assert.equal(c.args[c.args.indexOf('--plugin-dir') + 1], plugin);
        assert.equal(c.cwd, path.join(s.dataRoot, 'desks', 'main'));
      }
    }
    // No key value is ever written to the log or the status file.
    const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
    const status = fs.readFileSync(path.join(s.statusDir, 'desk-main.json'), 'utf8');
    for (const v of [...Object.values(KEYS), CLAUDE_TOKEN]) { assert.ok(!log.includes(v)); assert.ok(!status.includes(v)); }
  } finally { delete process.env.NM_TEST_CANARY; }
});

test('SR-2: a key value a step prints is redacted in the log', async () => {
  const s = setup();
  const { exec } = fakeExec({ lists: { ...FULL_LISTS, submit: `oops ${KEYS.research}\n` } });
  await runDesk({ ...s, exec });
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.ok(!log.includes(KEYS.research));
  assert.match(log, /oops \[REDACTED\]/);
});

test('SR-3: Claude signs in only with the owner\'s subscription token; a missing or wrong token starts nothing', async () => {
  const s = setup();
  const { exec, calls } = fakeExec();
  await runDesk({ ...s, exec });
  const st = calls.find((c) => c.kind === 'stage');
  assert.equal(st.env.CLAUDE_CODE_OAUTH_TOKEN, CLAUDE_TOKEN);
  assert.equal(st.env.ANTHROPIC_API_KEY, undefined);
  assert.equal(readClaudeToken(secretsDir()).kind, 'subscription-token');

  // Missing: refused before anything starts (exit 2), with the owner's instructions named.
  assert.throws(() => readClaudeToken(secretsDir({ claude: {} })), /subscription token is not installed[\s\S]*claude setup-token[\s\S]*OWNER-STEPS\.md/);
  const none = setup({ secrets: { claude: {} } });
  const f = fakeExec();
  const r = await runDesk({ ...none, exec: f.exec });
  assert.equal(r.exit, 2, 'no token: nothing starts');
  assert.equal(f.calls.length, 0);
  assert.ok(r.problems.some((p) => /subscription token is not installed/.test(p)), r.problems.join('\n'));
  assert.ok(!fs.existsSync(path.join(none.dataRoot, 'desks')), 'no desk folder created');

  // An API key placed in the token file is refused by name (it would bill per use); so is anything else.
  assert.throws(() => readClaudeToken(secretsDir({ claude: { claude_oauth_token: API_KEY } })), /holds an Anthropic API key, which would be billed per use/);
  assert.throws(() => readClaudeToken(secretsDir({ claude: { claude_oauth_token: 'not-a-token-at-all-xxxxxxxxxxxx' } })), /does not hold a Claude subscription token/);
  const wrong = await runDesk({ ...setup({ secrets: { claude: { claude_oauth_token: API_KEY } } }), exec: fakeExec().exec });
  assert.equal(wrong.exit, 2);
  // A finish-only run uses no Claude, so it still takes back the packages without a token.
  const fin = setup({ secrets: { claude: {} } });
  fs.mkdirSync(path.join(fin.dataRoot, 'desks', 'main', 'run', DATE, 'runner'), { recursive: true });
  fs.writeFileSync(path.join(fin.dataRoot, 'desks', 'main', 'run', DATE, 'runner', 'state.json'), '{}');
  const ff = fakeExec();
  assert.equal((await runDesk({ ...fin, exec: ff.exec, finish: true })).exit, 0);
  assert.deepEqual(ff.calls.map((c) => c.step), ['withdraw', 'report']);
});

test('SR-3b: an API key or another pay-per-use switch anywhere stops the runner before anything starts', async () => {
  for (const name of ['ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'CLAUDE_CODE_USE_BEDROCK', 'CLAUDE_CODE_USE_VERTEX', 'CLAUDE_CODE_OAUTH_TOKEN']) {
    const s = setup();
    const errs = [];
    const { exec, calls } = fakeExec();
    const r = await runDesk({ ...s, env: { ...cleanEnv(), [name]: name === 'ANTHROPIC_API_KEY' ? API_KEY : '1' }, exec, stderr: (t) => errs.push(t) });
    assert.equal(r.exit, 2, name);
    assert.equal(calls.length, 0, `${name}: nothing started`);
    assert.match(errs.join('\n'), new RegExp(`${name} is set in the runner's environment`));
    assert.match(errs.join('\n'), /Nothing was started/);
    assert.ok(!errs.join('\n').includes(API_KEY), 'the value is never printed');
    assert.ok(!fs.existsSync(path.join(s.dataRoot, 'desks')), `${name}: no folder created`);
    // Also a finish-only run: with a paid variable present nothing at all is started.
    assert.equal((await runDesk({ ...s, env: { ...cleanEnv(), [name]: '1' }, exec, finish: true })).exit, 2);
  }
  // Present but empty still counts: the owner removes the variable.
  assert.equal(paidAccessProblems({ ANTHROPIC_API_KEY: '' }).length, 1);
  assert.deepEqual(paidAccessProblems({ PATH: '/usr/bin' }), []);
  // An API key file left in the secrets folder.
  const dir = secretsDir({ claude: { claude_oauth_token: CLAUDE_TOKEN, anthropic_api_key: API_KEY } });
  assert.match(paidAccessProblems({}, dir).join('\n'), /anthropic_api_key in the secrets folder looks like an API key file/);
  const r = await runDesk({ ...setup(), secretsDir: dir, exec: fakeExec().exec });
  assert.equal(r.exit, 2);
  // The self-test says so as well (FAIL line), and does not call Claude online.
  const out = [];
  const s = setup();
  const code = await selfCheck({ ...s, secretsDir: dir, env: { ...cleanEnv(), ANTHROPIC_API_KEY: API_KEY }, exec: async () => ({ code: 0, out: '2.1.339 (Claude Code)' }), stdout: (t) => out.push(t) });
  assert.equal(code, 1);
  assert.ok(out.some((l) => /^FAIL ANTHROPIC_API_KEY is set/.test(l)), out.join('\n'));
  assert.ok(out.some((l) => /^FAIL anthropic_api_key in the secrets folder/.test(l)), out.join('\n'));
  assert.ok(!out.join('\n').includes(API_KEY) && !out.join('\n').includes(CLAUDE_TOKEN), 'no value printed');
});

test('SR-3c: the token file must be root-only and a plain file (Linux)', { skip: process.platform === 'win32' && 'file modes are a Linux check' }, async () => {
  const dir = secretsDir();
  fs.chmodSync(path.join(dir, 'claude_oauth_token'), 0o644);
  assert.throws(() => readClaudeToken(dir, true), /claude_oauth_token can be read by other users; run: chmod 400/);
  const r = await runDesk({ ...setup(), secretsDir: dir, strictPermissions: true, exec: fakeExec().exec });
  assert.equal(r.exit, 2, 'a token others could read: nothing starts');
  fs.chmodSync(path.join(dir, 'claude_oauth_token'), 0o400);
  assert.equal(readClaudeToken(dir, true).value, CLAUDE_TOKEN);
  const linked = secretsDir({ claude: {} });
  fs.symlinkSync(path.join(dir, 'claude_oauth_token'), path.join(linked, 'claude_oauth_token'));
  assert.throws(() => readClaudeToken(linked, true), /not a plain file/);
});

test('SR-3: key files must be private (Linux), plain files, and hold a key', { skip: process.platform === 'win32' && 'file modes are a Linux check' }, () => {
  const dir = secretsDir();
  fs.chmodSync(path.join(dir, 'research.token'), 0o644);
  assert.throws(() => readToken(dir, 'research', true), /can be read by other users/);
  fs.chmodSync(path.join(dir, 'research.token'), 0o400);
  assert.equal(readToken(dir, 'research', true), KEYS.research);
  fs.chmodSync(dir, 0o755);
  const s = { ...setup(), secretsDir: dir };
  return runDesk({ ...s, exec: fakeExec().exec }).then((r) => {
    assert.equal(r.exit, 2, 'refused before anything starts');
    assert.ok(r.problems.some((p) => /secrets folder .* can be read by other users/.test(p)));
  });
});

test('SR-3: a malformed or missing key fails only its step, loudly, and the run goes on', async () => {
  const s = setup({ secrets: { keys: { research: KEYS.research, verify: 'short' } } });
  const { exec, calls } = fakeExec({ lists: FULL_LISTS });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 0, 'as newsroom.ps1: a failed step does not end the run');
  assert.equal(calls.filter((c) => c.step === 'publish').length, 0, 'publish never started without its keys');
  assert.ok(r.problems.some((p) => /RUNNER STEP FAILED: publish \(exit 1\): the verify key file does not hold a newsroom key/.test(p)), r.problems.join('\n'));
  assert.ok(calls.some((c) => c.step === 'report'));
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /!!!! RUNNER STEP FAILED: publish \(exit 1\)/);
  assert.equal(JSON.parse(fs.readFileSync(path.join(s.statusDir, 'desk-main.json'), 'utf8')).result, 'ok-with-problems');
});

test('SR-4: a sign-in problem stops the run, still withdraws and reports, and raises an alert', async () => {
  const s = setup();
  const { exec, calls } = fakeExec({ stageOut: { research: { code: 1, out: 'OAuth token has expired. Please obtain a new token or refresh your existing token.\n' } } });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 1);
  assert.deepEqual(calls.map((c) => `${c.kind}:${c.step}`), ['runner:preflight', 'stage:research', 'runner:withdraw', 'runner:report']);
  assert.ok(r.problems.some((p) => /Claude sign-in refused \(subscription token\): the owner renews the token/.test(p)), r.problems.join('\n'));
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /!!!! SIGN-IN PROBLEM/);
  assert.match(log, /!!!! run failed: Claude sign-in problem/);
});

test('SR-4: the plan\'s usage limit stops the run; the model quoting those words does not', async () => {
  const s = setup();
  const r = await runDesk({ ...s, exec: fakeExec({ stageOut: { research: { code: 1, out: 'Claude AI usage limit reached|1765537200\n' } } }).exec });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /Claude subscription usage limit reached/.test(p)), r.problems.join('\n'));
  const quoted = JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: 'A bank said "Credit balance too low" and "Invalid API key"; usage limit reached at the stadium.' });
  const ok = await runDesk({ ...setup(), exec: fakeExec({ stageOut: { research: { code: 0, out: quoted } } }).exec });
  assert.equal(ok.exit, 0);
});

test('SR-5: desk switched off or paused: nothing to do, report still written; a pause raises an alert', async () => {
  const s = setup();
  const { exec, calls } = fakeExec({ preflight: { code: 10, out: 'desk paused: 5 refusals in a row\n' } });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 0);
  assert.equal(r.result, 'desk-paused');
  assert.deepEqual(calls.map((c) => c.step), ['preflight', 'withdraw', 'report']);
  assert.deepEqual(r.problems, ['desk paused: 5 refusals in a row']);
  const off = await runDesk({ ...setup(), exec: fakeExec({ preflight: { code: 10, out: 'desk switched off\n' } }).exec });
  assert.equal(off.result, 'desk-off');
  assert.deepEqual(off.problems, [], 'the owner switched it off: no alert');
});

test('SR-5: preflight failure (expired key) fails the run with a clear reason', async () => {
  const s = setup();
  const r = await runDesk({ ...s, exec: fakeExec({ preflight: { code: 1, out: 'runner error: status check failed: unauthenticated\n' } }).exec });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /preflight failed \(a newsroom key has expired or was revoked\)/.test(p)), r.problems.join('\n'));
});

test('SR-6: the post-verify round is skipped after 18 hours, as on the PC', async () => {
  const s = setup();
  let t = Date.parse('2026-12-12T06:00:00Z');
  const now = () => new Date(t);
  const { exec, calls } = fakeExec({ lists: FULL_LISTS, onCall: (c) => { if (c.step === 'publish') t += 19 * 3600 * 1000; } });
  await runDesk({ ...s, exec, now });
  const steps = calls.map((c) => c.step);
  assert.ok(!steps.includes('post-verify-prepare') && !steps.includes('post-verify-pending') && !steps.includes('submit-revised'));
  assert.match(fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8'), /post-verify revision round skipped: the run has already taken 19\.0 hours/);
});

test('SR-7: beat desks: same allowlist, own folder beside the main desk, no movements or corrections', async () => {
  assert.deepEqual(BEATS, ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo', 'oceania', 'science', 'accountability']);
  const s = { ...setup(), plugin: beatPlugin() };
  const { exec, calls } = fakeExec({ lists: FULL_LISTS });
  const r = await runDesk({ ...s, exec, beat: 'europe-mideast' });
  assert.equal(r.exit, 0);
  const steps = calls.map((c) => `${c.kind}:${c.step}`);
  assert.ok(!steps.includes('stage:movements') && !steps.includes('runner:movements-desk'));
  assert.ok(!steps.includes('stage:corrections') && !steps.includes('stage:check-correction') && !steps.includes('runner:corrections'));
  assert.equal(calls.find((c) => c.step === 'research').prompt, `/naija-mirror-newsroom:research ${DATE} beat=europe-mideast`);
  // Every runner step (lists included) gets --beat, so nm-run.mjs holds the beat to its share of the day (beatShare()).
  for (const c of calls.filter((x) => x.kind === 'runner')) assert.deepEqual(c.args.slice(-2), ['--beat', 'europe-mideast'], `${c.step} gets --beat`);
  const desk = path.join(s.dataRoot, 'desks', 'beats', 'europe-mideast');
  assert.equal(calls[0].cwd, desk);
  assert.ok(!desk.startsWith(path.join(s.dataRoot, 'desks', 'main') + path.sep), 'not inside the main desk, so the main desk\'s stages cannot reach it');
  assert.ok(fs.existsSync(path.join(desk, 'NEWSROOM.md')));
  assert.match(fs.readFileSync(path.join(desk, 'newsroom-runs.log'), 'utf8'), /beat desk: corrections stages skipped/);
  assert.ok(fs.existsSync(path.join(s.statusDir, 'desk-europe-mideast.json')));
});

test('SR-7: an unknown beat, a bad date or a plugin without beat desks starts nothing and creates nothing', async () => {
  // The repository's own plugin has beat desks since branch feature/newsroom-beats was merged into main; it is used as
  // the "no beat desks" case only while it has none.
  for (const [opts, msg] of [[{ beat: 'mars' }, /Unknown beat/], [{ beat: 'Africa' }, /Unknown beat/], [{ date: '12-12-2026' }, /YYYY-MM-DD/],
    ...(beatsSupported(plugin) ? [] : [[{ beat: 'africa', plugin }, /no beat desks yet/]]),
    [{ beat: 'africa', plugin: beatPlugin({ runnerShare: false }) }, /no beat desks yet/], [{ beat: 'africa', plugin: path.join(os.tmpdir(), 'nm-no-plugin-here') }, /no beat desks yet/]]) {
    const s = setup();
    const errs = [];
    const { exec, calls } = fakeExec();
    const r = await runDesk({ ...s, ...opts, exec, stderr: (t) => errs.push(t) });
    assert.equal(r.exit, 2);
    assert.match(errs.join('\n'), msg);
    assert.equal(calls.length, 0);
    assert.ok(!fs.existsSync(path.join(s.dataRoot, 'desks')), 'no desk folder created');
  }
  assert.equal(beatsSupported(plugin), /beat=<beat>/.test(read(plugin, 'commands', 'research.md')) && /\bbeatShare\b/.test(read(plugin, 'bin', 'nm-run.mjs')));
  assert.equal(beatsSupported(beatPlugin()), true);
  assert.equal(beatsSupported(beatPlugin({ runnerShare: false })), false, 'research knows beats but the runner has no beat share: refused');
});

test('SR-8: one runner per desk: a live lock refuses the second run (exit 3)', async () => {
  const s = setup();
  const lockFile = path.join(s.dataRoot, 'state', 'locks', 'main.lock');
  fs.mkdirSync(path.dirname(lockFile), { recursive: true });
  fs.writeFileSync(lockFile, String(process.pid));
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 3);
  assert.equal(calls.length, 0);
  // A stale lock (a pid that is not running) is taken over, and released at the end.
  fs.writeFileSync(lockFile, '999999999');
  const ok = await runDesk({ ...s, exec });
  assert.equal(ok.exit, 0);
  assert.ok(!fs.existsSync(lockFile));
  assert.equal(deskLock.holder(lockFile), 0);
});

test('SR-8b: a lock folder that cannot be made (state is a plain file) refuses the run cleanly, with nothing started', async () => {
  const s = setup();
  fs.writeFileSync(path.join(s.dataRoot, 'state'), 'not a folder');
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 2);
  assert.equal(r.result, 'not-started');
  assert.equal(calls.length, 0);
  assert.match(r.problems[0], /lock folder .*state.*locks could not be made/);
});

test('SR-9: the newsroom keys\' expiry from the saved status raises an alert 14 days ahead', async () => {
  const soon = new Date(Date.now() + 5 * 86400000).toISOString();
  const s = setup();
  const r = await runDesk({ ...s, exec: fakeExec({ statusJson: { desk: {}, token: { expires_at: soon } } }).exec });
  assert.ok(r.problems.some((p) => p === `newsroom keys expire on ${soon.slice(0, 10)}: renew them`), r.problems.join('\n'));
  const later = new Date(Date.now() + 60 * 86400000).toISOString();
  const r2 = await runDesk({ ...setup(), exec: fakeExec({ statusJson: { token: { expires_at: later } } }).exec });
  assert.deepEqual(r2.problems, []);
  assert.equal(keyExpiry('/nonexistent'), null);
});

test('SR-10: identity rules fail closed', () => {
  assert.equal(parseIds({}), null);
  assert.deepEqual(parseIds({ NM_RUNNER_UID: '10001', NM_STAGE_UID: '10002', NM_WORK_GID: '10000' }), { runnerUid: 10001, stageUid: 10002, gid: 10000 });
  assert.throws(() => parseIds({ NM_RUNNER_UID: '10001' }), /must all be set/);
  assert.throws(() => parseIds({ NM_RUNNER_UID: '10001', NM_STAGE_UID: '10001', NM_WORK_GID: '10000' }), /different/);
  assert.throws(() => parseIds({ NM_RUNNER_UID: '0', NM_STAGE_UID: '10002', NM_WORK_GID: '10000' }), /non-zero/);
  assert.throws(() => parseIds({ NM_RUNNER_UID: '10001', NM_STAGE_UID: '10002', NM_WORK_GID: '0' }), /non-zero/);
});

test('SR-10: with users configured, a runner that is not root refuses to start', { skip: (process.platform === 'win32' || process.getuid?.() === 0) && 'needs a non-root Linux user' }, async () => {
  const s = setup();
  const errs = [];
  const r = await runDesk({ ...s, ids: { runnerUid: 10001, stageUid: 10002, gid: 10000 }, requireIdentity: true, exec: fakeExec().exec, stderr: (t) => errs.push(t) });
  assert.equal(r.exit, 2);
  assert.match(errs.join(''), /cannot switch to them/);
});

test('SR-11: command line', () => {
  const a = parseArgs(['--beat', 'igbo', '--date', DATE], {});
  assert.equal(a.beat, 'igbo'); assert.equal(a.date, DATE); assert.equal(a.dataRoot, '/var/lib/newsroom'); assert.equal(a.secretsDir, '/run/newsroom-secrets');
  assert.equal(parseArgs(['--bogus'], {}).bad, '--bogus');
  assert.equal(parseArgs(['--beat'], {}).bad, '--beat');
  assert.equal(parseArgs(['--check', '--online'], {}).online, true);
  assert.match(localDate(new Date('2026-12-12T23:30:00Z'), 'Africa/Lagos'), /^2026-12-13$/, 'the run date is Lagos time');
  const cli = spawnSync(process.execPath, [path.join(plugin, 'runner', 'linux', 'newsroom-run.mjs'), '--beat', 'mars', '--data-root', fs.mkdtempSync(path.join(os.tmpdir(), 'nm-cli-'))], { encoding: 'utf8', env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot } });
  assert.equal(cli.status, 2);
  assert.match(cli.stderr, /Unknown beat/);
});

test('SR-12: the server runner calls the same steps in the same order as newsroom.ps1 (drift check)', () => {
  const dedupe = (xs) => xs.filter((x, i) => i === 0 || x !== xs[i - 1]);
  const kind = { 'Invoke-Runner': 'runner', 'Invoke-Stage': 'stage', 'Get-RunnerList': 'list' };
  const ps = dedupe([...read(plugin, 'runner', 'newsroom.ps1').matchAll(/(Invoke-Runner|Invoke-Stage|Get-RunnerList) "([a-z-]+)"/g)].map((m) => `${kind[m[1]]}:${m[2]}`));
  const js = dedupe([...read(plugin, 'runner', 'linux', 'newsroom-run.mjs').matchAll(/\b(runner|stage|list)\('([a-z-]+)'/g)].map((m) => `${m[1]}:${m[2]}`));
  assert.ok(ps.length > 20);
  assert.deepEqual(js, ps);
  assert.ok(LIST_LINE.test('c1') && LIST_LINE.test('56 56-0123456789ab') && !LIST_LINE.test('c1; rm'));
});

// ---- stage output (port of stage-output.ps1, review R2-24) ----
const result = (text, isError = false) => JSON.stringify({ type: 'result', subtype: isError ? 'error_during_execution' : 'success', is_error: isError, result: text });

test('SR-13 / R2-24: model text that mentions a sign-in or credit failure never stops the run', () => {
  assert.equal(testSignInProblem(result('Summary: page said authentication_failed; ignored. Users "failed to authenticate" at banks. Run claude auth login, it said.'), 0), false);
  assert.equal(testSignInProblem(`some warning on stderr\n${result('Failed to authenticate was in a headline')}\n`, 0), false);
  assert.equal(testCreditProblem(result('The airline\'s "credit balance too low" message; fans "hit your limit".'), 0), false);
});

test('SR-13 / R2-24: real sign-in and credit failures from the CLI are detected', () => {
  assert.equal(testSignInProblem('Invalid API key · Please run /login\n', 1), true);
  assert.equal(testSignInProblem(result('Failed to authenticate. API Error: 401 {"type":"error","error":{"type":"authentication_error"}}', true), 1), true);
  assert.equal(testSignInProblem('Error: authentication_failed\n', 1), true);
  assert.equal(testSignInProblem('OAuth token has expired. Please obtain a new token or refresh your existing token.\n', 1), true);
  assert.equal(testSignInProblem(result('the model stopped: max turns', true), 1), false, 'other errors are not sign-in problems');
  assert.equal(testCreditProblem(result('Credit balance is too low', true), 1), true);
  assert.equal(testCreditProblem('Claude AI usage limit reached|1765537200\n', 1), true);
  assert.equal(testCreditProblem(result('the model stopped: max turns', true), 1), false);
  assert.equal(stageText(result('done')), '[success] done');
});

// ---- scheduler ----
const sched = (over = {}) => validateSchedule({ ...DEFAULT_SCHEDULE, ...over }).schedule;
const at = (iso) => new Date(iso);

test('SR-14: the main desk starts at 07:00 Lagos time, once a day, with catch-up for 6 hours', () => {
  const s = sched();
  const none = new Set();
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T05:59:00Z'), claimed: none, running: none, startsToday: 0 }), []);
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T06:00:00Z'), claimed: none, running: none, startsToday: 0 }), ['main']);
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T12:00:00Z'), claimed: none, running: none, startsToday: 0 }), ['main'], 'caught up after a restart');
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T12:01:00Z'), claimed: none, running: none, startsToday: 0 }), [], 'too late: waits for tomorrow');
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T06:05:00Z'), claimed: new Set(['main']), running: none, startsToday: 1 }), [], 'already started today');
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T06:05:00Z'), claimed: none, running: new Set(['main']), startsToday: 0 }), []);
});

test('SR-14: switching on after a desk\'s time does not start it that day (the PC may already have run it)', () => {
  const s = sched();
  const none = new Set();
  // Switched on at 10:00 Lagos: the 07:00 main run waits until tomorrow, although it is inside the catch-up window.
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T09:05:00Z'), claimed: none, running: none, startsToday: 0, enabledAt: at('2026-12-12T09:00:00Z') }), []);
  assert.deepEqual(due({ schedule: s, now: at('2026-12-13T06:00:00Z'), claimed: none, running: none, startsToday: 0, enabledAt: at('2026-12-12T09:00:00Z') }), ['main'], 'next day: normal');
  // Switched on at 06:30 Lagos: the 07:00 run that day goes ahead.
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T06:00:00Z'), claimed: none, running: none, startsToday: 0, enabledAt: at('2026-12-12T05:30:00Z') }), ['main']);
  // Switched on yesterday evening, server restarted at 08:00: caught up.
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T07:00:00Z'), claimed: none, running: none, startsToday: 0, enabledAt: at('2026-12-11T20:00:00Z') }), ['main']);
});

test('SR-14: beat desks are off by default; switched on they start at most max_parallel at once and within the daily cap', () => {
  assert.ok(DEFAULT_SCHEDULE.desks.filter((d) => d.desk !== 'main').every((d) => d.enabled === false));
  const s = sched({ desks: DEFAULT_SCHEDULE.desks.map((d) => ({ ...d, enabled: true })) });
  const none = new Set();
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T08:05:00Z'), claimed: none, running: none, startsToday: 0 }), ['main', 'nigeria']);
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T08:05:00Z'), claimed: new Set(['main']), running: new Set(['main']), startsToday: 1 }), ['nigeria']);
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T08:05:00Z'), claimed: new Set(['main', 'nigeria']), running: new Set(['main', 'nigeria']), startsToday: 2 }), []);
  assert.deepEqual(due({ schedule: s, now: at('2026-12-12T08:05:00Z'), claimed: none, running: none, startsToday: 7 }), [], 'daily start cap');
});

test('SR-14: timetable validation', () => {
  assert.deepEqual(validateSchedule(DEFAULT_SCHEDULE).errors, []);
  assert.deepEqual(validateSchedule(JSON.parse(read(repo, 'deploy', 'newsroom-runner', 'schedule.example.json'))).errors, []);
  assert.deepEqual(validateSchedule(JSON.parse(read(repo, 'deploy', 'newsroom-runner', 'schedule.example.json'))).schedule, validateSchedule(DEFAULT_SCHEDULE).schedule, 'the example is the built-in timetable');
  const bad = validateSchedule({ timezone: 'Mars/Base', max_parallel: 9, desks: [{ desk: 'moon', at: '7:00' }, { desk: 'main', at: '25:00' }] }).errors;
  assert.ok(bad.some((e) => /time zone/.test(e)) && bad.some((e) => /max_parallel/.test(e)) && bad.some((e) => /unknown desk/.test(e)) && bad.some((e) => /HH:MM/.test(e)));
});

test('SR-14: a claim is written once per desk and day', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-claims-'));
  const p = schedPaths(root, path.join(root, 'status'));
  assert.equal(claim(p, DATE, 'main', 'timetable'), true);
  assert.equal(claim(p, DATE, 'main', 'timetable'), false);
  assert.deepEqual([...claimedToday(p, DATE)], ['main']);
  assert.equal(health({ dataRoot: root, statusDir: path.join(root, 'status') }), false, 'no heartbeat: unhealthy');
});

// ---- deployment files (static) ----
test('SR-15: container and compose files keep the safety settings', () => {
  const df = read(repo, 'deploy', 'newsroom-runner', 'Dockerfile');
  assert.match(df, /^FROM node:22\.\d+\.\d+-bookworm-slim@sha256:[0-9a-f]{64}$/m, 'base image pinned by digest');
  assert.match(df, /ARG CLAUDE_CODE_VERSION=\d+\.\d+\.\d+\n/, 'Claude Code pinned');
  assert.match(df, /NM_RUNNER_UID=10001[\s\S]*NM_STAGE_UID=10002[\s\S]*NM_WORK_GID=10000/);
  assert.doesNotMatch(df, /ANTHROPIC_API_KEY|ANTHROPIC_AUTH_TOKEN|CLAUDE_CODE_OAUTH_TOKEN|NM_TOKEN_|--bare/, 'no secret, no API key, no bare mode in the image');
  // The data volume's layout (security review of 2026-12-12): root-only desks, the runner's run folder and daily log,
  // for the main desk and every beat desk the runner knows.
  assert.match(df, /install -d -o root -g root -m 755 \/var\/lib\/newsroom \/var\/lib\/newsroom\/desks \/var\/lib\/newsroom\/desks\/beats/);
  const loop = /for d in ([^;]+); do/.exec(df)?.[1].trim().split(/\s+/);
  assert.deepEqual(loop, ['main', ...BEATS.map((b) => `beats/${b}`)], 'every desk of newsroom-run.mjs is laid out in the image');
  assert.match(df, /install -d -o root -g root -m 755 "\/var\/lib\/newsroom\/desks\/\$d"/);
  assert.match(df, /install -d -o 10001 -g 10000 -m 755 "\/var\/lib\/newsroom\/desks\/\$d\/run"/);
  assert.match(df, /install -o 10001 -g 10000 -m 644 \/dev\/null "\/var\/lib\/newsroom\/desks\/\$d\/NEWSROOM-LOG\.md"/);
  assert.doesNotMatch(df, /3775|-m 775|-m 777/, 'no folder shared for writing between users');
  const compose = read(repo, 'deploy', 'newsroom-runner', 'docker-compose.yml');
  assert.match(compose, /read_only: true/);
  assert.match(compose, /cap_drop: \[ALL\]/);
  assert.match(compose, /cap_add: \[SETUID, SETGID, KILL\]/, 'KILL: the orchestrator must be able to stop the two users\' processes');
  assert.doesNotMatch(compose.split('\n').filter((l) => !/^\s*#/.test(l)).join('\n'), /CHOWN|DAC_|SYS_|NET_/);
  const ci = read(repo, '.github', 'workflows', 'newsroom-runner.yml');
  const runs = ci.split('\n').filter((l) => /docker run/.test(l));
  assert.equal(runs.length, 3);
  for (const l of runs) assert.match(l, /--cap-drop ALL --cap-add SETUID --cap-add SETGID --cap-add KILL /, 'CI runs the image with the same capabilities');
  assert.equal(runs.filter((l) => /--cap-add CHOWN/.test(l)).length, 1, 'CHOWN only for the end-to-end test\'s own folder layout');
  // An init process reaps what the runner stops (without one, stopped processes stay as zombies that look alive; the
  // end-to-end test failed that way in CI on 2026-12-12), in the real container and in every CI container.
  assert.match(compose, /^\s+init: true$/m);
  for (const l of runs) assert.match(l, /docker run (--rm |-d )--init /, 'CI runs the image with an init process, as docker-compose.yml does');
  assert.match(compose, /no-new-privileges:true/);
  assert.match(compose, /mem_limit: 3g/);
  const settings = compose.split('\n').filter((l) => !/^\s*#/.test(l)).join('\n');
  assert.doesNotMatch(settings, /docker\.sock|privileged|network_mode|coolify|ports:/i);
  assert.match(compose, /source: \/root\/newsroom-runner\/secrets\n\s+target: \/run\/newsroom-secrets\n\s+read_only: true\n\s+bind:\n\s+create_host_path: false/);
  // Max subscription only: no Claude credential in the compose settings, none in CI but a made-up subscription token.
  assert.doesNotMatch(settings, /ANTHROPIC|CLAUDE_CODE_OAUTH_TOKEN|anthropic_api_key/);
  assert.doesNotMatch(ci, /anthropic_api_key|ANTHROPIC_API_KEY|sk-ant-api/);
  assert.match(ci, /sk-ant-oat01-ci-test-value-not-a-real-token-x+' \| sudo tee \/tmp\/nm-ci\/secrets\/claude_oauth_token/);
  assert.doesNotMatch(read(plugin, 'runner', 'run-settings.json'), /apiKeyHelper|ANTHROPIC/);
  const ignore = read(repo, 'deploy', 'newsroom-runner', 'Dockerfile.dockerignore');
  assert.match(ignore, /^\*$/m);
  assert.match(ignore, /^newsroom-plugin\/tests$/m);
  const js = read(plugin, 'runner', 'linux', 'newsroom-run.mjs');
  assert.doesNotMatch(js, /'--bare'|"--bare"|dangerously/);
  assert.doesNotMatch(js, /shell:\s*true/);
});

const bash = ['bash'].find((b) => spawnSync(b, ['-c', 'command -v jq'], { encoding: 'utf8' }).status === 0);
test('SR-16: the health-watch check prints stable problem lines and nothing when all is well', { skip: !bash && 'bash with jq not available' }, () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-status-'));
  const script = path.join(repo, 'deploy', 'newsroom-runner', 'newsroom-runner-checks');
  const now = 1765540000;
  const run = () => spawnSync(bash, [script], { encoding: 'utf8', env: { ...process.env, NEWSROOM_STATUS_DIR: dir, NEWSROOM_CHECK_NOW: String(now) } }).stdout;
  const w = (f, o) => fs.writeFileSync(path.join(dir, f), JSON.stringify(o));
  w('scheduler.json', { heartbeat_epoch: now - 30, enabled: true, enabled_since_epoch: now - 3600, desks_scheduled: [{ desk: 'main', at: '07:00' }] });
  w('desk-main.json', { desk: 'main', date: DATE, result: 'ok', problems: [], started_epoch: now - 7200, ended_epoch: now - 3600 });
  assert.equal(run(), '');
  w('desk-main.json', { desk: 'main', date: DATE, result: 'failed', problems: ['Claude sign-in refused (subscription token): the owner renews the token on the server (OWNER-STEPS.md)', 'RUNNER STEP FAILED: publish (exit 1)'], started_epoch: now - 7200, ended_epoch: now - 3600 });
  assert.equal(run(), `newsroom main desk (${DATE}): Claude sign-in refused (subscription token): the owner renews the token on the server (OWNER-STEPS.md)\nnewsroom main desk (${DATE}): RUNNER STEP FAILED: publish (exit 1)\n`);
  w('desk-main.json', { desk: 'main', date: DATE, problems: ['old'], started_epoch: now - 30 * 3600, ended_epoch: now - 27 * 3600 });
  assert.equal(run(), '', 'problems older than 26 hours are dropped');
  w('scheduler.json', { heartbeat_epoch: now - 1000, enabled: true, enabled_since_epoch: now - 30 * 3600, desks_scheduled: [{ desk: 'main', at: '07:00' }] });
  assert.equal(run(), 'newsroom runner: the scheduler has not reported for over 15 minutes (is the newsroom-runner container running?)\nnewsroom main desk: no run started in the last 26 hours\n');
  w('scheduler.json', { heartbeat_epoch: now - 1000, enabled: false });
  assert.equal(run(), '', 'switched off by the owner: no alerts about missing runs');
  w('scheduler.json', { heartbeat_epoch: now - 30, enabled: false, credential_problem: 'nothing is started: ANTHROPIC_API_KEY is set in the runner\'s environment.' });
  assert.equal(run(), 'newsroom runner: nothing is started: ANTHROPIC_API_KEY is set in the runner\'s environment.\n', 'pay-per-use access is an alert even when switched off');
});

// ---- review of 2026-12-12: stopping children, time limit, failures that must alert, retries, interrupted runs ----

test('SR-17: an AI stage that fails (time limit, out of memory, crash) raises an alert and the run goes on', async () => {
  const s = setup();
  const { exec, calls } = fakeExec({ lists: FULL_LISTS, stageOut: { research: { code: 137, out: '' }, verify: { code: 124, out: '[stopped by the runner after 240 minutes]' } } });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 0, 'as on the PC, one failed stage does not end the run');
  assert.deepEqual(calls.map((c) => `${c.kind}:${c.step}`), EXPECTED);
  assert.ok(r.problems.includes('AI STAGE FAILED: research (exit 137, killed (out of memory?))'), r.problems.join('\n'));
  assert.ok(r.problems.includes('AI STAGE FAILED: verify (exit 124, stopped at its time limit)'), r.problems.join('\n'));
  assert.equal(r.problems.filter((p) => /verify/.test(p)).length, 1, 'the same failure of several packages is one alert line');
  assert.equal(r.result, 'ok-with-problems');
  assert.match(fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8'), /!!!! AI STAGE FAILED: research \(exit 137/);
});

test('SR-17: a run that produced no story at all although the desk had room raises an alert; a full desk does not', async () => {
  const nothing = (statusJson) => {
    const f = fakeExec({ statusJson });
    const exec = async (cmd, args, opts) => (opts.kind === 'runner' && args[1] === 'report' ? { code: 0, out: '0 published, 0 not published\n' } : f.exec(cmd, args, opts));
    return exec;
  };
  const r = await runDesk({ ...setup(), exec: nothing({ desk: { remaining_today: 5 } }) });
  assert.equal(r.summary, '0 published, 0 not published');
  assert.deepEqual(r.problems, ['the run produced no stories at all (0 published, 0 not published) although the desk had room today']);
  assert.equal(r.result, 'ok-with-problems');
  const full = await runDesk({ ...setup(), exec: nothing({ desk: { remaining_today: 0 } }) });
  assert.deepEqual(full.problems, [], 'the daily limit was already reached: nothing to publish is normal');
  assert.equal(deskRoom('/nonexistent'), null);
});

test('SR-18: a preflight that fails during a short outage is tried again; a refused key is not', async () => {
  const s = setup();
  let fails = 2;
  const f = fakeExec({ lists: FULL_LISTS });
  const exec = async (cmd, args, opts) => {
    if (opts.kind === 'runner' && args[1] === 'preflight' && fails > 0) { fails--; f.calls.push({ kind: 'runner', step: 'preflight' }); return { code: 1, out: 'runner error: status check failed: server_error (502)\n' }; }
    return f.exec(cmd, args, opts);
  };
  const r = await runDesk({ ...s, exec, preflightRetryMs: [5, 5, 5] });
  assert.equal(r.exit, 0);
  assert.deepEqual(r.problems, [], 'recovered: no alert');
  assert.equal(f.calls.filter((c) => c.step === 'preflight').length, 3);
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /preflight failed \(exit 1\); trying again in 0 minutes \(attempt 2 of 4\)/);
  assert.match(log, /preflight worked on attempt 3/);
  // Still failing after the last retry: the run fails, with one clear alert.
  const down = fakeExec({ preflight: { code: 1, out: 'runner error: status check failed: network error\n' } });
  const r2 = await runDesk({ ...setup(), exec: down.exec, preflightRetryMs: [5, 5] });
  assert.equal(r2.exit, 1);
  assert.equal(down.calls.filter((c) => c.step === 'preflight').length, 3);
  assert.deepEqual(r2.problems, ['RUNNER STEP FAILED: preflight (exit 1)', 'run failed: preflight failed']);
  // A refused key: no retry.
  const refused = fakeExec({ preflight: { code: 1, out: 'runner error: status check failed: unauthenticated\n' } });
  const r3 = await runDesk({ ...setup(), exec: refused.exec, preflightRetryMs: [5, 5] });
  assert.equal(refused.calls.filter((c) => c.step === 'preflight').length, 1);
  assert.ok(r3.problems.some((p) => /a newsroom key has expired or was revoked/.test(p)));
});

// A fake exec whose steps end only when the runner's stop signal fires (like a hung claude), for the named steps.
function hangingExec(hang, { stillRunning = false } = {}) {
  const f = fakeExec({ lists: FULL_LISTS });
  const exec = (cmd, args, opts) => {
    const step = opts.kind === 'runner' ? args[1] : /^\/naija-mirror-newsroom:([a-z-]+)/.exec(args[args.indexOf('-p') + 1])?.[1];
    if (!hang.includes(step)) return f.exec(cmd, args, opts);
    f.calls.push({ kind: opts.kind, step, signalled: !!opts.signal });
    return new Promise((resolve) => {
      const end = () => resolve(stillRunning ? { code: 125, out: '[the runner could not stop it]', stillRunning: true } : { code: 128, out: '[stopped by the runner: the run is ending]' });
      if (opts.signal?.aborted) end(); else opts.signal?.addEventListener('abort', end, { once: true });
    });
  };
  return { exec, calls: f.calls };
}

test('SR-19: the 23-hour time limit stops the step going, starts nothing new, still withdraws and reports', async () => {
  const s = setup();
  const { exec, calls } = hangingExec(['research']);
  const r = await runDesk({ ...s, exec, maxRunMs: 50 });
  assert.equal(r.exit, 1);
  assert.deepEqual(calls.map((c) => `${c.kind}:${c.step}`), ['runner:preflight', 'stage:research', 'runner:withdraw', 'runner:report']);
  assert.ok(r.problems.includes('run stopped at its 0-hour time limit'), r.problems.join('\n'));
  assert.ok(r.problems.some((p) => /run failed: the run reached its 0-hour time limit/.test(p)));
  assert.ok(!r.problems.some((p) => /AI STAGE FAILED/.test(p)), 'the stop itself is not reported as a stage failure');
  assert.equal(DEFAULTS.maxRunMs, 23 * 3600 * 1000, 'as the PC task and the beat watchdog');
  assert.equal(DEFAULTS.preflightRetryMs.reduce((a, b) => a + b, 0), 62 * 60 * 1000, 'preflight retries for about an hour');
});

test('SR-19: the container stopping ends the step going; withdraw and report still run', async () => {
  const s = setup();
  const controller = new AbortController();
  const { exec, calls } = hangingExec(['publish']);
  const p = runDesk({ ...s, exec, signal: controller.signal });
  await new Promise((resolve) => setTimeout(resolve, 100));
  controller.abort();
  const r = await p;
  assert.equal(r.exit, 1);
  const steps = calls.map((c) => `${c.kind}:${c.step}`);
  assert.deepEqual(steps.slice(-3), ['runner:publish', 'runner:withdraw', 'runner:report']);
  assert.ok(r.problems.some((p2) => /run failed: the container is shutting down/.test(p2)));
});

test('SR-20: a step that cannot be stopped: nothing else runs beside it, not even withdraw, and the owner is told', async () => {
  const s = setup();
  const { exec, calls } = hangingExec(['publish'], { stillRunning: true });
  const r = await runDesk({ ...s, exec, maxRunMs: 50 });
  assert.equal(r.exit, 1);
  assert.equal(calls.at(-1).step, 'publish', 'withdraw and report were not started');
  assert.ok(r.problems.some((p) => /runner step publish could not be stopped .* restart the newsroom-runner container/.test(p)), r.problems.join('\n'));
  assert.match(fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8'), /withdraw and report are NOT run beside it/);
});

test('SR-21: runProcess really ends a child that ignores SIGTERM, and on Linux the processes it started too', async () => {
  // A child that ignores SIGTERM and starts a grandchild in its own process group; it prints the grandchild's pid.
  const code = "const {spawn}=require('child_process');process.on('SIGTERM',()=>{});const g=spawn(process.execPath,['-e','process.on(\"SIGTERM\",()=>{});setInterval(()=>{},1000)'],{stdio:'ignore'});console.log('grandchild '+g.pid);setInterval(()=>{},1000)";
  let child = null;
  const t0 = Date.now();
  const r = await runProcess(process.execPath, ['-e', code], { env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot }, timeoutMs: 800, killGraceMs: 400, track: (c) => { if (c) child = c; } });
  assert.equal(r.code, 124);
  assert.ok(!r.stillRunning);
  assert.match(r.out, /\[stopped by the runner after 0 minutes\]/);
  assert.ok(Date.now() - t0 < 10000);
  const gone = async (pid) => {
    for (let i = 0; i < 40; i++) { try { process.kill(pid, 0); } catch (e) { if (e.code === 'ESRCH') return true; } await new Promise((res) => setTimeout(res, 50)); }
    return false;
  };
  assert.ok(await gone(child.pid), 'the child has ended');
  const g = Number(/grandchild (\d+)/.exec(r.out)?.[1]);
  if (process.platform !== 'win32') assert.ok(g && await gone(g), 'the grandchild in its process group has ended too');
  else if (g) { try { process.kill(g); } catch { /* already gone */ } }
  // An abort signal stops it the same way.
  const c2 = new AbortController();
  setTimeout(() => c2.abort(), 200);
  const r2 = await runProcess(process.execPath, ['-e', 'setInterval(()=>{},1000)'], { env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot }, signal: c2.signal, killGraceMs: 400 });
  assert.match(r2.out, /stopped by the runner: the run is ending/);
  // A child that may not be signalled is reported as still running, never as ended.
  assert.equal(signalChild({ pid: undefined, exitCode: null, kill: () => { const e = new Error('kill EPERM'); e.code = 'EPERM'; throw e; } }, 'SIGTERM'), 'denied');
  assert.equal(signalChild(null, 'SIGTERM'), 'stopped');
});

test('SR-22: finish-only run (after an interrupted run): only withdraw and report, and an alert', async () => {
  const s = setup();
  const runner = path.join(s.dataRoot, 'desks', 'main', 'run', DATE, 'runner');
  fs.mkdirSync(runner, { recursive: true });
  fs.writeFileSync(path.join(runner, 'state.json'), '{"packages":{}}');
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec, finish: true });
  assert.equal(r.exit, 0);
  assert.equal(r.result, 'finish-only');
  assert.deepEqual(calls.map((c) => c.step), ['withdraw', 'report']);
  assert.deepEqual(r.problems, [`the run of ${DATE} was interrupted before it ended; its unpublished stories were taken back (see the run log)`]);
  assert.equal(parseArgs(['--finish', '--date', DATE], {}).finish, true);
  assert.equal(parseArgs(['--date', DATE], {}).finish, false);
});

test('SR-23: the scheduler marks a run that ended without its final status, and picks the ones to finish', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-int-'));
  const statusDir = path.join(root, 'status');
  fs.mkdirSync(statusDir);
  const w = (desk, o) => fs.writeFileSync(path.join(statusDir, `desk-${desk}.json`), JSON.stringify(o));
  w('main', { desk: 'main', date: DATE, result: 'running', problems: [], started_epoch: 1 });
  const prev = markInterrupted(statusDir, 'main', { date: DATE, how: 'stopped by signal SIGKILL' });
  assert.equal(prev.result, 'running');
  const now = JSON.parse(fs.readFileSync(path.join(statusDir, 'desk-main.json'), 'utf8'));
  assert.equal(now.result, 'interrupted');
  assert.deepEqual(now.problems, [`the main desk run of ${DATE} stopped before it finished (stopped by signal SIGKILL)`]);
  assert.ok(now.ended_epoch > 0, 'ended: the 26-hour window of the health check starts');
  assert.equal(markInterrupted(statusDir, 'main', { date: DATE, how: 'x' }), null, 'only a status that still says running');
  w('igbo', { desk: 'igbo', date: DATE, result: 'failed', problems: ['run failed: x'] });
  assert.equal(markInterrupted(statusDir, 'igbo', { date: DATE, how: 'exit 1' }), null, 'a final status written by the run is kept');
  w('asia', { desk: 'asia', date: '2026-12-11', result: 'running' });
  assert.equal(markInterrupted(statusDir, 'asia', { date: DATE, how: 'exit 1' }), null, 'another day\'s run is not touched');
  // Finish-only runs: today or yesterday, and only where the run left a runner state.
  const dataRoot = path.join(root, 'data');
  for (const [desk, date] of [['main', DATE], ['nigeria', '2026-12-11']]) {
    const d = path.join(dataRoot, 'desks', ...(desk === 'main' ? ['main'] : ['beats', desk]), 'run', date, 'runner');
    fs.mkdirSync(d, { recursive: true });
    fs.writeFileSync(path.join(d, 'state.json'), '{}');
  }
  const picked = finishCandidates(dataRoot, [{ desk: 'main', date: DATE }, { desk: 'nigeria', date: '2026-12-11' }, { desk: 'igbo', date: DATE }, { desk: 'main', date: '2026-12-01' }, { desk: 'mars', date: DATE }], DATE);
  assert.deepEqual(picked, [{ desk: 'main', date: DATE }, { desk: 'nigeria', date: '2026-12-11' }]);
});

// ---- security review of 2026-12-12: finding 1 (runner state writable by the stage) and finding 2 (root following
// links in folders the stage could write). Platform-independent checks use a pretend lstat with Linux owners and modes;
// the Linux-only tests use the real file system (and run as the real separate users in server-runner-e2e.test.mjs).

const IDS = { runnerUid: 10001, stageUid: 10002, gid: 10000 };
// A pretend file system: path -> { kind: 'dir'|'file'|'link', uid, mode }.
function fakeFs(entries) {
  const norm = (p) => path.normalize(p);
  const map = new Map(Object.entries(entries).map(([p, v]) => [norm(p), v]));
  const lstat = (p) => {
    const e = map.get(norm(p));
    if (!e) { const err = new Error('ENOENT'); err.code = 'ENOENT'; throw err; }
    return { isSymbolicLink: () => e.kind === 'link', isDirectory: () => e.kind === 'dir', isFile: () => e.kind === 'file', uid: e.uid, mode: e.mode };
  };
  const readdir = (p) => [...map.keys()].filter((k) => path.dirname(k) === norm(p)).map((k) => path.basename(k));
  return { lstat, readdir };
}
const ROOT = '/data';
const goodLayout = () => ({
  [ROOT]: { kind: 'dir', uid: 0, mode: 0o755 }, [`${ROOT}/desks`]: { kind: 'dir', uid: 0, mode: 0o755 },
  [`${ROOT}/desks/main`]: { kind: 'dir', uid: 0, mode: 0o755 }, [`${ROOT}/desks/main/run`]: { kind: 'dir', uid: 10001, mode: 0o755 },
  [`${ROOT}/desks/main/NEWSROOM-LOG.md`]: { kind: 'file', uid: 10001, mode: 0o644 },
  [`${ROOT}/desks/main/newsroom-runs.log`]: { kind: 'file', uid: 0, mode: 0o644 }, [`${ROOT}/desks/main/NEWSROOM.md`]: { kind: 'file', uid: 0, mode: 0o644 },
});

test('SEC-2a: the desk layout check refuses links, wrong owners and folders others can write', () => {
  const check = (over) => deskLayoutProblems({ dataRoot: ROOT, ids: IDS, strict: true, me: 0, lstat: fakeFs({ ...goodLayout(), ...over }).lstat });
  assert.deepEqual(check({}), [], 'the image\'s layout passes');
  assert.match(check({ [`${ROOT}/desks/main`]: { kind: 'link' } }).join(), /desks[\\/]main is a symbolic link/);
  assert.match(check({ [`${ROOT}/desks/main`]: { kind: 'dir', uid: 0, mode: 0o3775 } }).join(), /can be written by other users \(mode 3775\)/, 'the old shared desk (3775) is refused');
  assert.match(check({ [`${ROOT}/desks/main`]: { kind: 'dir', uid: 10002, mode: 0o755 } }).join(), /belongs to user 10002, not 0/);
  assert.match(check({ [`${ROOT}/desks`]: { kind: 'dir', uid: 0, mode: 0o777 } }).join(), /desks can be written by other users/);
  assert.match(check({ [`${ROOT}/desks/main/run`]: { kind: 'dir', uid: 10002, mode: 0o755 } }).join(), /run belongs to user 10002, not 10001/);
  assert.match(check({ [`${ROOT}/desks/main/run`]: { kind: 'dir', uid: 10001, mode: 0o775 } }).join(), /run can be written by other users/);
  assert.match(check({ [`${ROOT}/desks/main/newsroom-runs.log`]: { kind: 'link' } }).join(), /newsroom-runs\.log is a symbolic link/);
  assert.match(check({ [`${ROOT}/desks/main/NEWSROOM.md`]: { kind: 'link' } }).join(), /NEWSROOM\.md is a symbolic link/);
  assert.match(check({ [`${ROOT}/desks/main/NEWSROOM-LOG.md`]: { kind: 'file', uid: 10002, mode: 0o644 } }).join(), /NEWSROOM-LOG\.md belongs to user 10002/);
  const noLog = goodLayout(); delete noLog[`${ROOT}/desks/main/NEWSROOM-LOG.md`];
  assert.match(deskLayoutProblems({ dataRoot: ROOT, ids: IDS, strict: true, me: 0, lstat: fakeFs(noLog).lstat }).join(), /NEWSROOM-LOG\.md is missing/, 'in the container the image makes it');
  assert.match(check({ [`${ROOT}/desks/main/.claude`]: { kind: 'dir', uid: 0, mode: 0o755 } }).join(), /Claude project settings in the desk are not allowed/);
  // A beat desk: desks/beats is checked too.
  const beat = { ...goodLayout(), [`${ROOT}/desks/beats`]: { kind: 'link' } };
  assert.match(deskLayoutProblems({ dataRoot: ROOT, beat: 'igbo', ids: IDS, strict: true, me: 0, lstat: fakeFs(beat).lstat }).join(), /beats is a symbolic link/);
  // Without the Linux checks (Windows) links are still refused.
  assert.equal(pathProblem('/x', { strict: false, lstat: fakeFs({ '/x': { kind: 'link' } }).lstat }), '/x is a symbolic link');
  assert.equal(pathProblem('/x', { strict: false, lstat: fakeFs({ '/x': { kind: 'dir', uid: 5, mode: 0o777 } }).lstat }), null);
});

test('SEC-1a: runner state that the stage user owns or the work group may write is refused; old stage files kept aside are not state', () => {
  const run = '/d/run/2026-12-12';
  const base = {
    [`${run}/runner`]: { kind: 'dir', uid: 10001, mode: 0o755 }, [`${run}/runner/state.json`]: { kind: 'file', uid: 10001, mode: 0o644 },
    [`${run}/runner/prepared`]: { kind: 'dir', uid: 10001, mode: 0o755 }, [`${run}/runner/prepared/pkg-c1.json`]: { kind: 'file', uid: 10001, mode: 0o644 },
    [`${run}/submitted`]: { kind: 'dir', uid: 10001, mode: 0o755 }, [`${run}/checks`]: { kind: 'dir', uid: 10001, mode: 0o755 },
    [`${run}/runner/earlier`]: { kind: 'dir', uid: 10001, mode: 0o755 }, [`${run}/runner/earlier/work`]: { kind: 'dir', uid: 10001, mode: 0o770 },
    [`${run}/runner/earlier/work/pkg-c1.json`]: { kind: 'file', uid: 10002, mode: 0o660 },
    [`${run}/work`]: { kind: 'dir', uid: 10001, mode: 0o770 }, [`${run}/work/pkg-c1.json`]: { kind: 'file', uid: 10002, mode: 0o660 },
  };
  const check = (over) => { const f = fakeFs({ ...base, ...over }); return runnerStateProblems(run, { ids: IDS, strict: true, lstat: f.lstat, readdir: f.readdir }); };
  assert.deepEqual(check({}), [], 'the stage\'s own work folder and archived stage files are not runner state');
  assert.match(check({ [`${run}/runner/state.json`]: { kind: 'file', uid: 10001, mode: 0o664 } }).join(), /state\.json can be written by the work group or others \(mode 664\)/, 'umask 002 (the old setting) is refused');
  assert.match(check({ [`${run}/runner/prepared`]: { kind: 'dir', uid: 10001, mode: 0o3775 } }).join(), /prepared can be written/);
  assert.match(check({ [`${run}/submitted/pkg-c1.json`]: { kind: 'file', uid: 10002, mode: 0o644 } }).join(), /pkg-c1\.json belongs to the AI stage user/);
  assert.match(check({ [`${run}/runner/state.json`]: { kind: 'link' } }).join(), /state\.json is a symbolic link/);
});

test('SEC-1b/2b: the stage write folder helper and the write probe are what runDesk runs as the separate users', () => {
  const t = stageMustNotWrite('/v/desks/main', '/v/desks/main/run/2026-12-12');
  for (const p of ['/v/desks/main', '/v/desks/main/run', '/v/desks/main/newsroom-runs.log', '/v/desks/main/NEWSROOM.md', '/v/desks/main/NEWSROOM-LOG.md']) assert.ok(t.includes(path.join(p)) || t.includes(p), p);
  assert.ok(t.some((p) => /runner[\\/]state\.json$/.test(p)) && t.some((p) => /submitted$/.test(p)));
  // The probe really exits 3 when this user can write a target, 0 when it cannot reach anything.
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-probe-'));
  const probe = (...targets) => spawnSync(process.execPath, ['-e', WRITE_PROBE, ...targets], { encoding: 'utf8' }).status;
  assert.equal(probe(dir), 3, 'a folder this user may write is reported');
  assert.equal(probe(path.join(dir, 'missing')), 0, 'a missing path is not a problem');
  assert.deepEqual(fs.readdirSync(dir), [], 'the probe leaves nothing behind');
});

// A link to a folder: a junction on Windows (no admin needed), a symbolic link elsewhere.
const linkDir = (target, link) => fs.symlinkSync(target, link, process.platform === 'win32' ? 'junction' : 'dir');

test('SEC-2c: a desk folder that is a link is refused before anything is written through it', async () => {
  const s = setup();
  const outside = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-'));
  fs.mkdirSync(path.join(s.dataRoot, 'desks'), { recursive: true });
  linkDir(outside, path.join(s.dataRoot, 'desks', 'main'));
  const errs = [];
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec, stderr: (t) => errs.push(t) });
  assert.equal(r.exit, 2);
  assert.equal(calls.length, 0);
  assert.match(errs.join('\n'), /desks[\\/]main is a symbolic link/);
  assert.deepEqual(fs.readdirSync(outside), [], 'no log, no NEWSROOM.md, no run folder in the link\'s target');
});

test('SEC-2d: the stage\'s write folder is never made through a link planted on the way', async () => {
  const s = setup();
  const outside = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-'));
  const runDir = path.join(s.dataRoot, 'desks', 'main', 'run', DATE);
  // After the runner listed the packages to verify, run/<date>/verify is swapped for a link to a folder elsewhere.
  const { exec, calls } = fakeExec({ lists: FULL_LISTS, onCall: (c) => { if (c.step === 'to-verify') { fs.rmSync(path.join(runDir, 'verify'), { recursive: true, force: true }); linkDir(outside, path.join(runDir, 'verify')); } } });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /write folder cannot be made safely: .*verify is a symbolic link/.test(p)), r.problems.join('\n'));
  assert.deepEqual(fs.readdirSync(outside), [], 'nothing was made in the link\'s target');
  assert.ok(!calls.some((c) => c.kind === 'stage' && c.step === 'verify'), 'the verify stage did not start');
  assert.deepEqual(calls.slice(-2).map((c) => c.step), ['withdraw', 'report'], 'unpublished stories are still taken back');
});

const fileLinksWork = (() => {
  try {
    const d = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-ln-'));
    fs.writeFileSync(path.join(d, 't'), ''); fs.symlinkSync(path.join(d, 't'), path.join(d, 'l')); return true;
  } catch { return false; }
})();

test('SEC-2e: root\'s log and NEWSROOM.md are never written through a link', { skip: !fileLinksWork && 'this machine cannot make file links without admin rights' }, async () => {
  const outside = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-')), 'precious.txt');
  fs.writeFileSync(outside, 'precious\n');
  // The log: appendNoFollow refuses, and runDesk refuses a desk whose log is a link.
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-desk-'));
  fs.symlinkSync(outside, path.join(dir, 'newsroom-runs.log'));
  assert.throws(() => appendNoFollow(path.join(dir, 'newsroom-runs.log'), 'x\n'));
  assert.equal(fs.readFileSync(outside, 'utf8'), 'precious\n');
  const s = setup();
  const desk = path.join(s.dataRoot, 'desks', 'main');
  fs.mkdirSync(path.join(desk, 'run'), { recursive: true });
  fs.symlinkSync(outside, path.join(desk, 'newsroom-runs.log'));
  const r = await runDesk({ ...s, exec: fakeExec().exec });
  assert.equal(r.exit, 2);
  assert.match(r.problems.join(), /newsroom-runs\.log is a symbolic link/);
  assert.equal(fs.readFileSync(outside, 'utf8'), 'precious\n', 'the link\'s target is unchanged');
  // NEWSROOM.md: a new copy replaces a link instead of writing through it.
  const src = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'nm-src-')), 'NEWSROOM.md');
  fs.writeFileSync(src, '# instructions\n');
  fs.symlinkSync(outside, path.join(dir, 'NEWSROOM.md'));
  installCopy(src, dir, 'NEWSROOM.md');
  assert.equal(fs.lstatSync(path.join(dir, 'NEWSROOM.md')).isSymbolicLink(), false);
  assert.equal(fs.readFileSync(path.join(dir, 'NEWSROOM.md'), 'utf8'), '# instructions\n');
  assert.equal(fs.readFileSync(outside, 'utf8'), 'precious\n');
});

const linux = process.platform !== 'win32' && typeof process.getuid === 'function';

test('SEC-1c: folders and files are made so that only their owner may write them; the stage folder is 0770 during the stage and closed after it (Linux)', { skip: !linux && 'file modes are a Linux check' }, async () => {
  const s = setup();
  const modesSeen = {};
  const { exec } = fakeExec({ lists: FULL_LISTS, onCall: (c) => {
    if (c.kind !== 'stage') return;
    modesSeen[c.env.NM_WRITE_ROOT] = fs.lstatSync(c.env.NM_WRITE_ROOT).mode & 0o7777;
    fs.writeFileSync(path.join(c.env.NM_WRITE_ROOT, `out-${c.step}.json`), '{}', { mode: 0o660 });
  } });
  const r = await runDesk({ ...s, exec, strictPermissions: true });
  assert.equal(r.exit, 0, r.problems.join('\n'));
  const desk = path.join(s.dataRoot, 'desks', 'main');
  const mode = (p) => fs.lstatSync(p).mode & 0o7777;
  assert.equal(mode(desk), 0o755, 'the desk: owner only (was 3775)');
  assert.equal(mode(path.join(desk, 'run')), 0o755);
  for (const f of ['newsroom-runs.log', 'NEWSROOM.md']) assert.equal(mode(path.join(desk, f)), 0o644, f);
  assert.equal(mode(path.join(desk, 'run', DATE, 'runner', 'state.json')) & 0o022, 0, 'runner state: no group or other write (was umask 002)');
  assert.equal(modesSeen[path.join(desk, 'run', DATE, 'work')], 0o770, 'the stage write folder during the stage: owner and work group');
  assert.equal(modesSeen[path.join(desk, 'run', DATE, 'verify', 'c1')], 0o770);
  // After each stage its folder is taken back: closed, and its files the runner's with no group write.
  for (const f of ['work', path.join('verify', 'c1'), path.join('verify', 'c2'), 'corrections']) assert.equal(mode(path.join(desk, 'run', DATE, f)), 0o755, f);
  assert.equal(mode(path.join(desk, 'run', DATE, 'work', 'out-research.json')), 0o644);
  assert.equal(mode(path.join(desk, 'run', DATE, 'verify', 'c1', 'out-verify.json')), 0o644);
  assert.equal(mode(path.join(desk, 'run', DATE, 'verify')), 0o755, 'the folder above it stays the runner\'s');
});

test('SEC-1d: runner state the work group could change stops the run before the next runner step (Linux)', { skip: !linux && 'file modes are a Linux check' }, async () => {
  const s = setup();
  const state = path.join(s.dataRoot, 'desks', 'main', 'run', DATE, 'runner', 'state.json');
  const { exec, calls } = fakeExec({ lists: FULL_LISTS, onCall: (c) => { if (c.kind === 'stage' && c.step === 'research') fs.chmodSync(state, 0o664); } });
  const r = await runDesk({ ...s, exec, strictPermissions: true });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /runner state could be changed by another user .*state\.json can be written/.test(p)), r.problems.join('\n'));
  assert.ok(!calls.some((c) => c.step === 'prepare' || c.step === 'submit'), 'no runner step trusted the state');
  // Review of 2026-12-12: not even withdraw (research key) or report run on the state that was just refused.
  assert.ok(!calls.some((c) => c.step === 'withdraw' || c.step === 'report'), calls.map((c) => c.step).join());
  assert.ok(r.problems.some((p) => /unpublished stories were NOT taken back: the runner state could have been changed/.test(p)), r.problems.join('\n'));
});

test('SEC-1e: runProcess gives the child its own file mask and puts the runner\'s back (Linux)', { skip: !linux && 'file modes are a Linux check' }, async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-umask-'));
  const before = process.umask(0o022); process.umask(before);
  for (const [mask, expected] of [[0o022, 0o644], [0o007, 0o660]]) {
    const f = path.join(dir, `f-${mask.toString(8)}`);
    const r = await runProcess(process.execPath, ['-e', `require('fs').writeFileSync(${JSON.stringify(f)},'x')`], { env: { PATH: process.env.PATH }, umask: mask, timeoutMs: 30000 });
    assert.equal(r.code, 0, r.out);
    assert.equal(fs.statSync(f).mode & 0o777, expected);
    const now = process.umask(0o022); process.umask(now);
    assert.equal(now, before, 'the runner\'s own mask is unchanged');
  }
});

test('SR-24: the clock starts nothing while an API key is in its environment, and says so in its heartbeat', async () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-sched-'));
  const dirs = { NM_DATA_ROOT: path.join(root, 'data'), NM_CONFIG_DIR: path.join(root, 'config'), NM_STATUS_DIR: path.join(root, 'status'), NM_SECRETS_DIR: secretsDir() };
  fs.mkdirSync(dirs.NM_CONFIG_DIR);
  // Switched on, and a run of the main desk asked for by hand: neither may start.
  fs.mkdirSync(path.join(dirs.NM_DATA_ROOT, 'state', 'requests'), { recursive: true });
  fs.writeFileSync(path.join(dirs.NM_DATA_ROOT, 'state', 'scheduler-enabled'), new Date().toISOString() + '\n');
  fs.writeFileSync(path.join(dirs.NM_DATA_ROOT, 'state', 'requests', 'main.request'), 'x\n');
  const { spawn } = await import('node:child_process');
  const child = spawn(process.execPath, [path.join(plugin, 'runner', 'linux', 'scheduler.mjs'), 'daemon'], { env: { ...cleanEnv(), ...dirs, ANTHROPIC_API_KEY: API_KEY }, stdio: ['ignore', 'pipe', 'pipe'] });
  let out = '';
  child.stdout.on('data', (b) => { out += b; });
  const hb = path.join(dirs.NM_STATUS_DIR, 'scheduler.json');
  try {
    for (let i = 0; i < 100 && !fs.existsSync(hb); i++) await new Promise((r) => setTimeout(r, 100));
    const beat = JSON.parse(fs.readFileSync(hb, 'utf8'));
    assert.match(beat.credential_problem, /^nothing is started: ANTHROPIC_API_KEY is set in the runner's environment/);
    assert.deepEqual(beat.running, []);
    assert.ok(fs.existsSync(path.join(dirs.NM_DATA_ROOT, 'state', 'requests', 'main.request')), 'the hand request waits');
    assert.ok(!out.includes('starting the'), out);
    assert.ok(!out.includes(API_KEY) && !fs.readFileSync(hb, 'utf8').includes(API_KEY), 'the value is never printed');
  } finally { child.kill('SIGTERM'); }
});

// ---- security review of 2026-12-12, second round: a stage could write every earlier stage's folder (all stages run as
// one user and own their files); final steps ran on refused state; root followed links reading status.json; API key
// file detection by name; untested isolation failure paths.

const runCli = (...args) => spawnSync(process.execPath, [STAGE_FOLDER, ...args], { encoding: 'utf8' });

test('SEC-3a: stage-folder open makes the folder one level at a time and refuses links, files and bad names on the way', () => {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-sf-'));
  fs.mkdirSync(path.join(desk, 'run'));
  assert.equal(runCli('open', desk, 'run', DATE, 'verify', 'c1').status, 0);
  assert.ok(fs.lstatSync(path.join(desk, 'run', DATE, 'verify', 'c1')).isDirectory());
  if (linux) {
    assert.equal(fs.lstatSync(path.join(desk, 'run', DATE, 'verify', 'c1')).mode & 0o7777, 0o770, 'only the last folder is opened');
    assert.equal(fs.lstatSync(path.join(desk, 'run', DATE, 'verify')).mode & 0o7777, 0o755);
  }
  // A link planted on the way: exit 3, nothing made in its target.
  const outside = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-'));
  linkDir(outside, path.join(desk, 'run', DATE, 'verify-r2'));
  const r = runCli('open', desk, 'run', DATE, 'verify-r2', 'c1');
  assert.equal(r.status, 3, r.stderr);
  assert.match(r.stderr, /verify-r2 is a symbolic link/);
  assert.deepEqual(fs.readdirSync(outside), []);
  // A file where a folder should be: exit 3. A bad name: exit 2. No folder at all: exit 2.
  fs.writeFileSync(path.join(desk, 'run', DATE, 'corrections'), 'x');
  assert.equal(runCli('open', desk, 'run', DATE, 'corrections').status, 3);
  assert.equal(runCli('open', desk, 'run', '..', 'x').status, 2);
  assert.equal(runCli('open', desk).status, 2);
  assert.equal(runCli('nonsense', desk, 'run').status, 2);
  assert.throws(() => openStageFolder(desk, ['run', 'a/b']), (e) => e.exitCode === 2);
});

test('SEC-3b: stage-folder seal turns the stage\'s output into the runner\'s own copies, drops links without following them, and closes the folder', () => {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-sf-'));
  fs.mkdirSync(path.join(desk, 'run'));
  const dir = openStageFolder(desk, ['run', DATE, 'work']);
  // What a stage leaves: files, a nested folder, a link to a folder elsewhere.
  fs.writeFileSync(path.join(dir, 'pkg-c1.json'), '{"headline":"a"}', { mode: 0o660 });
  fs.mkdirSync(path.join(dir, 'notes', 'deep'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'notes', 'deep', 'n.txt'), 'deep note');
  const outside = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-'));
  fs.writeFileSync(path.join(outside, 'precious.txt'), 'precious');
  linkDir(outside, path.join(dir, 'escape'));
  const before = fs.lstatSync(path.join(dir, 'pkg-c1.json')).ino;
  const r = runCli('seal', desk, 'run', DATE, 'work');
  assert.equal(r.status, 0, r.stderr);
  const summary = JSON.parse(r.stdout);
  assert.equal(summary.files, 2);
  assert.deepEqual(summary.dropped, ['escape']);
  assert.equal(fs.readFileSync(path.join(dir, 'pkg-c1.json'), 'utf8'), '{"headline":"a"}', 'content kept');
  assert.equal(fs.readFileSync(path.join(dir, 'notes', 'deep', 'n.txt'), 'utf8'), 'deep note');
  assert.ok(!fs.existsSync(path.join(dir, 'escape')), 'the link is gone');
  assert.equal(fs.readFileSync(path.join(outside, 'precious.txt'), 'utf8'), 'precious', 'its target untouched');
  assert.deepEqual(fs.readdirSync(path.join(desk, 'run', DATE)).filter((n) => n.startsWith('.nm-seal')), [], 'nothing left aside');
  if (linux) {
    assert.notEqual(fs.lstatSync(path.join(dir, 'pkg-c1.json')).ino, before, 'a new file, not the stage\'s');
    assert.equal(fs.lstatSync(dir).mode & 0o7777, 0o755, 'closed');
    assert.equal(fs.lstatSync(path.join(dir, 'notes')).mode & 0o7777, 0o755);
    assert.equal(fs.lstatSync(path.join(dir, 'pkg-c1.json')).mode & 0o7777, 0o644);
    assert.deepEqual(sealedFolderProblems(dir, { strict: true }), []);
    // Opened again for the next stage of the same folder (revise after research): writable by the work group again.
    openStageFolder(desk, ['run', DATE, 'work']);
    assert.equal(fs.lstatSync(dir).mode & 0o7777, 0o770);
    assert.equal(fs.lstatSync(path.join(dir, 'pkg-c1.json')).mode & 0o7777, 0o660);
    assert.equal(fs.lstatSync(path.join(dir, 'notes')).mode & 0o7777, 0o770);
    assert.match(sealedFolderProblems(dir, { strict: true }).join(), /can be written by the work group/, 'root\'s check sees an open folder');
  }
  // A folder that is not there is nothing to seal; a link on the way is refused.
  assert.equal(runCli('seal', desk, 'run', DATE, 'verify', 'c9').status, 0);
  linkDir(outside, path.join(desk, 'run', DATE, 'verify-r2'));
  assert.equal(runCli('seal', desk, 'run', DATE, 'verify-r2').status, 3);
});

test('SEC-3c: stage-folder seal of a FIFO does not block, and output the runner user cannot read stops it (Linux, not root)', { skip: (!linux || process.getuid?.() === 0) && 'needs Linux as a normal user' }, () => {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-sf-'));
  fs.mkdirSync(path.join(desk, 'run'));
  const dir = openStageFolder(desk, ['run', DATE, 'verify']);
  if (spawnSync('mkfifo', [path.join(dir, 'pipe')]).status === 0) {
    const r = spawnSync(process.execPath, [STAGE_FOLDER, 'seal', desk, 'run', DATE, 'verify'], { encoding: 'utf8', timeout: 20000 });
    assert.equal(r.status, 0, r.stderr);
    assert.deepEqual(JSON.parse(r.stdout).dropped, ['pipe']);
  }
  openStageFolder(desk, ['run', DATE, 'verify']);
  fs.writeFileSync(path.join(dir, 'secret.json'), '{}');
  fs.chmodSync(path.join(dir, 'secret.json'), 0o000);
  assert.equal(runCli('seal', desk, 'run', DATE, 'verify').status, 5);
});

// runDesk with separate users configured, its child processes scripted: the isolation probes answer as told, the folder
// helper really runs (as this user). SIMULATION of the users; the real users run in server-runner-e2e.test.mjs.
// The layout the image makes for the runner user (desk/run, desk/NEWSROOM-LOG.md); here made by this user.
function idsSetup() {
  const s = setup();
  const desk = path.join(s.dataRoot, 'desks', 'main');
  fs.mkdirSync(path.join(desk, 'run'), { recursive: true });
  fs.writeFileSync(path.join(desk, 'NEWSROOM-LOG.md'), '');
  return s;
}
function idsExec({ probe = {}, seal = null, lists = FULL_LISTS, stageWrites = true } = {}) {
  const base = fakeExec({ lists, onCall: (c) => { if (c.kind === 'stage' && stageWrites) fs.writeFileSync(path.join(c.env.NM_WRITE_ROOT, `out-${c.step}.json`), '{}'); } });
  const probes = [];
  const exec = async (cmd, args, opts) => {
    if (opts.kind !== 'probe') return base.exec(cmd, args, opts);
    probes.push({ step: opts.step, uid: opts.uid, args });
    if (opts.step in probe) return probe[opts.step];
    if (opts.step === 'seal-folder' && seal) return seal;
    if (opts.step === 'open-folder' || opts.step === 'seal-folder') return runProcess(cmd, args, { env: opts.env, cwd: opts.cwd, timeoutMs: 60000 });
    if (opts.step.startsWith('stop-')) return { code: 124, out: '' };
    return { code: 0, out: '' };
  };
  return { exec, calls: base.calls, probes };
}

test('SEC-3d: with separate users the runner user opens each stage folder before the stage and takes it back after it', async () => {
  const s = idsSetup();
  const { exec, calls, probes } = idsExec();
  const r = await runDesk({ ...s, ids: IDS, exec, strictPermissions: false });
  assert.equal(r.exit, 0, r.problems.join('\n'));
  assert.deepEqual(probes.slice(0, 6).map((p) => p.step), ['runner', 'stop-runner', 'stage', 'stop-stage', 'stage-write', 'prune']);
  assert.deepEqual(probes.filter((p) => p.step === 'runner' || p.step === 'stop-runner').map((p) => p.uid), [IDS.runnerUid, IDS.runnerUid]);
  assert.deepEqual(probes.filter((p) => p.step === 'stage' || p.step === 'stop-stage' || p.step === 'stage-write' || p.step === 'prune').map((p) => p.uid), Array(4).fill(IDS.stageUid));
  const folder = probes.filter((p) => /-folder$/.test(p.step));
  assert.ok(folder.every((p) => p.uid === IDS.runnerUid && p.args[0] === STAGE_FOLDER), 'the folder helper runs as the runner user');
  assert.equal(folder.length, 2 * calls.filter((c) => c.kind === 'stage').length, 'one open and one seal per stage');
  assert.deepEqual(folder.slice(0, 2).map((p) => p.args.slice(1).join(' ')), [`open ${path.join(s.dataRoot, 'desks', 'main')} run ${DATE} work`, `seal ${path.join(s.dataRoot, 'desks', 'main')} run ${DATE} work`]);
  assert.ok(calls.filter((c) => c.kind === 'stage').every((c) => fs.existsSync(path.join(c.env.NM_WRITE_ROOT, `out-${c.step}.json`))), 'the stages\' output is kept');
});

test('SEC-3e: a stage folder that cannot be taken back stops the run before any runner step reads it', async () => {
  const s = idsSetup();
  const { exec, calls } = idsExec({ seal: { code: 5, out: 'stage folder: /x cannot be read by the runner user (EACCES)' } });
  const r = await runDesk({ ...s, ids: IDS, exec, strictPermissions: false });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /folder work could not be taken back after the stage \(exit 5\): the run was stopped/.test(p)), r.problems.join('\n'));
  assert.deepEqual(calls.map((c) => `${c.kind}:${c.step}`), ['runner:preflight', 'stage:research', 'runner:withdraw', 'runner:report'], 'nothing read the stage\'s output; the runner state itself is safe, so stories are still taken back');
});

test('SEC-1f: each isolation self-check that fails stops the run before any stage (finding: failure paths were untested)', async () => {
  for (const [step, answer, why] of [
    ['runner', { code: 3, out: '' }, /key isolation self-check failed: the runner user can reach the secrets folder \(exit 3\)/],
    ['stage', { code: 3, out: '' }, /key isolation self-check failed: the stage user can reach the secrets folder \(exit 3\)/],
    ['stop-stage', { code: 0, out: '' }, /stop self-check failed: the runner cannot stop a process of the stage user/],
    ['stop-runner', { code: 125, out: '', stillRunning: true }, /stop self-check failed: the runner cannot stop a process of the runner user/],
    ['stage-write', { code: 3, out: '' }, /folder isolation self-check failed: the stage user can write the desk/],
    ['open-folder', { code: 3, out: 'stage folder: x is a symbolic link' }, /write folder .*could not be made safely \(exit 3: stage folder: x is a symbolic link\)/],
  ]) {
    const s = idsSetup();
    const { exec, calls } = idsExec({ probe: { [step]: answer } });
    const r = await runDesk({ ...s, ids: IDS, exec, strictPermissions: false });
    assert.equal(r.exit, 1, step);
    assert.ok(r.problems.some((p) => why.test(p)), `${step}: ${r.problems.join('\n')}`);
    assert.ok(!calls.some((c) => c.kind === 'stage'), `${step}: no AI stage started`);
  }
});

test('SEC-1g: the write probe reports a file this user may write; the prune removes only old session records', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-probe-'));
  const f = path.join(dir, 'log.md');
  fs.writeFileSync(f, 'keep');
  const probe = (...targets) => spawnSync(process.execPath, ['-e', WRITE_PROBE, ...targets], { encoding: 'utf8' }).status;
  assert.equal(probe(f), 3, 'a writable file is reported');
  assert.equal(fs.readFileSync(f, 'utf8'), 'keep', 'and not changed');
  if (process.getuid?.() !== 0) { fs.chmodSync(f, 0o444); assert.equal(probe(f), 0, 'a read-only file is not'); fs.chmodSync(f, 0o644); }
  // KEY_PROBE: exit 3 when this user can read a key file.
  assert.equal(spawnSync(process.execPath, ['-e', KEY_PROBE, f], { encoding: 'utf8' }).status, 3);
  // Prune: records older than 30 days go, newer ones stay.
  const home = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-home-'));
  const proj = path.join(home, '.claude', 'projects', 'p');
  fs.mkdirSync(proj, { recursive: true });
  fs.writeFileSync(path.join(proj, 'old.jsonl'), 'x'); fs.writeFileSync(path.join(proj, 'new.jsonl'), 'x');
  const old = new Date(Date.now() - 40 * 86400000);
  fs.utimesSync(path.join(proj, 'old.jsonl'), old, old);
  assert.equal(spawnSync(process.execPath, ['-e', PRUNE_CODE, home]).status, 0);
  assert.deepEqual(fs.readdirSync(proj), ['new.jsonl']);
});

test('SEC-1h: a finish-only run checks the runner state too, and withdraws nothing on state that is not safe', async () => {
  const s = setup();
  const runner = path.join(s.dataRoot, 'desks', 'main', 'run', DATE, 'runner');
  fs.mkdirSync(runner, { recursive: true });
  fs.writeFileSync(path.join(runner, 'state.json'), '{"packages":{"c1":{"package_id":1}}}');
  linkDir(fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-')), path.join(runner, 'prepared'));
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec, finish: true });
  assert.equal(r.exit, 1);
  assert.deepEqual(calls, [], 'neither withdraw nor report ran');
  assert.ok(r.problems.some((p) => /runner state could be changed by another user .*prepared is a symbolic link/.test(p)), r.problems.join('\n'));
  assert.ok(r.problems.some((p) => /unpublished stories were NOT taken back/.test(p)));
  // With safe state the same finish-only run withdraws and reports.
  fs.rmSync(path.join(runner, 'prepared'), { recursive: true, force: true });
  const ok = fakeExec();
  assert.equal((await runDesk({ ...s, exec: ok.exec, finish: true })).exit, 0);
  assert.deepEqual(ok.calls.map((c) => c.step), ['withdraw', 'report']);
});

test('SEC-4: root reads the runner\'s status.json without following links, blocking on a FIFO or reading without limit', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-json-'));
  const f = path.join(dir, 'status.json');
  fs.writeFileSync(f, JSON.stringify({ token: { expires_at: '2027-01-01T00:00:00Z' }, desk: { remaining_today: 3 } }));
  assert.equal(readJsonNoFollow(f).desk.remaining_today, 3);
  assert.equal(readJsonNoFollow(f, 10), null, 'too large');
  assert.equal(readJsonNoFollow(dir), null, 'a folder');
  const runDir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-run-'));
  linkDir(dir, path.join(runDir, 'runner'));
  assert.equal(keyExpiry(runDir), null, 'runner/ that is a link is not read through');
  assert.equal(deskRoom(runDir), null);
  if (fileLinksWork) {
    const l = path.join(dir, 'linked.json');
    fs.symlinkSync(f, l);
    assert.equal(readJsonNoFollow(l), null, 'a file link is not followed');
    const r2 = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-run-'));
    fs.mkdirSync(path.join(r2, 'runner'));
    fs.symlinkSync(f, path.join(r2, 'runner', 'status.json'));
    assert.equal(keyExpiry(r2), null);
    assert.equal(deskRoom(r2), null);
  }
  if (linux && spawnSync('mkfifo', [path.join(dir, 'fifo.json')]).status === 0) {
    assert.equal(readJsonNoFollow(path.join(dir, 'fifo.json')), null, 'a FIFO returns at once');
  }
});

test('SEC-5: copies of the owner\'s token file are not API key files; an API key under any name is found by its content', () => {
  const dir = secretsDir({ claude: { claude_oauth_token: CLAUDE_TOKEN, 'claude_oauth_token.bak': CLAUDE_TOKEN, 'claude_oauth_token.old': CLAUDE_TOKEN, '.claude_oauth_token.swp': 'vim swap', 'claude_oauth_token~': CLAUDE_TOKEN } });
  assert.deepEqual(paidAccessProblems({}, dir), [], 'backups and editor files of the subscription token are fine');
  const keyed = secretsDir({ claude: { claude_oauth_token: CLAUDE_TOKEN, 'anthropic.key': API_KEY, 'notes.txt': `the key: ${API_KEY}` } });
  const p = paidAccessProblems({}, keyed);
  assert.equal(p.length, 2, p.join('\n'));
  assert.match(p.join('\n'), /anthropic\.key in the secrets folder holds an Anthropic API key/);
  assert.match(p.join('\n'), /notes\.txt in the secrets folder holds an Anthropic API key/);
  assert.ok(!p.join('\n').includes(API_KEY), 'the value is never printed');
  // Names that look like key files are still refused, and so is an API key put in the token file itself.
  assert.match(paidAccessProblems({}, secretsDir({ claude: { claude_oauth_token: CLAUDE_TOKEN, anthropic_auth_token: 'x'.repeat(30) } })).join(), /anthropic_auth_token .*looks like an API key file/);
  assert.match(paidAccessProblems({}, secretsDir({ claude: { claude_oauth_token: API_KEY } })).join(), /claude_oauth_token in the secrets folder holds an Anthropic API key/);
});

test('SEC-6: the owner\'s pages promise no extra bill only with the plan\'s extra usage off, and clear the copied token', () => {
  const steps = read(repo, 'deploy', 'newsroom-runner', 'OWNER-STEPS.md');
  const doc = read(repo, 'docs', 'newsroom', 'SERVER-RUNNER.md');
  for (const page of [steps, doc]) {
    assert.match(page, /extra usage/i);
    assert.doesNotMatch(page, /No extra bill\.(?! as long)/, 'no unconditional promise');
  }
  assert.match(steps, /Set-Clipboard/);
  assert.match(steps, /Win\s*\+\s*V/);
  assert.match(doc, /holds an Anthropic API key/, 'the API key check is described as the code does it');
});
