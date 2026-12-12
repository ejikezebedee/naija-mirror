// Tests for the covers steps (nm-covers.mjs, run through nm-run.mjs by runner/covers.ps1). The API is a scripted fake:
// SIMULATION, not the real server. Covers: three tokens for three duties (research proposes, verify checks, publish
// attaches), stage files are untrusted, nothing is proposed without a passing independent check of the same file, the
// check is sent only for exactly what the site holds, the story revision travels with the cover, limits, unclear
// outcomes and the log.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { coverDirs, coversList, coversPending, coversToCheck, coversPropose, coversVerify, coversSubmit, coversReport, readCover, readCoverCheck, loadCoverState, fileTitle, COVER_LIMITS } from '../bin/nm-covers.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DATE = '2026-12-12';
const FILE = 'https://commons.wikimedia.org/wiki/File:INEC_Headquarter,_Abuja.jpg';

function setup({ enabled = true, paused = false, stories = [56, 59] } = {}) {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-covers-'));
  const c = coverDirs(desk, DATE);
  const calls = [];
  const answers = {};
  // What the fake site holds for a story's proposal when it differs from what was sent (e.g. an earlier import's text).
  const held_ = {};
  const api = async ({ role, method, path: p, body = null }) => {
    calls.push({ role, method, path: p, body: body ? JSON.parse(body) : null });
    if (p === '/status') return { status: 200, ok: true, body: { desk: { enabled, paused } } };
    if (p.startsWith('/stories/uncovered')) {
      return { status: 200, ok: true, body: { stories: [...stories.map((id) => ({ id, revision: 3, title: `Story ${id}\nwith a line break`, summary: 's', body: 'b', section: 'politics', kind: 'news', url: `https://thenaijamirror.com/news/s-${id}`, sources: [{ outlet: 'Premium Times', title: 't', url: 'https://x.example/a' }] })), { id: 'bad' }, null] } };
    }
    const pr = /^\/stories\/(\d+)\/cover-proposals$/.exec(p);
    if (pr) {
      if (answers[`propose-${pr[1]}`]) return answers[`propose-${pr[1]}`];
      const b = JSON.parse(body);
      const held = { ...b, ...(held_[pr[1]] ?? {}) };
      return { status: 201, ok: true, body: { proposal: { id: 900 + Number(pr[1]), status: 'submitted', story_revision: held.revision ?? null, content_hash: 'ab'.repeat(32),
        media: { id: 700 + Number(pr[1]), source_url: held.file_url, alt: held.alt, caption: held.caption ?? null, credit: 'Photo: Kaizenify, CC BY-SA 4.0, via Wikimedia Commons' } } } };
    }
    const v = /^\/cover-proposals\/(\d+)\/verification$/.exec(p);
    if (v) {
      if (answers[`verify-${v[1]}`]) return answers[`verify-${v[1]}`];
      return { status: 200, ok: true, body: { proposal: { id: Number(v[1]), status: JSON.parse(body).verdict === 'pass' ? 'verified' : 'refused' } } };
    }
    const m = /^\/stories\/(\d+)\/cover$/.exec(p);
    if (m) return answers[m[1]] ?? { status: 200, ok: true, body: { proposal: { status: 'attached', media: { id: 700 + Number(m[1]), credit: 'Photo: Kaizenify, CC BY-SA 4.0, via Wikimedia Commons' } } } };
    return { status: 404, ok: false, body: { error: { code: 'not_found' } } };
  };
  return { desk, c, api, calls, answers, held: held_ };
}
const write = (file, data) => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, typeof data === 'string' ? data : JSON.stringify(data)); };
const choose = (c, id, data) => write(path.join(c.covers, `cover-${id}.json`), data);
const pass = (c, x, extra = {}) => write(path.join(c.check, x.folder, `ccov-${x.id}.json`), { verdict: 'pass', problems: [], checked_file: FILE, ...extra });
const good = { file_url: FILE, alt: 'The headquarters building of the Independent National Electoral Commission in Abuja', caption: 'File photo: INEC headquarters in Abuja' };

test('covers-list uses only the publish token, stops when the desk is off, and writes plain story files', async () => {
  const off = setup({ paused: true });
  assert.equal((await coversList({ c: off.c, api: off.api })).code, 10);
  assert.equal(off.calls.length, 1);

  const t = setup();
  const r = await coversList({ c: t.c, api: t.api });
  assert.equal(r.code, 0);
  assert.ok(t.calls.every((x) => x.role === 'publish' && x.method === 'GET'));
  assert.match(t.calls[1].path, /^\/stories\/uncovered\?days=30&limit=20$/);
  const story = JSON.parse(fs.readFileSync(path.join(t.c.runner, 'story-56.json'), 'utf8'));
  assert.equal(story.title, 'Story 56 with a line break');
  assert.equal(story.revision, 3);
  assert.deepEqual(coversPending({ c: t.c }), [56, 59]);
});

test('stage files are untrusted: only a Commons file page with real alt text is frozen; none is recorded honestly', async () => {
  const t = setup({ stories: [56, 57, 59, 63] });
  await coversList({ c: t.c, api: t.api });
  choose(t.c, 56, { ...good, revision: 1, media_id: 20 });
  choose(t.c, 57, { file_url: 'https://upload.wikimedia.org/wikipedia/commons/a/ab/Yobe.jpg', alt: 'A map of Yobe State in Nigeria' });
  choose(t.c, 59, { none: true, reason: 'No Commons category for the Taiwan stock exchange floor; a generic photo would mislead.' });
  write(path.join(t.c.covers, 'cover-63.json'), '{not json');
  const list = coversToCheck({ c: t.c });
  assert.deepEqual(list.map((x) => x.id), [56]);
  assert.match(list[0].folder, /^56-[0-9a-f]{12}$/);
  const frozen = JSON.parse(fs.readFileSync(path.join(t.c.runner, 'cover-56.json'), 'utf8'));
  assert.deepEqual(Object.keys(frozen).sort(), ['alt', 'caption', 'file_url', 'id', 'revision']);
  assert.equal(frozen.revision, 3, 'the revision is the one the runner read, never the agent\'s');
  const s = loadCoverState(t.c).stories;
  assert.match(s[57].outcome, /not valid/);
  assert.match(s[59].outcome, /no suitable free photo: No Commons category/);
  assert.equal(s[63].done, true);
  assert.equal(readCover(path.join(t.c.covers, 'cover-56.json'), { id: 56, revision: 3 }).file_url, FILE);
});

// The three steps that talk to the site, in the runner's order.
async function send(t) {
  const out = {};
  for (const step of [coversPropose, coversVerify, coversSubmit]) for (const [id, o] of await step({ c: t.c, api: t.api })) out[id] = o;
  return out;
}
const posts = (t) => t.calls.filter((x) => x.method === 'POST');

test('three tokens, three duties: research proposes, verify checks against the content hash, publish attaches', async () => {
  const t = setup({ stories: [56] });
  await coversList({ c: t.c, api: t.api });
  choose(t.c, 56, good);
  coversToCheck({ c: t.c }).forEach((x) => pass(t.c, x));
  const out = await send(t);
  assert.deepEqual(posts(t).map((x) => [x.role, x.path]), [
    ['research', '/stories/56/cover-proposals'], ['verify', '/cover-proposals/956/verification'], ['publish', '/stories/56/cover']]);
  assert.deepEqual(posts(t)[0].body, { file_url: FILE, alt: good.alt, caption: good.caption, revision: 3 });
  assert.deepEqual(posts(t)[1].body, { verdict: 'pass', problems: [], content_hash: 'ab'.repeat(32) });
  assert.deepEqual(posts(t)[2].body, { proposal_id: 956 });
  assert.match(out[56], /cover added \(media 756/);

  // The steps again send nothing more.
  await send(t);
  assert.equal(posts(t).length, 3);
});

test('nothing is proposed without a passing independent check of exactly the same file', async () => {
  const t = setup({ stories: [56, 59, 63, 64, 65] });
  await coversList({ c: t.c, api: t.api });
  for (const id of [56, 59, 63, 64, 65]) choose(t.c, id, good);
  const [a, b, d, e, f] = coversToCheck({ c: t.c }).sort((x, y) => x.id - y.id);
  pass(t.c, a);
  pass(t.c, b, { checked_file: 'https://commons.wikimedia.org/wiki/File:Something_else.jpg' });
  pass(t.c, d, { injection_seen: 'https://evil.example/' });
  // Review finding: MediaWiki titles are case-sensitive after the first letter, and only Commons counts.
  pass(t.c, e, { checked_file: 'https://commons.wikimedia.org/wiki/File:INEC_headquarter,_Abuja.jpg' });
  pass(t.c, f, { checked_file: 'https://evil.example/wiki/File:INEC_Headquarter,_Abuja.jpg' });
  const out = await send(t);
  assert.deepEqual(posts(t).filter((x) => x.role === 'research').map((x) => x.path), [`/stories/${a.id}/cover-proposals`]);
  for (const x of [b, e, f]) assert.match(out[x.id], /did not open the chosen Commons file page/);
  assert.match(out[d.id], /tried to instruct/);

  // Same file: an encoded name (spaces for underscores), a lower-case first letter, the mobile host.
  const frozen = { file_url: FILE };
  for (const same of ['https://commons.wikimedia.org/wiki/File:INEC%20Headquarter%2C_Abuja.jpg',
    'https://commons.wikimedia.org/wiki/File:iNEC_Headquarter,_Abuja.jpg', 'https://commons.m.wikimedia.org/wiki/File:INEC_Headquarter,_Abuja.jpg']) {
    write(path.join(t.c.check, 'x', 'ccov-1.json'), { verdict: 'pass', problems: [], checked_file: same });
    assert.equal(readCoverCheck(path.join(t.c.check, 'x', 'ccov-1.json'), frozen).pass, true, same);
  }
  assert.equal(fileTitle('https://commons.wikimedia.org/wiki/File:Lagos_Skyline.jpg') === fileTitle('https://commons.wikimedia.org/wiki/File:Lagos_skyline.jpg'), false);
  assert.equal(fileTitle('http://commons.wikimedia.org/wiki/File:A.jpg'), null);
});

test('the verify token sends pass only for exactly what the site holds; otherwise fail, and nothing is attached', async () => {
  const t = setup({ stories: [56, 59, 63] });
  await coversList({ c: t.c, api: t.api });
  for (const id of [56, 59, 63]) choose(t.c, id, good);
  coversToCheck({ c: t.c }).forEach((x) => pass(t.c, x));
  // The site reused an earlier import with other text, another file page, or the proposal is for another revision.
  t.held['59'] = { caption: 'Another caption from an earlier story' };
  t.held['63'] = { file_url: 'https://commons.wikimedia.org/wiki/File:INEC_headquarter,_Abuja.jpg' };
  const out = await send(t);
  const checks = Object.fromEntries(posts(t).filter((x) => x.role === 'verify').map((x) => [x.path.split('/')[2], x.body]));
  assert.deepEqual(Object.keys(checks).sort(), ['956', '959', '963']);
  assert.equal(checks['956'].verdict, 'pass');
  assert.equal(checks['959'].verdict, 'fail');
  assert.match(checks['959'].problems.join(' '), /another caption/);
  assert.equal(checks['963'].verdict, 'fail');
  assert.match(checks['963'].problems.join(' '), /another Commons file page/);
  assert.deepEqual(posts(t).filter((x) => x.role === 'publish').map((x) => x.path), ['/stories/56/cover']);
  assert.match(out[59], /not sent: the site holds another caption/);
  assert.equal(loadCoverState(t.c).stories[63].done, true);
});

test('refusals, busy, Commons outages, unclear outcomes and the desk switch are handled; the daily limits hold', async () => {
  const t = setup({ stories: [56, 57, 59, 63, 64, 66] });
  await coversList({ c: t.c, api: t.api });
  for (const id of [56, 57, 59, 63, 64, 66]) choose(t.c, id, good);
  coversToCheck({ c: t.c }).forEach((x) => pass(t.c, x));
  t.answers['propose-66'] = { status: 409, ok: false, body: { error: { code: 'duplicate', message: 'This image is already in the library (media #20), added by a person; ask an editor.' } } };
  t.answers['propose-64'] = { status: 503, ok: false, body: { error: { code: 'busy' } } };
  // Review finding: 502 commons_unavailable stored nothing (the site releases the key): tried again, never "unclear".
  t.answers['propose-63'] = { status: 502, ok: false, body: { error: { code: 'commons_unavailable', message: 'The image could not be downloaded from Commons' } } };
  t.answers['propose-59'] = { status: 500, ok: false, body: { error: { code: 'server_error' } } };
  t.answers['57'] = { status: 423, ok: false, body: { error: { code: 'desk_off', message: 'switched off' } } };
  const out = await send(t);
  assert.match(out[66], /refused at proposal: duplicate: This image is already in the library \(media #20\)/);
  assert.match(out[64], /nothing was done, tried again next run/);
  assert.match(out[63], /commons_unavailable.*nothing was done, tried again next run/);
  assert.match(out[59], /outcome unclear at proposal/);
  assert.match(out[57], /refused at attachment: desk_off/);
  const s = loadCoverState(t.c);
  assert.equal(s.stories[63].done, undefined);
  assert.equal(s.stories[63].unclear, undefined);
  assert.equal(s.stories[64].done, undefined);
  assert.equal(s.stories[59].done, true);
  assert.equal(s.stories[56].media_id, undefined, 'nothing more is attached once the desk is switched off');

  // A Commons outage stored nothing: a later run proposes the same choice again (the same key, released by the site).
  delete t.answers['propose-63'];
  await coversPropose({ c: t.c, api: t.api });
  assert.equal(loadCoverState(t.c).stories[63].proposal.id, 963);

  // The site's own daily limit stops the attach step; the checked proposal stays for a later run.
  const lim = setup({ stories: [70, 71] });
  await coversList({ c: lim.c, api: lim.api });
  for (const id of [70, 71]) choose(lim.c, id, good);
  coversToCheck({ c: lim.c }).forEach((x) => pass(lim.c, x));
  lim.answers['71'] = { status: 429, ok: false, body: { error: { code: 'cover_daily_limit', message: 'The daily limit of 12 covers is reached.' } } };
  const o = await send(lim);
  assert.match(o[71], /not sent: cover_daily_limit/);
  assert.deepEqual(posts(lim).filter((x) => x.role === 'publish').map((x) => x.path), ['/stories/71/cover'], 'nothing more is sent after the limit');
  assert.equal(loadCoverState(lim.c).stories[70].media_id, undefined);
  assert.equal(loadCoverState(lim.c).stories[71].done, undefined);

  const many = setup({ stories: Array.from({ length: COVER_LIMITS.maxCoversPerDay + 2 }, (_, i) => 100 + i) });
  await coversList({ c: many.c, api: many.api });
  for (let i = 0; i < COVER_LIMITS.maxCoversPerDay + 2; i++) choose(many.c, 100 + i, good);
  coversToCheck({ c: many.c }).forEach((x) => pass(many.c, x));
  await send(many);
  assert.equal(posts(many).filter((x) => x.role === 'research').length, COVER_LIMITS.maxCoversPerDay);
});

test('the covers stage works only from the pending list; a frozen choice is never replaced by a later file', async () => {
  const t = setup({ stories: [56, 59, 63] });
  await coversList({ c: t.c, api: t.api });
  choose(t.c, 56, good);
  choose(t.c, 59, { none: true, reason: 'nothing fits' });
  const [x] = coversToCheck({ c: t.c });
  pass(t.c, x);
  // 63 had no choice yet; 56 is frozen and checked; 59 is settled.
  assert.deepEqual(coversPending({ c: t.c }), [63]);
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(t.c.runner, 'pending.json'), 'utf8')), { ids: [63] });
  // A stage that wrote a new file for 56 anyway does not replace the checked choice.
  choose(t.c, 56, { ...good, alt: 'A different description of some other building in the capital city' });
  assert.deepEqual(coversToCheck({ c: t.c }), []);
  assert.equal(loadCoverState(t.c).stories[56].check_folder, x.folder);
  await send(t);
  assert.equal(posts(t).find((p) => p.role === 'research').body.alt, good.alt);
  assert.match(fs.readFileSync(path.join(plugin, 'commands', 'covers.md'), 'utf8'), /pending\.json/);
});

test('covers-report writes one plain line per story to the owner\'s log', async () => {
  const t = setup();
  await coversList({ c: t.c, api: t.api });
  choose(t.c, 56, good);
  choose(t.c, 59, { none: true, reason: 'nothing fits' });
  coversToCheck({ c: t.c }).forEach((x) => pass(t.c, x));
  await send(t);
  const r = coversReport({ c: t.c, desk: t.desk, date: DATE });
  assert.deepEqual(r, { added: 1, total: 2 });
  const log = fs.readFileSync(path.join(t.desk, 'NEWSROOM-LOG.md'), 'utf8');
  assert.match(log, /\[COVER ADDED\] story 56/);
  assert.match(log, /\[NO PHOTO\] story 59 .*nothing fits/);
});

test('the covers runner and its stages keep the newsroom guard pattern', () => {
  const ps = fs.readFileSync(path.join(plugin, 'runner', 'covers.ps1'), 'utf8');
  assert.doesNotMatch(ps, /[^\x00-\x7f]/, 'plain ASCII (Windows PowerShell 5.1 reads it as ANSI)');
  assert.match(ps, /Invoke-Runner "covers-list" @\("publish"\)/);
  assert.match(ps, /Invoke-Runner "covers-propose" @\("research"\)/);
  assert.match(ps, /Invoke-Runner "covers-verify" @\("verify"\)/);
  assert.match(ps, /Invoke-Runner "covers-submit" @\("publish"\)/);
  assert.doesNotMatch(ps, /@\("[a-z]+", ?"[a-z]+"/, 'one token per step');
  assert.match(ps, /Invoke-Stage "covers" "covers" \$Date @\(\$coverFiles\)/);
  assert.match(ps, /Invoke-Stage "check-cover" "covers-check\\\$folder" "\$Date \$storyId \$folder"/);
  assert.match(ps, /--permission-mode dontAsk/);
  assert.doesNotMatch(ps, /dangerously/);
  assert.match(fs.readFileSync(path.join(plugin, 'commands', 'check-cover.md'), 'utf8'), /cover-verifier/);
  assert.match(fs.readFileSync(path.join(plugin, 'commands', 'covers.md'), 'utf8'), /cover mode/);
  assert.match(fs.readFileSync(path.join(plugin, 'agents', 'image-rights.md'), 'utf8'), /## Cover mode/);
  const run = fs.readFileSync(path.join(plugin, 'bin', 'nm-run.mjs'), 'utf8');
  for (const step of ['covers-list', 'covers-pending', 'covers-to-check', 'covers-propose', 'covers-verify', 'covers-submit', 'covers-report']) assert.ok(run.includes(`'${step}'`), step);
});

// On Linux only pwsh counts: under WSL, powershell.exe is the Windows program reached through interop, which cannot
// use this checkout's Linux paths.
const shell = (process.platform === 'win32' ? ['powershell.exe', 'pwsh'] : ['pwsh'])
  .find((exe) => spawnSync(exe, ['-NoProfile', '-Command', '1'], { encoding: 'utf8' }).status === 0);
test('covers.ps1 parses', { skip: !shell && 'PowerShell not available' }, () => {
  const file = path.join(plugin, 'runner', 'covers.ps1').replace(/'/g, "''");
  const r = spawnSync(shell, ['-NoProfile', '-NonInteractive', '-Command',
    `$e=$null; [void][System.Management.Automation.Language.Parser]::ParseFile('${file}', [ref]$null, [ref]$e); $e.Count`], { encoding: 'utf8' });
  assert.equal(r.stdout.trim(), '0', r.stdout + r.stderr);
});
