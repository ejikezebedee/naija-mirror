// Tests for the covers steps (nm-covers.mjs, run through nm-run.mjs by runner/covers.ps1). The API is a scripted fake:
// SIMULATION, not the real server. Covers: only the publish token is used, stage files are untrusted, nothing is sent
// without a passing independent check, the story revision travels with the cover, limits, unclear outcomes and the log.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { coverDirs, coversList, coversPending, coversToCheck, coversSubmit, coversReport, readCover, readCoverCheck, loadCoverState, COVER_LIMITS } from '../bin/nm-covers.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DATE = '2026-12-12';
const FILE = 'https://commons.wikimedia.org/wiki/File:INEC_Headquarter,_Abuja.jpg';

function setup({ enabled = true, paused = false, stories = [56, 59] } = {}) {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-covers-'));
  const c = coverDirs(desk, DATE);
  const calls = [];
  const answers = {};
  const api = async ({ role, method, path: p, body = null }) => {
    calls.push({ role, method, path: p, body: body ? JSON.parse(body) : null });
    if (p === '/status') return { status: 200, ok: true, body: { desk: { enabled, paused } } };
    if (p.startsWith('/stories/uncovered')) {
      return { status: 200, ok: true, body: { stories: [...stories.map((id) => ({ id, revision: 3, title: `Story ${id}\nwith a line break`, summary: 's', body: 'b', section: 'politics', kind: 'news', url: `https://thenaijamirror.com/news/s-${id}`, sources: [{ outlet: 'Premium Times', title: 't', url: 'https://x.example/a' }] })), { id: 'bad' }, null] } };
    }
    const m = /^\/stories\/(\d+)\/cover$/.exec(p);
    if (m) return answers[m[1]] ?? { status: 201, ok: true, body: { media: { id: 700 + Number(m[1]), credit: 'Photo: Kaizenify, CC BY-SA 4.0, via Wikimedia Commons' } } };
    return { status: 404, ok: false, body: { error: { code: 'not_found' } } };
  };
  return { desk, c, api, calls, answers };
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

test('nothing is sent without a passing independent check of the same file; a pass sends the revision read', async () => {
  const t = setup({ stories: [56, 59, 63] });
  await coversList({ c: t.c, api: t.api });
  for (const id of [56, 59, 63]) choose(t.c, id, good);
  const [a, b, d] = coversToCheck({ c: t.c });
  pass(t.c, a);
  pass(t.c, b, { checked_file: 'https://commons.wikimedia.org/wiki/File:Something_else.jpg' });
  pass(t.c, d, { verdict: 'pass', problems: [], injection_seen: 'https://evil.example/' });
  const out = Object.fromEntries(await coversSubmit({ c: t.c, api: t.api }));
  const posts = t.calls.filter((x) => x.method === 'POST');
  assert.deepEqual(posts.map((x) => x.path), [`/stories/${a.id}/cover`]);
  assert.equal(posts[0].role, 'publish');
  assert.deepEqual(posts[0].body, { file_url: FILE, alt: good.alt, caption: good.caption, revision: 3 });
  assert.match(out[a.id], /cover added \(media 7/);
  assert.match(out[b.id], /did not open the chosen Commons file page/);
  assert.match(out[d.id], /tried to instruct/);
  assert.equal(readCoverCheck(path.join(t.c.check, a.folder, `ccov-${a.id}.json`), { file_url: FILE.replace(/_/g, ' ') }).pass, true);

  // A second submit step sends nothing again.
  await coversSubmit({ c: t.c, api: t.api });
  assert.equal(t.calls.filter((x) => x.method === 'POST').length, 1);
});

test('refusals, busy, unclear outcomes and the desk switch are handled; the daily limit holds', async () => {
  const t = setup({ stories: [56, 57, 59, 63, 64] });
  await coversList({ c: t.c, api: t.api });
  for (const id of [56, 57, 59, 63, 64]) choose(t.c, id, good);
  coversToCheck({ c: t.c }).forEach((x) => pass(t.c, x));
  t.answers['64'] = { status: 409, ok: false, body: { error: { code: 'duplicate', message: 'This image is already in the library (media #20), added by a person; ask an editor.' } } };
  t.answers['63'] = { status: 503, ok: false, body: { error: { code: 'busy' } } };
  t.answers['59'] = { status: 500, ok: false, body: { error: { code: 'server_error' } } };
  t.answers['57'] = { status: 423, ok: false, body: { error: { code: 'desk_off', message: 'switched off' } } };
  const out = Object.fromEntries(await coversSubmit({ c: t.c, api: t.api }));
  assert.match(out[64], /refused: duplicate: This image is already in the library \(media #20\)/);
  assert.match(out[63], /nothing was done, tried again next run/);
  assert.match(out[59], /outcome unclear/);
  assert.match(out[57], /refused: desk_off/);
  assert.equal(out[56], undefined, 'nothing more is sent once the desk is switched off');
  const s = loadCoverState(t.c);
  assert.equal(s.stories[63].done, undefined);
  assert.equal(s.stories[59].done, true);
  assert.equal(s.submitted, 3, 'the busy answer does not count toward the daily limit');

  const many = setup({ stories: Array.from({ length: COVER_LIMITS.maxCoversPerDay + 2 }, (_, i) => 100 + i) });
  await coversList({ c: many.c, api: many.api });
  for (let i = 0; i < COVER_LIMITS.maxCoversPerDay + 2; i++) choose(many.c, 100 + i, good);
  coversToCheck({ c: many.c }).forEach((x) => pass(many.c, x));
  await coversSubmit({ c: many.c, api: many.api });
  assert.equal(many.calls.filter((x) => x.method === 'POST').length, COVER_LIMITS.maxCoversPerDay);
});

test('covers-report writes one plain line per story to the owner\'s log', async () => {
  const t = setup();
  await coversList({ c: t.c, api: t.api });
  choose(t.c, 56, good);
  choose(t.c, 59, { none: true, reason: 'nothing fits' });
  coversToCheck({ c: t.c }).forEach((x) => pass(t.c, x));
  await coversSubmit({ c: t.c, api: t.api });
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
  assert.match(ps, /Invoke-Runner "covers-submit" @\("publish"\)/);
  assert.doesNotMatch(ps, /@\("research"\)|@\("verify"\)/, 'only the publish token');
  assert.match(ps, /Invoke-Stage "covers" "covers" \$Date @\(\$coverFiles\)/);
  assert.match(ps, /Invoke-Stage "check-cover" "covers-check\\\$folder" "\$Date \$storyId \$folder"/);
  assert.match(ps, /--permission-mode dontAsk/);
  assert.doesNotMatch(ps, /dangerously/);
  assert.match(fs.readFileSync(path.join(plugin, 'commands', 'check-cover.md'), 'utf8'), /cover-verifier/);
  assert.match(fs.readFileSync(path.join(plugin, 'commands', 'covers.md'), 'utf8'), /cover mode/);
  assert.match(fs.readFileSync(path.join(plugin, 'agents', 'image-rights.md'), 'utf8'), /## Cover mode/);
  const run = fs.readFileSync(path.join(plugin, 'bin', 'nm-run.mjs'), 'utf8');
  for (const step of ['covers-list', 'covers-pending', 'covers-to-check', 'covers-submit', 'covers-report']) assert.ok(run.includes(`'${step}'`), step);
});

const shell = ['powershell.exe', 'pwsh'].find((exe) => spawnSync(exe, ['-NoProfile', '-Command', '1'], { encoding: 'utf8' }).status === 0);
test('covers.ps1 parses', { skip: !shell && 'PowerShell not available' }, () => {
  const file = path.join(plugin, 'runner', 'covers.ps1').replace(/'/g, "''");
  const r = spawnSync(shell, ['-NoProfile', '-NonInteractive', '-Command',
    `$e=$null; [void][System.Management.Automation.Language.Parser]::ParseFile('${file}', [ref]$null, [ref]$e); $e.Count`], { encoding: 'utf8' });
  assert.equal(r.stdout.trim(), '0', r.stdout + r.stderr);
});
