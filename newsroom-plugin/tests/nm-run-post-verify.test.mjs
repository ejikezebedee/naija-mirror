// Tests for the post-verify revision round of the runner (nm-run.mjs). The API is a scripted fake: SIMULATION, not
// the real server. The AI stages (revise, verify) are simulated by writing their files directly.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import * as run from '../bin/nm-run.mjs';

const DATE = '2026-12-11';
const NOW = new Date('2026-12-11T07:00:00Z');
const hash = (n) => String(n).repeat(64).slice(0, 64);
const CLEAN = { fabricated_or_unreachable: [], date_problems: [], copy_problems: [] };
const PASS = { verdict: 'pass', unsupported_statements: [], ...CLEAN };
const PROBLEMS = ['the summary says the governor and the minister said it; only the governor did', '"on Tuesday" is not an absolute date'];
const FAIL = { verdict: 'fail', unsupported_statements: PROBLEMS, ...CLEAN, date_problems: ['event_date is one day off'] };

function setup({ remaining = 10, minGap = 120 } = {}) {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-pv-'));
  const d = run.dirs(desk, DATE);
  const calls = [];
  const script = { publish: [], status: { desk: { enabled: true, paused: false, paused_reason: null, remaining_today: remaining, daily_limit: 30, min_gap_seconds: minGap } }, statusFails: false, verification: [] };
  let nextPackage = 100;
  const api = async ({ role, method, path: p, body = null }) => {
    calls.push({ role, method, path: p, body: body ? JSON.parse(body) : null, raw: body });
    if (p === '/status') return script.statusFails ? { status: 0, ok: false, body: { error: { code: 'network' } } } : { status: 200, ok: true, body: structuredClone(script.status) };
    if (p.startsWith('/stories?')) return { status: 200, ok: true, body: { stories: [] } };
    if (p === '/media') return { status: 201, ok: true, body: { media: { id: 500, status: 'approved', approved: true } } };
    if (p === '/packages/check') { const b = JSON.parse(body); return b.headline?.includes('BAD') ? { status: 422, ok: false, body: { ok: false, reasons: ['G3: needs two sources'] } } : { status: 200, ok: true, body: { ok: true, reasons: [] } }; }
    if (p === '/packages') { const id = nextPackage++; return { status: 201, ok: true, body: { package: { id, content_hash: hash(id % 10) } } }; }
    if (/\/verification$/.test(p)) {
      const forced = script.verification.shift();
      if (forced) return forced;
      const b = JSON.parse(body);
      return b.verdict === 'pass' ? { status: 200, ok: true, body: {} } : { status: 422, ok: false, body: { error: { code: 'verification_failed', message: 'G6: the verifier\'s verdict is fail' } } };
    }
    if (/\/publish$/.test(p)) { const r = script.publish.shift() ?? { status: 200 }; return { ok: r.status === 200, retryAfter: r.retryAfter ?? null, body: r.status === 200 ? { article: { id: 9, url: `https://thenaijamirror.com/news${p}` } } : { error: { code: r.code } }, ...r }; }
    if (/\/withdraw$/.test(p)) return { status: 200, ok: true, body: { status: 'withdrawn' } };
    return { status: 404, ok: false, body: { error: { code: 'not_found' } } };
  };
  return { desk, d, api, calls, script };
}

const pkg = (headline, extra = {}) => ({ headline, summary: 's', body: 'b', section: 'business', kind: 'news', event_date: DATE, sources: [{ id: 's1', url: `https://a.example/${encodeURIComponent(headline)}`, outlet: 'Premium Times', title: 't', excerpt: 'e' }], claims: [{ id: 'k1', text: 't', consequential: false, source_ids: ['s1'] }], ...extra });
const write = (d, sub, name, data) => { fs.mkdirSync(path.dirname(path.join(d[sub], name)), { recursive: true }); fs.writeFileSync(path.join(d[sub], name), typeof data === 'string' ? data : JSON.stringify(data)); };
const verdict = (d, id, v, folder = 'verify') => write(d, folder, path.join(id, `ver-${id}.json`), v);
const readJson = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const pathsOf = (t, re) => t.calls.filter((c) => re.test(c.path)).map((c) => c.path);

// Research, check, submit and the first verification: c1 is refused by the verifier with listed problems.
async function firstRound(t, ids = ['c1'], verdicts = { c1: FAIL }) {
  await run.preflight({ d: t.d, api: t.api, now: NOW });
  for (const id of ids) write(t.d, 'work', `pkg-${id}.json`, pkg(`Story ${id}`));
  await run.prepare({ d: t.d, api: t.api });
  await run.submit({ d: t.d, api: t.api });
  for (const id of run.toVerify({ d: t.d })) if (verdicts[id]) verdict(t.d, id, verdicts[id]);
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
}

// The revise stage in post-verify mode (simulated): the reporter fixes the listed problems.
const revise = (t, id, headline = `Story ${id} (corrected attribution)`) => write(t.d, 'work', `pkg-${id}.json`, pkg(headline));

async function secondRound(t) {
  await run.prepare({ d: t.d, api: t.api, revisedOnly: true });
  await run.submit({ d: t.d, api: t.api, revisedOnly: true });
}

test('a story refused by the verifier is revised once, submitted as a new package, verified in a new folder and published', async () => {
  const t = setup();
  await firstRound(t);
  let s = run.loadState(t.d);
  const first = s.packages.c1.package_id;
  assert.match(s.packages.c1.outcome, /refused at verification/);
  assert.deepEqual(s.packages.c1.verifier_problems, [...PROBLEMS, 'date problem: event_date is one day off']);

  const before = t.calls.length;
  const prepared = await run.postVerifyPrepare({ d: t.d, api: t.api });
  assert.equal(prepared.length, 1);
  assert.deepEqual(t.calls.slice(before).map((c) => `${c.role} ${c.method} ${c.path}`), ['research GET /status'], 'only a status read');
  s = run.loadState(t.d);
  const e = s.packages.c1;
  const check = readJson(path.join(t.d.checks, 'check-c1.json'));
  assert.equal(check.ok, false);
  assert.equal(check.stage, 'verification');
  assert.deepEqual(check.reasons, [...PROBLEMS, 'date problem: event_date is one day off'].map((p) => `verifier: ${p}`));
  assert.deepEqual(readJson(path.join(t.d.checks, 'post-verify-round.json')), { ids: ['c1'] });
  assert.equal(e.package_id, undefined, 'reset: prepare and submit treat it as a fresh package');
  assert.equal(e.final, undefined);
  assert.equal(e.server_refused, undefined);
  assert.equal(e.verify_dir, 'verify-r2');
  assert.equal(e.history.length, 1);
  assert.equal(e.history[0].package_id, first, 'the earlier package id is kept');
  assert.deepEqual(e.history[0].verifier_problems, [...PROBLEMS, 'date problem: event_date is one day off']);
  assert.match(e.history[0].verdict_sha256, /^[0-9a-f]{64}$/, 'the earlier verdict is recorded by its hash');
  assert.ok(!fs.existsSync(path.join(t.d.submitted, 'pkg-c1.json')), 'the earlier frozen copy is moved aside');
  assert.ok(fs.existsSync(path.join(t.d.runner, 'superseded', 'c1', 'round-1', 'pkg-c1.json')));
  assert.deepEqual(run.postVerifyPending({ d: t.d }), ['c1']);

  revise(t, 'c1');
  await secondRound(t);
  s = run.loadState(t.d);
  const second = s.packages.c1.package_id;
  assert.ok(second && second !== first, 'a new package');
  assert.deepEqual(run.toVerify({ d: t.d }), [], 'not in the first round\'s list');
  assert.deepEqual(run.toVerify({ d: t.d, round: 'verify-r2' }), ['c1'], 'its own verification process, writing verify-r2/c1/');
  verdict(t.d, 'c1', PASS, 'verify-r2');
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  s = run.loadState(t.d);
  assert.equal(s.packages.c1.outcome, 'published');
  assert.deepEqual(pathsOf(t, /\/verification$/), [`/packages/${first}/verification`, `/packages/${second}/verification`]);
  const v2 = t.calls.filter((c) => c.path === `/packages/${second}/verification`)[0];
  assert.equal(v2.role, 'verify');
  assert.equal(v2.body.content_hash, s.packages.c1.content_hash, 'the second package\'s own hash');
  assert.deepEqual(pathsOf(t, /\/publish$/), [`/packages/${second}/publish`]);
  assert.equal(t.calls.filter((c) => c.path === `/packages/${second}/publish`)[0].role, 'publish');

  await run.withdraw({ d: t.d, api: t.api, date: DATE });
  assert.deepEqual(pathsOf(t, /\/withdraw$/), [], 'neither the refused first package nor the published second one is withdrawn');
  run.report({ d: t.d, desk: t.desk, date: DATE });
  const log = fs.readFileSync(path.join(t.desk, 'NEWSROOM-LOG.md'), 'utf8');
  assert.match(log, new RegExp(`\\[PUBLISHED\\] \\*\\*Story c1 \\(corrected attribution\\)\\*\\*.*revised once after the verifier refused package ${first}`));
});

test('an old verdict can never be reused for the revised package', async () => {
  const t = setup();
  await firstRound(t);
  // A stale "pass" waiting in the new folder before the round (a crash, a hand-made file) ...
  verdict(t.d, 'c1', PASS, 'verify-r2');
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  assert.ok(!fs.existsSync(path.join(t.d['verify-r2'], 'c1', 'ver-c1.json')), 'the stale file is moved aside before the round');
  assert.ok(fs.existsSync(path.join(t.d.runner, 'superseded', 'c1', 'round-1', 'stale-verify-r2', 'ver-c1.json')));
  // ... and the first round's verdict file rewritten as a "pass" afterwards: neither is read for the new package.
  verdict(t.d, 'c1', PASS);
  revise(t, 'c1');
  await secondRound(t);
  const second = run.loadState(t.d).packages.c1.package_id;
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  const e = run.loadState(t.d).packages.c1;
  assert.match(e.outcome, /no valid verification/);
  assert.deepEqual(pathsOf(t, new RegExp(`/packages/${second}/`)), [], 'no verification and no publication of the new package');
  // Only a verdict written in the new folder after the round counts.
  verdict(t.d, 'c1', PASS, 'verify-r2');
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  assert.equal(run.loadState(t.d).packages.c1.outcome, 'published');
});

test('the round happens at most once per story: a second refusal is final', async () => {
  const t = setup();
  await firstRound(t);
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  revise(t, 'c1');
  await secondRound(t);
  verdict(t.d, 'c1', { ...FAIL, unsupported_statements: ['still one unsupported sentence'] }, 'verify-r2');
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  let e = run.loadState(t.d).packages.c1;
  assert.match(e.outcome, /refused at verification/);
  const before = t.calls.length;
  assert.deepEqual(await run.postVerifyPrepare({ d: t.d, api: t.api }), []);
  assert.equal(t.calls.length, before, 'no API call');
  e = run.loadState(t.d).packages.c1;
  assert.equal(e.history.length, 1);
  assert.equal(e.server_refused, true);
  assert.deepEqual(run.postVerifyPending({ d: t.d }), []);
  // Called again (a repeated step) it still does nothing.
  assert.deepEqual(await run.postVerifyPrepare({ d: t.d, api: t.api }), []);
  assert.equal(pathsOf(t, /^\/packages$/).length, 2, 'two packages in all for this story');
});

test('nothing to revise: no API call and an empty list, so newsroom.ps1 skips the extra steps', async () => {
  const t = setup();
  await firstRound(t, ['c1'], { c1: PASS });
  const before = t.calls.length;
  assert.deepEqual(await run.postVerifyPrepare({ d: t.d, api: t.api }), []);
  assert.equal(t.calls.length, before);
  assert.deepEqual(run.postVerifyPending({ d: t.d }), []);
  assert.ok(!fs.existsSync(path.join(t.d.checks, 'post-verify-round.json')));
});

test('only a 422 verification_failed with listed problems qualifies (not a fail without problems, not another refusal)', async () => {
  const t = setup();
  t.script.verification.push({ status: 409, ok: false, body: { error: { code: 'wrong_status' } } });
  await firstRound(t, ['c1', 'c2'], { c1: FAIL, c2: { verdict: 'fail', unsupported_statements: [], ...CLEAN } });
  const s = run.loadState(t.d);
  assert.match(s.packages.c1.outcome, /refused at verification: wrong_status/);
  assert.match(s.packages.c2.outcome, /refused at verification/);
  const before = t.calls.length;
  assert.deepEqual(await run.postVerifyPrepare({ d: t.d, api: t.api }), []);
  assert.equal(t.calls.length, before);
});

test('limits: no round when publishing stopped, the desk is paused or off, the status is unreadable, or there is no room', async () => {
  // Publishing stopped in this run: not even a status call.
  const a = setup();
  a.script.publish.push({ status: 423, code: 'desk_paused' });
  await firstRound(a, ['c1', 'c2'], { c1: FAIL, c2: PASS });
  assert.ok(run.loadState(a.d).stopped);
  const before = a.calls.length;
  const out = await run.postVerifyPrepare({ d: a.d, api: a.api });
  assert.equal(a.calls.length, before);
  assert.match(out[0][1], /no revision round: publishing stopped/);
  assert.deepEqual(run.postVerifyPending({ d: a.d }), []);

  for (const [name, change, why] of [
    ['paused', (t) => { t.script.status.desk.paused = true; }, /paused/],
    ['off', (t) => { t.script.status.desk.enabled = false; }, /switched off/],
    ['status unreadable', (t) => { t.script.statusFails = true; }, /status could not be read/],
    ['no room', (t) => { t.script.status.desk.remaining_today = 0; }, /no room left today/],
  ]) {
    const t = setup();
    await firstRound(t);
    change(t);
    const r = await run.postVerifyPrepare({ d: t.d, api: t.api });
    assert.match(r[0][1], why, name);
    const e = run.loadState(t.d).packages.c1;
    assert.equal(e.server_refused, true, `${name}: the refused package stays as it was`);
    assert.equal(e.post_verify, undefined);
    assert.deepEqual(run.postVerifyPending({ d: t.d }), [], name);
    run.report({ d: t.d, desk: t.desk, date: DATE });
    assert.match(fs.readFileSync(path.join(t.desk, 'NEWSROOM-LOG.md'), 'utf8'), /no revision round/, `${name}: the log says why`);
  }
});

test('limits: the revised packages are submitted only within today\'s room, counted from the desk status after the first publish step', async () => {
  const t = setup({ remaining: 3 });
  await firstRound(t, ['c1', 'c2', 'c3'], { c1: PASS, c2: FAIL, c3: FAIL });
  // c1 was published: the site now has room for 2 more, and the runner reads that before the round.
  t.script.status.desk.remaining_today = 1;
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  assert.deepEqual(run.postVerifyPending({ d: t.d }), ['c2', 'c3'], 'room + 5 may be revised');
  revise(t, 'c2'); revise(t, 'c3');
  await secondRound(t);
  const s = run.loadState(t.d);
  assert.ok(s.packages.c2.package_id);
  assert.equal(s.packages.c3.package_id, undefined);
  assert.match(s.packages.c3.outcome, /daily limit/);
  assert.equal(pathsOf(t, /^\/packages$/).length, 4, '3 first packages + 1 revised');
  // Only the revised stories are prepared and submitted again in the round: c1 is untouched.
  // Plus one re-check just before each submission (review of task NB): 3 first + 1 revised (c3 stops at the daily
  // limit before its re-check).
  assert.equal(t.calls.filter((c) => c.path === '/packages/check').length, 9, '3 first checks + 3 re-checks + 2 revised + 1 re-check');
});

test('limits: the minimum-gap waiting budget covers both publish steps of the run', async () => {
  const t = setup({ minGap: 1800 });
  await firstRound(t, ['c1', 'c2'], { c1: PASS, c2: FAIL });
  const s = run.loadState(t.d);
  s.gap_waited_seconds = run.LIMITS.maxTotalGapWaitSeconds - 100; // almost all used by the first publish step
  run.saveState(t.d, s);
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  revise(t, 'c2');
  await secondRound(t);
  verdict(t.d, 'c2', PASS, 'verify-r2');
  t.script.publish.push({ status: 429, code: 'min_gap', retryAfter: 1795 });
  await run.publish({ d: t.d, api: t.api, sleep: async () => { throw new Error('must not wait beyond the run\'s budget'); } });
  assert.match(run.loadState(t.d).packages.c2.outcome, /held: min_gap/);
  // A new run of the day starts with a fresh budget.
  await run.preflight({ d: t.d, api: t.api, now: NOW });
  assert.equal(run.loadState(t.d).gap_waited_seconds, 0);
});

test('a revision that changes nothing is not checked or submitted again (it would repeat the first Idempotency-Key)', async () => {
  const t = setup();
  await firstRound(t);
  const firstBody = t.calls.find((c) => c.path === '/packages').raw;
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  // The revise stage did not change pkg-c1.json.
  await secondRound(t);
  const e = run.loadState(t.d).packages.c1;
  assert.equal(e.package_id, undefined);
  assert.match(e.check.reasons[0], /not changed since package \d+ was refused by the verifier/);
  assert.equal(t.calls.filter((c) => c.path === '/packages' && c.raw === firstBody).length, 1, 'the refused body is never sent again');
  // The first check and its re-check just before the first submission; the unchanged revision gets neither.
  assert.equal(t.calls.filter((c) => c.path === '/packages/check').length, 2);
  assert.deepEqual(run.toVerify({ d: t.d, round: 'verify-r2' }), []);
});

test('a story dropped in the revision round is not submitted, and the log says so', async () => {
  const t = setup();
  await firstRound(t);
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  write(t.d, 'work', 'dropped-c1.json', { working_title: 'Story c1', reason: 'the second source does not support the figure' });
  await secondRound(t);
  assert.equal(pathsOf(t, /^\/packages$/).length, 1);
  run.report({ d: t.d, desk: t.desk, date: DATE });
  const log = fs.readFileSync(path.join(t.desk, 'NEWSROOM-LOG.md'), 'utf8');
  assert.match(log, /\[NOT PUBLISHED\] \*\*Story c1\*\* .*dropped in the revision round after the verifier refused it; revised once after the verifier refused package 100/);
  assert.match(log, /\[DROPPED\] Story c1/);
});

test('a revised package that is not published is withdrawn at the end; the refused first package is left alone', async () => {
  const t = setup();
  await firstRound(t);
  const first = run.loadState(t.d).packages.c1.package_id;
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  revise(t, 'c1');
  await secondRound(t);
  const second = run.loadState(t.d).packages.c1.package_id;
  // The second verifier wrote nothing (it failed or stopped).
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  await run.withdraw({ d: t.d, api: t.api, date: DATE });
  assert.deepEqual(pathsOf(t, /\/withdraw$/), [`/packages/${second}/withdraw`]);
  assert.ok(!pathsOf(t, /\/withdraw$/).includes(`/packages/${first}/withdraw`));
});

test('a same-day rerun moves the post-verify folders aside with the rest of the earlier run', async () => {
  const t = setup();
  await firstRound(t);
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  revise(t, 'c1');
  await secondRound(t);
  verdict(t.d, 'c1', PASS, 'verify-r2');
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  await run.preflight({ d: t.d, api: t.api, now: NOW });
  const earlier = path.join(t.d.runner, 'earlier', 'run-1');
  assert.ok(fs.existsSync(path.join(earlier, 'verify-r2', 'c1', 'ver-c1.json')));
  assert.ok(fs.existsSync(path.join(earlier, 'superseded', 'c1', 'round-1', 'pkg-c1.json')));
  assert.deepEqual(fs.readdirSync(t.d['verify-r2']), []);
  const s = run.loadState(t.d);
  assert.deepEqual(s.packages, {});
  assert.equal(s.earlier[0].history.length, 1);
});

test('report: the revision note survives realistic, long verifier problems (review R3)', async () => {
  const t = setup();
  const long = [
    'The summary states that both the Lagos State governor and the federal minister of works said the bridge would reopen in January, but the Premium Times source attributes this statement only to the governor.',
    'The body says the project cost 12 billion naira; none of the cited sources gives a cost figure for the repair works, so this background sentence is unsupported.',
    'The article says the closure began "on Tuesday" without an absolute date; the sources date the closure to 8 December 2026, and event_date is set a day later.',
  ];
  await firstRound(t, ['c1'], { c1: { verdict: 'fail', unsupported_statements: long, ...CLEAN } });
  await run.postVerifyPrepare({ d: t.d, api: t.api });
  revise(t, 'c1');
  await secondRound(t);
  verdict(t.d, 'c1', { verdict: 'fail', unsupported_statements: long, ...CLEAN }, 'verify-r2');
  await run.publish({ d: t.d, api: t.api, sleep: async () => {} });
  await run.withdraw({ d: t.d, api: t.api, date: DATE });
  run.report({ d: t.d, desk: t.desk, date: DATE });
  const log = fs.readFileSync(path.join(t.desk, 'NEWSROOM-LOG.md'), 'utf8');
  assert.match(log, /revised once after the verifier refused package 100 \(The summary states/);
});

test('room: a package without a valid verdict (withdrawn at the end) does not take the round\'s place (review R3)', async () => {
  const t = setup({ remaining: 3 });
  await firstRound(t, ['c1', 'c2'], { c1: FAIL }); // c2: the verifier wrote nothing
  assert.equal(run.loadState(t.d).packages.c2.outcome, 'not published: no valid verification');
  t.script.status.desk.remaining_today = 1;
  const out = await run.postVerifyPrepare({ d: t.d, api: t.api });
  assert.deepEqual(out.map(([id]) => id), ['c1']);
  assert.match(out[0][1], /revision round prepared/);
});
