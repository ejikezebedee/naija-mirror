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
  runDesk, parseArgs, parseIds, BEATS, TOKEN_ENV, readClaudeCredential, readToken, beatsSupported, keyExpiry, deskRoom, localDate, LIST_LINE,
  runProcess, signalChild, DEFAULTS,
} from '../runner/linux/newsroom-run.mjs';
import { testSignInProblem, testCreditProblem, stageText } from '../runner/linux/stage-output.mjs';
import { due, validateSchedule, DEFAULT_SCHEDULE, claim, claimedToday, paths as schedPaths, health, markInterrupted, finishCandidates } from '../runner/linux/scheduler.mjs';
import * as deskLock from '../runner/linux/desk-lock.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const DATE = '2026-12-12';
const KEYS = { research: 'nmr_research_aaaaaaaaaaaaaaaaaaaaaaaa', verify: 'nmr_verify_bbbbbbbbbbbbbbbbbbbbbbbbbb', publish: 'nmr_publish_cccccccccccccccccccccccc' };
const CLAUDE_KEY = 'sk-ant-api03-dddddddddddddddddddddddddddddddd';

function secretsDir({ claude = { anthropic_api_key: CLAUDE_KEY }, keys = KEYS } = {}) {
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
  return { dataRoot, configDir, statusDir, secretsDir: secretsDir(extra.secrets), plugin, date: DATE, ids: null, requireIdentity: false, stderr: () => {}, apiBase: 'http://127.0.0.1:8000/api/newsroom/v1' };
}

const FULL_LISTS = {
  'movements-desk': 'movements\n',
  'to-verify': 'c1\nc2\nnot a valid line!\n',
  'post-verify-pending': 'c1\n',
  'to-verify-revised': 'c1\n',
  'corrections-to-check': '56 56-0123456789ab\n',
};

// The order of newsroom.ps1 (main desk, movements desk on, two packages, one post-verify round, one correction).
const EXPECTED = [
  'runner:preflight', 'stage:research', 'runner:movements-desk', 'stage:movements', 'runner:prepare', 'stage:revise', 'runner:prepare',
  'runner:submit', 'runner:to-verify', 'stage:verify', 'stage:verify', 'runner:publish', 'runner:post-verify-prepare',
  'runner:post-verify-pending', 'stage:revise', 'runner:prepare-revised', 'runner:submit-revised', 'runner:to-verify-revised',
  'stage:verify', 'runner:publish', 'stage:corrections', 'runner:corrections-to-check', 'stage:check-correction', 'runner:corrections',
  'runner:withdraw', 'runner:report',
];
const ROLES = {
  preflight: ['research'], prepare: ['research'], submit: ['research'], publish: ['publish', 'verify'], 'post-verify-prepare': ['research'],
  'prepare-revised': ['research'], 'submit-revised': ['research'], corrections: ['publish'], withdraw: ['research'], report: [],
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
  assert.equal(status.claude_credential, 'api-key');
  assert.deepEqual(status.problems, []);
});

test('SR-2: keys go only to the runner steps that need them; AI stages get no key and a cleaned environment', async () => {
  const s = setup();
  process.env.NM_TEST_CANARY = 'canary-value-from-the-parent';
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
        assert.equal(c.env.CLAUDE_CODE_OAUTH_TOKEN, undefined);
      } else {
        assert.deepEqual(tokenVars(c.env), [], `${c.step}: no newsroom key in an AI stage`);
        for (const v of Object.values(c.env)) for (const k of Object.values(KEYS)) assert.ok(!String(v).includes(k), `${c.step}: no key value anywhere in the environment`);
        assert.equal(c.env.ANTHROPIC_API_KEY, CLAUDE_KEY);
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
    for (const v of [...Object.values(KEYS), CLAUDE_KEY]) { assert.ok(!log.includes(v)); assert.ok(!status.includes(v)); }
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

test('SR-3: a subscription token instead of an API key; never both, never none', async () => {
  const s = setup({ secrets: { claude: { claude_oauth_token: 'sk-ant-oat01-eeeeeeeeeeeeeeeeeeeeeeeeeeee' } } });
  const { exec, calls } = fakeExec();
  await runDesk({ ...s, exec });
  const st = calls.find((c) => c.kind === 'stage');
  assert.equal(st.env.CLAUDE_CODE_OAUTH_TOKEN, 'sk-ant-oat01-eeeeeeeeeeeeeeeeeeeeeeeeeeee');
  assert.equal(st.env.ANTHROPIC_API_KEY, undefined);

  const both = secretsDir({ claude: { anthropic_api_key: CLAUDE_KEY, claude_oauth_token: 'sk-ant-oat01-eeeeeeeeeeeeeeeeeeeeeeeeeeee' } });
  assert.throws(() => readClaudeCredential(both), /both anthropic_api_key and claude_oauth_token/);
  const none = secretsDir({ claude: {} });
  assert.throws(() => readClaudeCredential(none), /no Claude credential/);
  const r = await runDesk({ ...setup({ secrets: { claude: {} } }), exec: fakeExec().exec });
  assert.equal(r.exit, 1, 'no credential: the run fails at its first AI stage');
  assert.ok(r.problems.some((p) => /no Claude credential/.test(p)));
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
    assert.equal(r.exit, 1);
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
  const { exec, calls } = fakeExec({ stageOut: { research: { code: 1, out: 'Invalid API key · Please run /login\n' } } });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 1);
  assert.deepEqual(calls.map((c) => `${c.kind}:${c.step}`), ['runner:preflight', 'stage:research', 'runner:withdraw', 'runner:report']);
  assert.ok(r.problems.some((p) => /Claude sign-in refused \(api-key\)/.test(p)));
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /!!!! SIGN-IN PROBLEM/);
  assert.match(log, /!!!! run failed: Claude sign-in problem/);
});

test('SR-4: used-up credit or usage stops the run; the model quoting those words does not', async () => {
  const s = setup();
  const credit = JSON.stringify({ type: 'result', subtype: 'error_during_execution', is_error: true, result: 'Credit balance is too low' });
  const r = await runDesk({ ...s, exec: fakeExec({ stageOut: { research: { code: 1, out: credit } } }).exec });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /Claude usage or credit used up/.test(p)));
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
  assert.deepEqual(BEATS, ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo']);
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
  for (const [opts, msg] of [[{ beat: 'mars' }, /Unknown beat/], [{ beat: 'Africa' }, /Unknown beat/], [{ date: '12-12-2026' }, /YYYY-MM-DD/], [{ beat: 'africa', plugin }, /no beat desks yet/],
    [{ beat: 'africa', plugin: beatPlugin({ runnerShare: false }) }, /no beat desks yet/]]) {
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
  assert.deepEqual(parseIds({ NM_RUNNER_UID: '10001', NM_STAGE_UID: '10002', NM_DESK_GID: '10000' }), { runnerUid: 10001, stageUid: 10002, gid: 10000 });
  assert.throws(() => parseIds({ NM_RUNNER_UID: '10001' }), /must all be set/);
  assert.throws(() => parseIds({ NM_RUNNER_UID: '10001', NM_STAGE_UID: '10001', NM_DESK_GID: '10000' }), /different/);
  assert.throws(() => parseIds({ NM_RUNNER_UID: '0', NM_STAGE_UID: '10002', NM_DESK_GID: '10000' }), /non-zero/);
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
  assert.match(df, /NM_RUNNER_UID=10001[\s\S]*NM_STAGE_UID=10002[\s\S]*NM_DESK_GID=10000/);
  assert.doesNotMatch(df, /ANTHROPIC_API_KEY|CLAUDE_CODE_OAUTH_TOKEN|NM_TOKEN_/, 'no secret in the image');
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
  assert.match(compose, /no-new-privileges:true/);
  assert.match(compose, /mem_limit: 3g/);
  const settings = compose.split('\n').filter((l) => !/^\s*#/.test(l)).join('\n');
  assert.doesNotMatch(settings, /docker\.sock|privileged|network_mode|coolify|ports:/i);
  assert.match(compose, /source: \/root\/newsroom-runner\/secrets\n\s+target: \/run\/newsroom-secrets\n\s+read_only: true\n\s+bind:\n\s+create_host_path: false/);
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
  w('desk-main.json', { desk: 'main', date: DATE, result: 'failed', problems: ['Claude sign-in refused (api-key): renew the Claude credential on the server', 'RUNNER STEP FAILED: publish (exit 1)'], started_epoch: now - 7200, ended_epoch: now - 3600 });
  assert.equal(run(), `newsroom main desk (${DATE}): Claude sign-in refused (api-key): renew the Claude credential on the server\nnewsroom main desk (${DATE}): RUNNER STEP FAILED: publish (exit 1)\n`);
  w('desk-main.json', { desk: 'main', date: DATE, problems: ['old'], started_epoch: now - 30 * 3600, ended_epoch: now - 27 * 3600 });
  assert.equal(run(), '', 'problems older than 26 hours are dropped');
  w('scheduler.json', { heartbeat_epoch: now - 1000, enabled: true, enabled_since_epoch: now - 30 * 3600, desks_scheduled: [{ desk: 'main', at: '07:00' }] });
  assert.equal(run(), 'newsroom runner: the scheduler has not reported for over 15 minutes (is the newsroom-runner container running?)\nnewsroom main desk: no run started in the last 26 hours\n');
  w('scheduler.json', { heartbeat_epoch: now - 1000, enabled: false });
  assert.equal(run(), '', 'switched off by the owner: no alerts about missing runs');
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
