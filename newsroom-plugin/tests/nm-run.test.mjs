// Tests for the runner (nm-run.mjs). The API is a scripted fake: SIMULATION, not the real server.
// Covers separation of duties (which token does what), tampering after checks, held/limit handling,
// corrections limits and the log.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { dirs, preflight, prepare, submit, publish, corrections, correctionsToCheck, report, loadState, readVerdict } from '../bin/nm-run.mjs';

const DATE = '2026-12-11';
const NOW = new Date('2026-12-11T07:00:00Z');
const hash = (n) => String(n).repeat(64).slice(0, 64);

function setup({ remaining = 10, enabled = true, paused = false } = {}) {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-run-'));
  const d = dirs(desk, DATE);
  const calls = [];
  const script = { publish: [], status: { desk: { enabled, paused, paused_reason: paused ? 'retraction' : null, remaining_today: remaining, daily_limit: 30 } } };
  let nextPackage = 100; let nextMedia = 500;
  const api = async ({ role, method, path: p, body = null }) => {
    calls.push({ role, method, path: p, body: body ? JSON.parse(body) : null });
    if (p === '/status') return { status: 200, ok: true, body: script.status };
    if (p.startsWith('/stories?')) return { status: 200, ok: true, body: { stories: [{ id: 41, ai_generated: true, url: 'https://x/41' }, { id: 42, ai_generated: false, url: 'https://x/42' }] } };
    if (p === '/media') return JSON.parse(body).file_url.includes('bad') ? { status: 422, ok: false, body: { error: { code: 'licence' } } } : { status: 201, ok: true, body: { media: { id: nextMedia++, status: 'approved', approved: true } } };
    if (p === '/packages/check') { const b = JSON.parse(body); return b.headline?.includes('BAD') ? { status: 422, ok: false, body: { ok: false, reasons: ['G3: needs two sources'] } } : { status: 200, ok: true, body: { ok: true, reasons: [], warnings: (b.countries ?? []).filter((c) => c === 'spain').map((c) => `countries: "${c}" is not a place the site covers (config/coverage.php), so it was left out`) } }; }
    if (p === '/packages') { const id = nextPackage++; return { status: 201, ok: true, body: { package: { id, content_hash: hash(id % 10) } } }; }
    if (/\/verification$/.test(p)) { const b = JSON.parse(body); return b.verdict === 'pass' ? { status: 200, ok: true, body: { package: { status: 'verified' } } } : { status: 422, ok: false, body: { error: { code: 'verification_failed' } } }; }
    if (/\/publish$/.test(p)) { const r = script.publish.shift() ?? { status: 200 }; return { ok: r.status === 200, retryAfter: r.retryAfter ?? null, body: r.status === 200 ? { outcome: 'published', article: { id: 9, url: `https://thenaijamirror.com/news/${p}` } } : { error: { code: r.code } }, ...r }; }
    if (/\/corrections$/.test(p) || /\/unpublish$/.test(p)) return { status: 201, ok: true, body: {} };
    return { status: 404, ok: false, body: { error: { code: 'not_found' } } };
  };
  return { desk, d, api, calls, script };
}

const pkg = (headline, extra = {}) => JSON.stringify({ headline, summary: 's', body: 'b', section: 'politics', kind: 'news', event_date: DATE, sources: [{ id: 's1', outlet: 'Premium Times' }], claims: [], ...extra });
const write = (d, sub, name, data) => { fs.mkdirSync(path.dirname(path.join(d[sub], name)), { recursive: true }); fs.writeFileSync(path.join(d[sub], name), typeof data === 'string' ? data : JSON.stringify(data)); };
// A verdict in the package's own verify folder, with the lists the verifier must always write (empty = nothing found).
const CLEAN = { fabricated_or_unreachable: [], date_problems: [], copy_problems: [] };
const NEUTRAL = { claims_attributed: true, sides_represented: true, no_loaded_language: true, facts_separate_from_analysis: true };
const verdict = (d, id, v) => write(d, 'verify', path.join(id, `ver-${id}.json`), { ...CLEAN, neutrality: NEUTRAL, ...v });
// The independent check of every frozen correction passes (the check stage itself is simulated here).
const checkAll = (d) => { for (const x of correctionsToCheck({ d })) { const c = JSON.parse(fs.readFileSync(path.join(d.runner, 'corrections', `corr-${x.story_id}.json`), 'utf8')); write(d, 'corrections-check', path.join(x.folder, `cchk-${x.story_id}.json`), { verdict: 'pass', problems: [], checked_sources: c.sources }); } };

test('preflight stops the run when the desk is off or paused', async () => {
  const a = setup({ paused: true });
  const r = await preflight({ d: a.d, api: a.api, now: NOW });
  assert.equal(r.code, 10);
  const b = setup();
  assert.equal((await preflight({ d: b.d, api: b.api, now: NOW })).code, 0);
  assert.ok(fs.existsSync(path.join(b.d.runner, 'recent-ai-stories.json')));
  assert.ok(b.calls.every((c) => c.role === 'research'), 'preflight only reads, with the research token');
});

test('prepare imports photos, strips agent-set media ids, runs the server check and skips dropped stories', async () => {
  const t = setup();
  await preflight({ d: t.d, api: t.api, now: NOW });
  write(t.d, 'work', 'pkg-c1.json', pkg('Good story one', { image_media_id: 999 }));
  write(t.d, 'work', 'img-c1.json', { file_url: 'https://commons.wikimedia.org/wiki/File:A.jpg', alt: 'a' });
  write(t.d, 'work', 'pkg-c2.json', pkg('BAD story two'));
  write(t.d, 'work', 'pkg-c3.json', '{not json');
  write(t.d, 'work', 'pkg-c4.json', pkg('Dropped story'));
  write(t.d, 'work', 'dropped-c4.json', { reason: 'one source' });
  write(t.d, 'work', 'pkg-c5.json', pkg('Bad photo story'));
  write(t.d, 'work', 'img-c5.json', { file_url: 'https://commons.wikimedia.org/wiki/File:bad.jpg', alt: 'a' });
  write(t.d, 'work', 'pkg-..%2Fevil.json', pkg('Path trick'));
  await prepare({ d: t.d, api: t.api });
  const s = loadState(t.d);
  assert.equal(s.packages.c1.check.ok, true);
  assert.equal(s.packages.c1.image.media_id, 500);
  const prepared = JSON.parse(fs.readFileSync(path.join(t.d.runner, 'prepared', 'pkg-c1.json'), 'utf8'));
  assert.equal(prepared.image_media_id, 500, 'the runner sets the media id; the agent cannot');
  assert.equal(s.packages.c2.check.ok, false);
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(t.d.checks, 'check-c2.json'), 'utf8')).reasons, ['G3: needs two sources']);
  assert.equal(s.packages.c3.check.ok, false);
  assert.equal(s.packages.c4, undefined, 'dropped stories are not checked');
  assert.equal(s.packages.c5.image.ok, false);
  assert.equal(JSON.parse(fs.readFileSync(path.join(t.d.runner, 'prepared', 'pkg-c5.json'), 'utf8')).image_media_id, undefined);
  assert.ok(!t.calls.some((c) => c.path.includes('evil')));
  assert.ok(t.calls.every((c) => c.role === 'research'));
});

test('a place the site leaves out of countries is a warning in the check, not a refusal', async () => {
  const t = setup();
  await preflight({ d: t.d, api: t.api, now: NOW });
  write(t.d, 'work', 'pkg-m1.json', pkg('Catalan leader returns', { countries: ['spain'] }));
  const out = await prepare({ d: t.d, api: t.api });
  const s = loadState(t.d);
  assert.equal(s.packages.m1.check.ok, true);
  assert.match(s.packages.m1.check.warnings[0], /"spain" is not a place the site covers/);
  assert.match(out.find(([id]) => id === 'm1')[1], /^ok; warning: countries: "spain"/);
});

test('submit sends only checked packages, within the daily room, and freezes the exact copy', async () => {
  const t = setup({ remaining: 2 });
  await preflight({ d: t.d, api: t.api, now: NOW });
  for (const id of ['c1', 'c2', 'c3']) write(t.d, 'work', `pkg-${id}.json`, pkg(`Story ${id}`));
  write(t.d, 'work', 'pkg-c4.json', pkg('BAD story'));
  write(t.d, 'work', 'candidates.json', [{ id: 'c3' }, { id: 'c1' }, { id: 'c2' }, { id: 'c4' }]);
  await prepare({ d: t.d, api: t.api });
  // An agent edits its work file after the check: the runner submits its own checked copy, not the edit.
  write(t.d, 'work', 'pkg-c3.json', pkg('Edited after check'));
  await submit({ d: t.d, api: t.api });
  const s = loadState(t.d);
  const submitted = t.calls.filter((c) => c.path === '/packages');
  assert.equal(submitted.length, 2, 'daily room of 2');
  assert.equal(submitted[0].body.headline, 'Story c3', 'candidate order, checked copy');
  assert.equal(submitted[1].body.headline, 'Story c1');
  assert.match(s.packages.c2.outcome, /daily limit/);
  assert.equal(s.packages.c4.package_id, undefined);
  assert.ok(fs.existsSync(path.join(t.d.submitted, 'pkg-c3.json')));
});

test('submit never sends a story citing an outlet on hold; a caution outlet does not hold a story back', async () => {
  const t = setup({ remaining: 5 });
  await preflight({ d: t.d, api: t.api, now: NOW });
  write(t.d, 'work', 'pkg-h1.json', pkg('Story citing a held outlet', { sources: [{ id: 's1', outlet: 'Premium Times', url: 'https://www.premiumtimesng.com/a' }, { id: 's2', outlet: 'HumAngle', url: 'https://humanglemedia.com/report/' }] }));
  write(t.d, 'work', 'pkg-h2.json', pkg('Story naming a held outlet', { sources: [{ id: 's1', outlet: 'Frontier Myanmar', url: 'https://example.org/copy' }] }));
  write(t.d, 'work', 'pkg-k1.json', pkg('Story citing a caution outlet', { sources: [{ id: 's1', outlet: 'GhanaWeb', url: 'https://www.ghanaweb.com/GhanaHomePage/NewsArchive/x' }] }));
  write(t.d, 'work', 'candidates.json', [{ id: 'h1' }, { id: 'h2' }, { id: 'k1' }]);
  await prepare({ d: t.d, api: t.api });
  const out = await submit({ d: t.d, api: t.api });
  const s = loadState(t.d);
  const sent = t.calls.filter((c) => c.path === '/packages').map((c) => c.body.headline);
  assert.deepEqual(sent, ['Story citing a caution outlet']);
  assert.match(s.packages.h1.outcome, /^not submitted: it cites an outlet on hold in the outlet registry \(HumAngle \(Nigeria\)\)/);
  assert.match(s.packages.h2.outcome, /Frontier Myanmar/);
  assert.equal(s.packages.h1.package_id, undefined);
  assert.ok(s.packages.k1.package_id, 'the caution story is submitted');
  assert.ok(out.some(([id, o]) => id === 'h1' && /on hold/.test(o)));
});

async function ready(t, ids = ['c1', 'c2']) {
  await preflight({ d: t.d, api: t.api, now: NOW });
  for (const id of ids) write(t.d, 'work', `pkg-${id}.json`, pkg(`Story ${id}`));
  await prepare({ d: t.d, api: t.api });
  await submit({ d: t.d, api: t.api });
}

test('verification uses the verify token with the server hash; publishing uses the publish token', async () => {
  const t = setup();
  await ready(t, ['c1']);
  verdict(t.d, 'c1', { verdict: 'pass', unsupported_statements: [], neutrality_notes: 'balanced', content_hash: 'f'.repeat(64) });
  await publish({ d: t.d, api: t.api });
  const v = t.calls.find((c) => c.path.endsWith('/verification'));
  const p = t.calls.find((c) => c.path.endsWith('/publish'));
  const s = loadState(t.d);
  assert.equal(v.role, 'verify');
  assert.equal(v.body.content_hash, s.packages.c1.content_hash, 'the server hash recorded at submit, never a hash from an agent file');
  assert.equal(p.role, 'publish');
  assert.equal(s.packages.c1.outcome, 'published');
  assert.ok(!t.calls.some((c) => c.role === 'research' && /verification|publish$/.test(c.path)));
});

test('no verdict, a failed verdict, or a "pass" with listed problems is never published', async () => {
  const t = setup();
  await ready(t, ['c1', 'c2', 'c3']);
  verdict(t.d, 'c2', { verdict: 'fail', unsupported_statements: ['the toll is wrong'] });
  verdict(t.d, 'c3', { verdict: 'pass', unsupported_statements: ['figure not in sources'] });
  await publish({ d: t.d, api: t.api });
  const s = loadState(t.d);
  assert.match(s.packages.c1.outcome, /no valid verification/);
  assert.match(s.packages.c2.outcome, /refused at verification/);
  assert.match(s.packages.c3.outcome, /refused at verification/);
  assert.equal(t.calls.filter((c) => c.path.endsWith('/publish')).length, 0);
  assert.equal(readVerdict(path.join(t.d.verify, 'c3', 'ver-c3.json')).verdict, 'fail');
});

test('a package changed after submission is not published', async () => {
  const t = setup();
  await ready(t, ['c1']);
  write(t.d, 'submitted', 'pkg-c1.json', pkg('Tampered'));
  verdict(t.d, 'c1', { verdict: 'pass', unsupported_statements: [] });
  await publish({ d: t.d, api: t.api });
  assert.match(loadState(t.d).packages.c1.outcome, /changed after submission/);
  assert.equal(t.calls.filter((c) => c.path.endsWith('/verification')).length, 0);
});

test('the runner waits out the minimum gap, and stops on the daily limit or a paused desk', async () => {
  const t = setup();
  await ready(t, ['c1', 'c2', 'c3']);
  for (const id of ['c1', 'c2', 'c3']) verdict(t.d, id, { verdict: 'pass', unsupported_statements: [] });
  t.script.publish.push({ status: 200 }, { status: 429, code: 'min_gap', retryAfter: 120 }, { status: 200 }, { status: 429, code: 'daily_limit', retryAfter: 40000 });
  const waits = [];
  await publish({ d: t.d, api: t.api, sleep: async (s) => { waits.push(s); } });
  const s = loadState(t.d);
  assert.deepEqual(waits, [122]);
  assert.equal(s.packages.c1.outcome, 'published');
  assert.equal(s.packages.c2.outcome, 'published');
  assert.match(s.packages.c3.outcome, /held: daily_limit/);
  assert.ok(s.stopped);
  const pub = t.calls.filter((c) => c.path.endsWith('/publish'));
  assert.equal(new Set(pub.filter((c) => c.path.includes(`/${s.packages.c2.package_id}/`)).map((c) => JSON.stringify(c.body))).size, 1);
});

test('corrections are filed only for the desk\'s own AI stories, within the limits', async () => {
  const t = setup();
  await preflight({ d: t.d, api: t.api, now: NOW });
  const note = 'An earlier version of this report said 70 people died. It was 72.';
  write(t.d, 'corrections', 'corr-41.json', { action: 'correction', note, sources: ['https://a.example/x'] });
  write(t.d, 'corrections', 'corr-42.json', { action: 'correction', note, sources: ['https://a.example/x'] });
  write(t.d, 'corrections', 'corr-43.json', { action: 'retraction', note, sources: ['https://a.example/x'] });
  write(t.d, 'corrections', 'corr-abc.json', { action: 'correction', note });
  checkAll(t.d);
  await corrections({ d: t.d, api: t.api });
  const filed = t.calls.filter((c) => /\/stories\/\d+\//.test(c.path));
  assert.equal(filed.length, 1);
  assert.equal(filed[0].path, '/stories/41/corrections');
  assert.equal(filed[0].role, 'publish');
  assert.deepEqual(filed[0].body, { type: 'correction', note });
});

// PR 79 review, PR79-1: the runner no longer holds back a second retraction of the day (that kept a false story live);
// every checked retraction is sent, and the site files at most its daily number of retraction notes (past it, the
// story still goes down, without the note, and the desk is paused).
test('a retraction unpublishes with the retraction flag; the site, not the runner, limits retraction notes', async () => {
  const t = setup();
  await preflight({ d: t.d, api: t.api, now: NOW });
  const listed = { stories: [{ id: 41, ai_generated: true }, { id: 44, ai_generated: true }] };
  fs.writeFileSync(path.join(t.d.runner, 'recent-ai-stories.json'), JSON.stringify(listed));
  const note = 'This report relied on a source that has since been withdrawn as fabricated.';
  write(t.d, 'corrections', 'corr-41.json', { action: 'retraction', note, sources: ['https://a.example/x'] });
  write(t.d, 'corrections', 'corr-44.json', { action: 'retraction', note, sources: ['https://a.example/y'] });
  checkAll(t.d);
  await corrections({ d: t.d, api: t.api });
  const un = t.calls.filter((c) => c.path.endsWith('/unpublish'));
  assert.deepEqual(un.map((c) => c.path), ['/stories/41/unpublish', '/stories/44/unpublish']);
  for (const c of un) assert.deepEqual(c.body, { reason: note, retraction: true });
});

test('the log lists outcomes, dropped stories and pages that tried to instruct the newsroom', async () => {
  const t = setup();
  await ready(t, ['c1']);
  write(t.d, 'work', 'dropped-c9.json', { working_title: 'Only one source', reason: 'single source' });
  write(t.d, 'work', 'injections.json', [{ injection_seen: 'https://evil.example/page' }]);
  verdict(t.d, 'c1', { verdict: 'pass', unsupported_statements: [] });
  await publish({ d: t.d, api: t.api });
  const c = report({ d: t.d, desk: t.desk, date: DATE });
  const log = fs.readFileSync(path.join(t.desk, 'NEWSROOM-LOG.md'), 'utf8');
  assert.equal(c.published, 1);
  assert.match(log, /\[PUBLISHED\] \*\*Story c1\*\*/);
  assert.match(log, /\[DROPPED\] Only one source/);
  assert.match(log, /\[INJECTION SEEN\] https:\/\/evil\.example\/page/);
});
