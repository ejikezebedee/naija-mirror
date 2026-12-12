// Movements desk (owner decisions of 2026-12-12): the runner keeps the movement fields, runs the movements stage only
// when the owner's switch is on, respects the separate movement daily limit, and the plugin's files carry the new
// rules. The API is a scripted fake: SIMULATION, not the real server. Reads files only otherwise.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirs, preflight, prepare, submit, publish, loadState, serverShape, movementsDeskOn, packageIds, LIMITS } from '../bin/nm-run.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const DATE = '2026-12-12';
const NOW = new Date('2026-12-12T07:00:00Z');
const hash = (n) => String(n).repeat(64).slice(0, 64);

function setup({ sections = { movements_desk: true, movements_open: true }, movementsLeft = 1, remaining = 10 } = {}) {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-mv-'));
  const d = dirs(desk, DATE);
  const calls = [];
  const script = { publish: [], status: { sections, desk: { enabled: true, paused: false, remaining_today: remaining, daily_limit: 30, movements_remaining_today: movementsLeft, movement_daily_limit: 6 } } };
  let next = 100;
  const api = async ({ role, method, path: p, body = null }) => {
    calls.push({ role, method, path: p, body: body ? JSON.parse(body) : null });
    if (p === '/status') return { status: 200, ok: true, body: script.status };
    if (p.startsWith('/stories?')) return { status: 200, ok: true, body: { stories: [] } };
    if (p === '/packages/check') return { status: 200, ok: true, body: { ok: true, reasons: [] } };
    if (p === '/packages') { const id = next++; return { status: 201, ok: true, body: { package: { id, content_hash: hash(id % 10) } } }; }
    if (/\/verification$/.test(p)) return { status: 200, ok: true, body: { package: { status: 'verified' } } };
    if (/\/publish$/.test(p)) { const r = script.publish.shift() ?? { status: 200 }; return { ok: r.status === 200, retryAfter: r.retryAfter ?? null, body: r.status === 200 ? { outcome: 'published', article: { id: 9, url: `https://thenaijamirror.com/news/${p}` } } : { error: { code: r.code, message: 'held' } }, ...r }; }
    return { status: 404, ok: false, body: { error: { code: 'not_found' } } };
  };
  return { desk, d, api, calls, script };
}
const write = (d, sub, name, data) => { fs.mkdirSync(path.dirname(path.join(d[sub], name)), { recursive: true }); fs.writeFileSync(path.join(d[sub], name), typeof data === 'string' ? data : JSON.stringify(data)); };
const pkg = (headline, extra = {}) => JSON.stringify({ headline, summary: 's', body: 'b', section: 'politics', kind: 'news', event_date: DATE, sources: [{ id: 's1', outlet: 'Premium Times' }], claims: [], ...extra });
const NEUTRAL = { claims_attributed: true, sides_represented: true, no_loaded_language: true, facts_separate_from_analysis: true };
const verdict = (d, id) => write(d, 'verify', path.join(id, `ver-${id}.json`), { verdict: 'pass', unsupported_statements: [], fabricated_or_unreachable: [], date_problems: [], copy_problems: [], neutrality: NEUTRAL });

test('the runner keeps a statement source\'s movement and a claim\'s attribution, and still drops unknown keys', () => {
  const shaped = serverShape({
    headline: 'h', movement: true,
    sources: [{ id: 's1', url: 'https://ipob.org/x', type: 'movement_statement', movement: 'IPOB', extra: 1 }],
    claims: [{ id: 'k1', text: 'IPOB said ...', source_ids: ['s1'], attributed_to: 'IPOB', extra: 2 }],
  });
  assert.equal(shaped.sources[0].movement, 'IPOB');
  assert.equal(shaped.sources[0].type, 'movement_statement');
  assert.equal(shaped.claims[0].attributed_to, 'IPOB');
  assert.equal(shaped.sources[0].extra, undefined);
  assert.equal(shaped.claims[0].extra, undefined);
});

test('the movements stage runs only when the saved status shows the owner\'s switch on', async () => {
  for (const [sections, on] of [[{ movements_desk: true, movements_open: true }, true], [{ movements_desk: false, movements_open: false }, false],
    [{ movements_desk: true, movements_open: false }, false], [{}, false], [{ movements_desk: 'true', movements_open: true }, false]]) {
    const t = setup({ sections });
    await preflight({ d: t.d, api: t.api, now: NOW });
    assert.equal(movementsDeskOn(t.d), on, JSON.stringify(sections));
    const out = execFileSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'movements-desk', '--desk', t.desk, '--date', DATE], { encoding: 'utf8', env: { ...process.env, NM_RESEARCH_TOKEN: '', NM_VERIFY_TOKEN: '', NM_PUBLISH_TOKEN: '' } });
    assert.equal(out.trim(), on ? 'movements' : '', JSON.stringify(sections));
    assert.match(out.trim(), /^([a-z0-9][a-z0-9-]{0,39})?$/, 'a value the PowerShell list step accepts');
  }
  const none = setup();
  assert.equal(movementsDeskOn(none.d), false, 'no saved status: off');
});

test('submit keeps to the separate movement daily limit; other stories still go', async () => {
  const t = setup({ movementsLeft: 1 });
  await preflight({ d: t.d, api: t.api, now: NOW });
  write(t.d, 'work', 'pkg-m1.json', pkg('Movement story one', { section: 'autonomist-movements', movement: true }));
  write(t.d, 'work', 'pkg-m2.json', pkg('Movement story two', { section: 'autonomist-movements', movement: true }));
  write(t.d, 'work', 'pkg-c1.json', pkg('Ordinary story'));
  await prepare({ d: t.d, api: t.api });
  await submit({ d: t.d, api: t.api });
  const s = loadState(t.d);
  const submitted = ['m1', 'm2', 'c1'].filter((id) => s.packages[id].package_id);
  assert.ok(submitted.includes('c1'));
  assert.equal(submitted.filter((id) => id.startsWith('m')).length, 1, 'only one movement story fits today');
  const held = ['m1', 'm2'].find((id) => !s.packages[id].package_id);
  assert.match(s.packages[held].outcome, /movement daily limit/);
});

test('a movement daily limit hold at publish holds only that story, not the run', async () => {
  const t = setup({ movementsLeft: 5 });
  await preflight({ d: t.d, api: t.api, now: NOW });
  write(t.d, 'work', 'candidates.json', [{ id: 'm1' }, { id: 'c1' }]);
  write(t.d, 'work', 'pkg-m1.json', pkg('Movement story one', { section: 'autonomist-movements', movement: true }));
  write(t.d, 'work', 'pkg-c1.json', pkg('Ordinary story'));
  await prepare({ d: t.d, api: t.api });
  await submit({ d: t.d, api: t.api });
  verdict(t.d, 'm1'); verdict(t.d, 'c1');
  t.script.publish.push({ status: 429, code: 'movement_daily_limit', retryAfter: 40000 }, { status: 200 });
  await publish({ d: t.d, api: t.api, sleep: async () => {} });
  const s = loadState(t.d);
  assert.match(s.packages.m1.outcome, /held: movement daily limit/);
  assert.equal(s.packages.m1.final, true, 'review round 1, finding 12: final, so it takes no general room later');
  assert.equal(s.packages.c1.outcome, 'published');
  assert.ok(!s.stopped, 'the run is not stopped');
});

test('review round 1, finding 11: movement packages are ordered by their own candidates file and get checks and submit room', async () => {
  const t = setup({ movementsLeft: 1, remaining: 1 });
  await preflight({ d: t.d, api: t.api, now: NOW });
  const generals = Array.from({ length: LIMITS.extraCandidates + 2 }, (_, i) => `c${i + 1}`);
  write(t.d, 'work', 'candidates.json', generals.map((id) => ({ id })));
  write(t.d, 'work', 'movement-candidates.json', [{ id: 'm2' }, { id: 'm1' }]);
  for (const id of generals) write(t.d, 'work', `pkg-${id}.json`, pkg(`Ordinary story ${id}`));
  write(t.d, 'work', 'pkg-m1.json', pkg('Movement story one', { section: 'autonomist-movements', movement: true }));
  write(t.d, 'work', 'pkg-m2.json', pkg('Movement story two', { section: 'autonomist-movements', movement: true }));
  assert.deepEqual(packageIds(t.d).slice(-2), ['m2', 'm1'], 'movement candidates set their order, after the general ones');
  await prepare({ d: t.d, api: t.api });
  let s = loadState(t.d);
  assert.equal(s.packages.m2.check.ok, true, 'one movement package keeps its place in the check cap');
  assert.match(s.packages[generals.at(-1)].check.reasons[0], /not checked/);
  await submit({ d: t.d, api: t.api });
  s = loadState(t.d);
  assert.ok(s.packages.m2.package_id, 'the movement package gets the room kept for it');
  assert.ok(!s.packages.c1.package_id);
  assert.match(s.packages.c1.outcome, /kept for movement stories/);
});

test('the runner script runs the movements stage after research, only when the switch is on, and stays ASCII', () => {
  const ps = read(plugin, 'runner', 'newsroom.ps1');
  assert.ok(/^[\x00-\x7F]*$/.test(ps));
  const research = ps.indexOf('Invoke-Stage "research" "work"');
  const gate = ps.indexOf('if (@(Get-RunnerList "movements-desk").Count -gt 0) {');
  const stage = ps.indexOf('Invoke-Stage "movements" "work"');
  const prep = ps.indexOf('Invoke-Runner "prepare" @("research")');
  assert.ok(research > 0 && research < gate && gate < stage && stage < prep, 'research, switch check, movements stage, prepare');
});

test('the movements command and agent exist and carry the owner\'s decisions', () => {
  const cmd = read(plugin, 'commands', 'movements.md');
  assert.match(cmd, /movements_desk/);
  assert.match(cmd, /movements-editor/);
  assert.match(cmd, /Report them, attributed/);
  assert.match(cmd, /could not independently confirm/);
  const agent = read(plugin, 'agents', 'movements-editor.md');
  assert.match(agent, /^name: movements-editor$/m);
  assert.match(agent, /72 hours/);
  assert.match(agent, /mainstream/);
  assert.match(agent, /coverage-rotation\.md/);
  assert.match(agent, /movement-candidates\.json/);
});

test('the guardrails, package skill, reporter and verifier carry the new movement rules', () => {
  const guard = read(plugin, 'skills', 'editorial-style', 'references', 'autonomist-movements.md');
  assert.doesNotMatch(guard, /never their own statements/i);
  for (const rule of [/Report them, attributed/, /"Automatic"/, /movement_statement/, /attributed_to/, /\(not linked\)/, /could not independently confirm/i, /movements_desk/, /flag, emblem, insignia/]) assert.match(guard, rule);
  const pkgSkill = read(plugin, 'skills', 'newsroom-package', 'SKILL.md');
  for (const rule of [/movement_statement/, /attributed_to/, /movements_remaining_today/, /could not independently confirm/, /not linked/]) assert.match(pkgSkill, rule);
  assert.doesNotMatch(pkgSkill, /waits in Review for a person/);
  assert.match(read(plugin, 'agents', 'reporter.md'), /attributed_to/);
  const verifier = read(plugin, 'agents', 'verifier.md');
  assert.match(verifier, /genuine/);
  assert.match(verifier, /not linked/);
  assert.match(read(plugin, 'agents', 'discovery-editor.md'), /movements desk/);
});

test('the server\'s movement websites carry a citation each in the config', () => {
  const config = read(plugin, '..', 'config', 'autonomist_movements.php');
  const block = /'movement_domains' => \[([\s\S]*?)\n    \],/.exec(config)[1];
  const added = block.split('\n').filter((l) => /^\s+'[a-z0-9.-]+',\s*\/\//.test(l));
  assert.ok(added.length >= 11);
  for (const line of added) assert.match(line, /Wikipedia|infobox|External links/i, line.trim());
});
