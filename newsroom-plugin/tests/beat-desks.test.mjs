// Beat desks (task NB, owner's request of 2026-12-12: "assign news publishing to another multiple agents readers are
// waiting for news from different countries ... news need to be coming live at the sametime"). Several runner processes
// work in parallel, each on its own region, in its own desk folder <main desk>\beats\<beat>.
// No Claude, no network, no server, no real token: the PowerShell tests point the runner at an empty key folder, so it
// stops at preflight before any AI stage or web request.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { check } from '../hooks/guard-rules.mjs';
import * as nm from '../bin/nm-run.mjs';

const { dirs } = nm;

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const BEATS = ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo', 'oceania', 'science', 'accountability'];
const DATE = '2026-12-12';

// A main desk with two beat desks inside it, under a folder name with a space (as the owner's paths have).
const base = fs.mkdtempSync(path.join(os.tmpdir(), 'nm beats-'));
const main = path.join(base, 'Naija Mirror Newsroom');
const africa = path.join(main, 'beats', 'africa');
const asia = path.join(main, 'beats', 'asia');
for (const desk of [main, africa, asia]) {
  fs.mkdirSync(path.join(desk, 'run', DATE, 'work'), { recursive: true });
  fs.mkdirSync(path.join(desk, 'run', DATE, 'runner'), { recursive: true });
  fs.writeFileSync(path.join(desk, 'NEWSROOM.md'), 'x');
  fs.writeFileSync(path.join(desk, 'NEWSROOM-LOG.md'), 'x');
  fs.writeFileSync(path.join(desk, 'run', DATE, 'work', 'pkg-c1.json'), '{}');
}
fs.writeFileSync(path.join(main, 'beats-notes.md'), 'x');
// The guard tests use a stand-in plugin folder, as guard.test.mjs does (a checkout inside a .claude folder, such as a
// worktree, would be refused by the secret-name rule).
const guardPlugin = path.join(base, 'plugin');
fs.mkdirSync(path.join(guardPlugin, 'skills', 'source-intelligence'), { recursive: true });
fs.writeFileSync(path.join(guardPlugin, 'skills', 'source-intelligence', 'SKILL.md'), 'x');
const rootsFor = (desk, extra = {}) => ({ desk, plugin: guardPlugin, write: path.join(desk, 'run', DATE, 'work'), read: null, ...extra });
const run = (roots, tool_name, tool_input) => check({ tool_name, tool_input, cwd: roots.desk }, roots);

test('guard: a beat desk\'s stages reach only that beat desk and the plugin', () => {
  const r = rootsFor(africa);
  assert.equal(run(r, 'Read', { file_path: path.join(africa, 'NEWSROOM.md') }), null);
  assert.equal(run(r, 'Read', { file_path: 'NEWSROOM-LOG.md' }), null, 'relative to the beat desk');
  assert.equal(run(r, 'Read', { file_path: path.join(africa, 'run', DATE, 'work', 'pkg-c1.json') }), null);
  assert.equal(run(r, 'Read', { file_path: path.join(guardPlugin, 'skills', 'source-intelligence', 'SKILL.md') }), null);
  assert.equal(run(r, 'Write', { file_path: path.join(africa, 'run', DATE, 'work', 'pkg-c2.json') }), null);
  assert.equal(run(r, 'Grep', { pattern: 'headline', path: path.join(africa, 'run', DATE, 'work') }), null);
  for (const p of [
    path.join(main, 'NEWSROOM.md'),
    path.join(main, 'NEWSROOM-LOG.md'),
    path.join(main, 'run', DATE, 'work', 'pkg-c1.json'),
    path.join(asia, 'run', DATE, 'work', 'pkg-c1.json'),
    path.join(africa, '..', 'asia', 'NEWSROOM.md'),
    '../asia/NEWSROOM.md',
    '../../NEWSROOM.md',
  ]) assert.ok(run(r, 'Read', { file_path: p }), p);
  assert.ok(run(r, 'Write', { file_path: path.join(main, 'run', DATE, 'work', 'pkg-c9.json') }));
  assert.ok(run(r, 'Write', { file_path: path.join(asia, 'run', DATE, 'work', 'pkg-c9.json') }));
  assert.ok(run(r, 'Write', { file_path: path.join(africa, 'run', DATE, 'runner', 'beat.lock') }), 'the lock is not writable');
  assert.ok(run(r, 'Grep', { pattern: 'x', path: path.join(main, 'run') }));
  assert.ok(run(r, 'Glob', { pattern: '**/*.json', path: main }));
});

test('guard: a beat desk\'s verification stage with its read list stays inside its frozen files', () => {
  const submitted = path.join(africa, 'run', DATE, 'submitted');
  const r = rootsFor(africa, { write: path.join(africa, 'run', DATE, 'verify', 'c1'), read: [path.join(submitted, 'pkg-c1.json')] });
  assert.equal(run(r, 'Read', { file_path: path.join(submitted, 'pkg-c1.json') }), null);
  assert.ok(run(r, 'Read', { file_path: path.join(africa, 'run', DATE, 'work', 'pkg-c1.json') }));
  assert.ok(run(r, 'Read', { file_path: path.join(main, 'run', DATE, 'work', 'pkg-c1.json') }));
});

test('guard: the main desk\'s stages cannot reach the beat desks inside it', () => {
  const r = rootsFor(main);
  assert.equal(run(r, 'Read', { file_path: path.join(main, 'NEWSROOM.md') }), null);
  assert.equal(run(r, 'Read', { file_path: path.join(main, 'beats-notes.md') }), null, 'a name that only starts with "beats"');
  for (const p of [
    path.join(africa, 'NEWSROOM-LOG.md'),
    path.join(africa, 'run', DATE, 'work', 'pkg-c1.json'),
    path.join(main, 'beats'),
    'beats/asia/NEWSROOM.md',
    'BEATS/asia/NEWSROOM.md',
    // A backslash separates folders only on Windows. On Linux (the server runner) it is an ordinary character of a
    // file name, so this names one file in the main desk itself, outside beats, and the guard rightly lets it through.
    ...(process.platform === 'win32' ? ['BEATS\\asia\\NEWSROOM.md'] : []),
  ]) assert.ok(run(r, 'Read', { file_path: p }), p);
  assert.ok(run(r, 'Glob', { pattern: '**/*.json', path: path.join(main, 'beats') }));
  assert.ok(run(r, 'Grep', { pattern: 'x', path: path.join(africa, 'run') }));
  assert.ok(run(r, 'Write', { file_path: path.join(africa, 'run', DATE, 'work', 'pkg-c9.json') }, rootsFor(main, { write: path.join(main, 'beats') })));
});

test('guard (review of task NB): the main desk\'s stages cannot list the beat desks\' file names with Glob or Grep', () => {
  const r = rootsFor(main);
  const refused = [
    { pattern: 'beats/**/*' },
    { pattern: 'beats/africa/run/**' },
    { pattern: 'BEATS./africa/*' },
    { pattern: './beats/**' },
    { pattern: '**/*' },
    { pattern: '**/*.json' },
    { pattern: '**' },
    { pattern: '*/NEWSROOM.md' },
    { pattern: '{beats,run}/**' },
    { pattern: '@(beats)/**' },
    { pattern: 'b?ats/**' },
    { pattern: '**/*', path: main },
    { pattern: '**/*.md', path: main },
    { pattern: '**/*.json', path: path.join(main, 'run', '..') },
    { pattern: `${main.replace(/\\/g, '/')}/**/*.json` },
    { pattern: `${main.replace(/\\/g, '/')}/b*ts/**` },
    { pattern: `${main.replace(/\\/g, '/')}/beats/africa/*` },
  ];
  for (const input of refused) assert.ok(run(r, 'Glob', input), JSON.stringify(input));
  assert.ok(run(r, 'Grep', { pattern: 'x' }), 'Grep from the desk root');
  assert.ok(run(r, 'Grep', { pattern: 'x', path: main, glob: 'run/**' }));
  const allowed = [
    { pattern: 'run/**/*.json' },
    { pattern: `run/${DATE}/work/*.json` },
    { pattern: 'NEWSROOM.md' },
    { pattern: '*.md' },
    { pattern: '**/*.json', path: path.join(main, 'run') },
    { pattern: `${main.replace(/\\/g, '/')}/run/**/*.json` },
    { pattern: `${guardPlugin.replace(/\\/g, '/')}/skills/**/SKILL.md` },
  ];
  for (const input of allowed) assert.equal(run(r, 'Glob', input), null, JSON.stringify(input));
  assert.equal(run(r, 'Grep', { pattern: 'x', path: path.join(main, 'run') }), null);
  // A beat desk searches its own folder the same way: by its run\ folder, not by a wildcard from its root.
  const b = rootsFor(africa);
  assert.equal(run(b, 'Glob', { pattern: `run/${DATE}/work/*.json` }), null);
  assert.equal(run(b, 'Glob', { pattern: '**/*.json', path: path.join(africa, 'run') }), null);
  assert.ok(run(b, 'Glob', { pattern: '**/*.json' }));
});

// A scripted fake of the newsroom API (SIMULATION, not the real server), enough for prepare and submit.
function fakeDesk({ remaining = 30, beat = null } = {}) {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm beat-api-'));
  const d = dirs(desk, DATE);
  if (beat) d.beat = beat;
  const calls = [];
  const fake = { refuse: new Set(), checkDown: false };
  let next = 100;
  const api = async ({ method, path: p, body = null }) => {
    const b = body ? JSON.parse(body) : null;
    calls.push({ method, path: p, headline: b?.headline ?? null });
    if (p === '/status') return { status: 200, ok: true, body: { desk: { enabled: true, paused: false, remaining_today: remaining, daily_limit: 30 } } };
    if (p.startsWith('/stories?')) return { status: 200, ok: true, body: { stories: [] } };
    if (p === '/packages/check') {
      if (fake.checkDown) return { status: 0, ok: false, body: { error: { code: 'network' } } };
      return fake.refuse.has(b.headline)
        ? { status: 200, ok: true, body: { ok: false, reasons: ['duplicates: looks like a duplicate of package #7, which is still open'] } }
        : { status: 200, ok: true, body: { ok: true, reasons: [] } };
    }
    if (p === '/packages') { const id = next++; return { status: 201, ok: true, body: { package: { id, content_hash: 'a'.repeat(64) } } }; }
    return { status: 404, ok: false, body: { error: { code: 'not_found' } } };
  };
  const story = (i) => ({ headline: `Story number ${i} about place ${i * 7}`, summary: 's', body: 'b', section: 'world', kind: 'news', event_date: DATE,
    sources: [{ id: 's1', url: `https://example${i}.test/a/${i}`, outlet: 'O', title: 't', excerpt: 'e' }], claims: [] });
  const add = (n) => { for (let i = 1; i <= n; i++) { fs.mkdirSync(d.work, { recursive: true }); fs.writeFileSync(path.join(d.work, `pkg-c${i}.json`), JSON.stringify(story(i))); } };
  return { d, api, calls, fake, add, story };
}
const count = (t, p) => t.calls.filter((c) => c.path === p).length;

test('nm-run (review of task NB): a beat run checks at most its share + 3 and submits at most its share', async () => {
  assert.deepEqual([0, 1, 2, 5, 7, 19, 20, 30].map(nm.beatShare), [0, 1, 1, 3, 4, 10, 10, 10]);
  assert.equal(nm.LIMITS.beatMaxStories, 10);
  assert.equal(nm.LIMITS.beatExtraCandidates, 3);
  assert.deepEqual(nm.BEATS, BEATS);

  // Late in the day (5 left): the africa beat may take 3, so 2 are left for the other desks.
  const late = fakeDesk({ remaining: 5, beat: 'africa' });
  const pre = await nm.preflight({ d: late.d, api: late.api, now: new Date(`${DATE}T08:00:00Z`) });
  assert.match(pre.message, /beat africa: at most 3 of them in this run/);
  assert.equal(nm.loadState(late.d).beat_share, 3);
  late.add(8);
  await nm.prepare({ d: late.d, api: late.api });
  assert.equal(count(late, '/packages/check'), 6, 'share 3 + 3');
  assert.match(nm.loadState(late.d).packages.c7.check.reasons[0], /at most 6 packages are checked per run \(this beat's share of 3 \+ 3\)/);
  await nm.submit({ d: late.d, api: late.api });
  const s = nm.loadState(late.d);
  assert.equal(count(late, '/packages'), 3);
  assert.equal(Object.values(s.packages).filter((e) => e.package_id).length, 3);
  assert.match(s.packages.c4.outcome, /this beat's share of today's stories is used \(at most 3 in one beat run\)/);

  // A busy morning (30 left) and a discovery stage that ignored its limit (20 packages): 13 checked, 10 submitted.
  const busy = fakeDesk({ remaining: 30, beat: 'asia' });
  await nm.preflight({ d: busy.d, api: busy.api, now: new Date(`${DATE}T08:00:00Z`) });
  busy.add(20);
  await nm.prepare({ d: busy.d, api: busy.api });
  assert.equal(count(busy, '/packages/check'), 13);
  await nm.submit({ d: busy.d, api: busy.api });
  assert.equal(count(busy, '/packages'), 10);

  // The main desk keeps its own limits: today's room + 5 checked, today's room submitted.
  const mainDesk = fakeDesk({ remaining: 5 });
  await nm.preflight({ d: mainDesk.d, api: mainDesk.api, now: new Date(`${DATE}T08:00:00Z`) });
  assert.equal(nm.loadState(mainDesk.d).beat_share, undefined);
  mainDesk.add(12);
  await nm.prepare({ d: mainDesk.d, api: mainDesk.api });
  assert.equal(count(mainDesk, '/packages/check'), 10);
  await nm.submit({ d: mainDesk.d, api: mainDesk.api });
  assert.equal(count(mainDesk, '/packages'), 5);
});

test('nm-run (review of task NB): a package the site\'s check now refuses (another desk took the story) is not submitted', async () => {
  const t = fakeDesk({ remaining: 30, beat: 'americas' });
  await nm.preflight({ d: t.d, api: t.api, now: new Date(`${DATE}T08:00:00Z`) });
  t.add(3);
  await nm.prepare({ d: t.d, api: t.api });
  assert.equal(count(t, '/packages/check'), 3);
  // Meanwhile (during the revise stage) another desk submitted stories 1 and 3.
  t.fake.refuse.add(t.story(1).headline);
  t.fake.refuse.add(t.story(3).headline);
  await nm.submit({ d: t.d, api: t.api });
  const s = nm.loadState(t.d);
  assert.deepEqual(t.calls.filter((c) => c.path === '/packages').map((c) => c.headline), [t.story(2).headline], 'only story 2 is sent');
  assert.equal(count(t, '/packages/check'), 6, 'each package is checked once more just before submission');
  for (const id of ['c1', 'c3']) {
    assert.equal(s.packages[id].package_id, undefined);
    assert.match(s.packages[id].outcome, /not submitted: the site's check, run again just before submission, now refuses it \(duplicates: looks like a duplicate of package #7/);
    assert.match(s.packages[id].outcome, /another desk has probably submitted or published the same story meanwhile/);
  }
  assert.ok(s.packages.c2.package_id);

  // When the check itself cannot be run, the submission goes ahead as before.
  const u = fakeDesk({ remaining: 30 });
  await nm.preflight({ d: u.d, api: u.api, now: new Date(`${DATE}T08:00:00Z`) });
  u.add(1);
  await nm.prepare({ d: u.d, api: u.api });
  u.fake.checkDown = true;
  await nm.submit({ d: u.d, api: u.api });
  assert.equal(count(u, '/packages'), 1);
});

test('nm-run: --beat must be one of the nine beats', () => {
  const fresh = path.join(main, 'beats', 'igbo');
  fs.mkdirSync(fresh, { recursive: true });
  const env = { ...process.env, NM_TOKEN_RESEARCH: '', NM_TOKEN_VERIFY: '', NM_TOKEN_PUBLISH: '' };
  const cli = (beat) => spawnSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'to-verify', '--desk', fresh, '--date', DATE, '--beat', beat], { encoding: 'utf8', env });
  for (const bad of ['mars', 'Africa', '../x', '']) {
    const r = cli(bad);
    assert.equal(r.status, 2, bad);
    assert.match(r.stderr, /usage: .*--beat <africa\|asia\|americas\|europe-mideast\|nigeria\|igbo\|oceania\|science\|accountability>/);
  }
  assert.equal(cli('igbo').status, 0);
});

test('nm-run: a nested beat desk path (with spaces) keeps every file inside the beat desk', () => {
  const d = dirs(path.resolve(africa), DATE);
  for (const p of Object.values(d)) assert.ok(p.startsWith(path.join(africa, 'run', DATE)), p);
  const fresh = path.join(main, 'beats', 'americas');
  fs.mkdirSync(fresh, { recursive: true });
  const before = read(main, 'NEWSROOM-LOG.md');
  const env = { ...process.env, NM_TOKEN_RESEARCH: '', NM_TOKEN_VERIFY: '', NM_TOKEN_PUBLISH: '' };
  const list = spawnSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'to-verify', '--desk', fresh, '--date', DATE], { encoding: 'utf8', env });
  assert.equal(list.status, 0, list.stderr);
  assert.equal(list.stdout, '');
  const rep = spawnSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'report', '--desk', fresh, '--date', DATE], { encoding: 'utf8', env });
  assert.equal(rep.status, 0, rep.stderr);
  assert.match(read(fresh, 'NEWSROOM-LOG.md'), /## 2026-12-12 \(automated newsroom v2\)[\s\S]*Summary: 0 published/);
  assert.equal(read(main, 'NEWSROOM-LOG.md'), before, 'the main desk\'s log is not touched');
});

test('newsroom.ps1: -Beat is checked against the allowlist and skips only movements and corrections', () => {
  const ps = read(plugin, 'runner', 'newsroom.ps1');
  const lock = read(plugin, 'runner', 'beat-lock.ps1');
  assert.match(lock, new RegExp(`\\$NewsroomBeats = @\\(${BEATS.map((b) => `"${b}"`).join(', ')}\\)`));
  assert.match(lock, /-ccontains \$Name/, 'exact, case-sensitive match');
  assert.match(ps, /if \(-not \(Test-BeatName \$Beat\)\) \{[\s\S]*?exit 2/);
  assert.ok(ps.indexOf('Test-BeatName $Beat') < ps.indexOf('New-Item'), 'checked before any folder is made');
  assert.ok(ps.indexOf('Test-BeatName $Beat') < ps.indexOf('Write-Log "===='), 'checked before anything is logged');
  assert.match(ps, /\$Desk = Join-Path \$MainDesk "beats\\\$Beat"/);
  assert.match(ps, /Copy-Item -LiteralPath \(Join-Path \$MainDesk "NEWSROOM\.md"\) -Destination \(Join-Path \$Desk "NEWSROOM\.md"\)/);
  assert.match(ps, /Invoke-Stage "research" "work" "\$Date beat=\$Beat"/);
  assert.match(ps, /if \(\$Beat\) \{\s*Write-Log "beat desk: movements stage skipped[^"]*"\s*\} elseif \(@\(Get-RunnerList "movements-desk"\)\.Count -gt 0\) \{/);
  assert.match(ps, /if \(\$Beat\) \{\s*Write-Log "beat desk: corrections stages skipped[^"]*"\s*\} else \{\s*Invoke-Stage "corrections" "corrections"/);
  assert.match(ps, /run\\\$Date\\runner\\beat\.lock/);
  // Everything else is the main run's: the stages still start without keys, the keys still go only to nm-run.mjs.
  assert.match(ps, /function Invoke-Stage\(.*\) \{\s*Clear-Tokens\s*\$env:NM_DESK = \$Desk/);
  assert.match(ps, /\$out = & node \$runner \$step --desk \$Desk --date \$Date @beatArgs 2>&1 \| Out-String/);
  assert.match(ps, /\$lines = & node \$runner \$step --desk \$Desk --date \$Date @beatArgs 2>&1/);
  assert.match(ps, /\$beatArgs = @\(\)\s*if \(\$Beat\) \{ \$beatArgs = @\("--beat", \$Beat\) \}/, 'every runner step learns the beat');
  assert.equal(ps.split('Read-Token $r').length, 2, 'keys are read in one place only (Invoke-Runner)');
  for (const step of ['"prepare" @("research")', '"submit" @("research")', '"publish" @("verify", "publish")', '"withdraw" @("research")', '"report" @()']) {
    assert.ok(ps.includes(`Invoke-Runner ${step}`), step);
  }
});

test('research and discovery: beat=<beat> narrows places and the number of candidates; without it nothing changes', () => {
  const research = read(plugin, 'commands', 'research.md');
  assert.match(research, /argument-hint: YYYY-MM-DD \[beat=<beat>\]/);
  for (const b of BEATS) assert.ok(research.includes(`\`${b}\``), b);
  assert.doesNotMatch(research, /run\/\$ARGUMENTS/, 'paths use the date, never the whole argument');
  assert.match(research, /At most the beat's share \+ 3 candidates\. The share is half of `remaining_today`, rounded up, and never more than 10; the runner itself checks/);
  assert.match(research, /Movement stories and corrections are the main desk's work/);
  const editor = read(plugin, 'agents', 'discovery-editor.md');
  const block = /<!-- beat-desks: begin[\s\S]*<!-- beat-desks: end -->/.exec(editor)?.[0] ?? '';
  for (const b of BEATS) assert.ok(block.includes(`\`${b}\`:`), b);
  assert.match(block, /Without a beat, skip this section/);
  assert.match(block, /Sahel/);
  assert.match(block, /outlets-africa\.md[\s\S]*outlets-asia\.md[\s\S]*outlets-americas\.md/);
  assert.match(block, /except the five South-East states/);
  assert.match(block, /At most the beat's share \+ 3 candidates\. The share is half of `remaining_today`, rounded up, and never more than 10/);
  assert.match(block, /The runner checks no more than the share \+ 3 packages and submits no more than the share/);
  assert.match(block, /movement stories left to the movements desk/);
  assert.match(block, /sections\.movements_open: true/);
  // The existing rules are still there.
  assert.match(editor, /within the last 48 hours[\s\S]*within the last 72 hours/);
  assert.match(editor, /<!-- igbo-desk: begin/);
  assert.match(editor, /Pick at most `remaining_today` \+ 5 candidates/);
});

// On Linux only pwsh counts: under WSL, powershell.exe is the Windows program reached through interop, which cannot
// use this checkout's Linux paths.
const shell = (process.platform === 'win32' ? ['powershell.exe', 'pwsh'] : ['pwsh'])
  .find((exe) => spawnSync(exe, ['-NoProfile', '-Command', '1'], { encoding: 'utf8' }).status === 0);
// The PowerShell runner is the owner's Windows PC runner (the server runs runner/linux/newsroom-run.mjs instead). Its
// locks, watchdog and finish step use Windows PowerShell from System32, Win32_Process, hidden windows and %USERPROFILE%,
// which pwsh on Linux does not have (the GitHub Linux runner has pwsh), so the tests that run them run on Windows only.
const windowsShell = process.platform === 'win32' && shell;
const windowsOnly = !windowsShell && (shell ? 'the PowerShell runner\'s process control exists only on Windows' : 'PowerShell not available');
const ps = (args, opts = {}) => spawnSync(shell, ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', ...args], { encoding: 'utf8', timeout: 120000, ...opts });
const q = (s) => s.replace(/'/g, "''");

// A main desk for the runner tests and a key folder with no keys in it: a run stops at preflight ("token is not
// installed") before any AI stage, and never reaches a website.
function sandbox() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm beat-run-'));
  const desk = path.join(dir, 'Main Desk');
  fs.mkdirSync(desk);
  fs.writeFileSync(path.join(desk, 'NEWSROOM.md'), 'standing instructions v2');
  const tokens = path.join(dir, 'no-keys');
  fs.mkdirSync(tokens);
  return { dir, desk, tokens };
}
const runnerArgs = (s, beat) => ['-File', path.join(plugin, 'runner', 'newsroom.ps1'), '-Beat', beat, '-MainDesk', s.desk, '-Plugin', plugin,
  '-TokenDir', s.tokens, '-ApiBase', 'https://127.0.0.1:9/none', '-Date', DATE];

test('newsroom.ps1 refuses an unknown beat before it creates or writes anything', { skip: !shell && 'PowerShell not available' }, () => {
  const s = sandbox();
  for (const beat of ['europe', 'Africa', '..\\..\\x', 'africa;asia']) {
    const r = ps(runnerArgs(s, beat));
    assert.equal(r.status, 2, `${beat}: ${r.stdout}${r.stderr}`);
    assert.match(r.stderr, /Unknown beat\. Allowed beats: africa, asia, americas, europe-mideast, nigeria, igbo, oceania, science, accountability\. Nothing was started\./);
  }
  assert.deepEqual(fs.readdirSync(s.desk), ['NEWSROOM.md'], 'no beats folder, no log, nothing else');
  const launcher = ps(['-File', path.join(plugin, 'runner', 'newsroom-beats.ps1'), '-Beats', 'africa,mars', '-MainDesk', s.desk]);
  assert.equal(launcher.status, 2, launcher.stdout + launcher.stderr);
  assert.match(launcher.stderr, /Nothing was started/);
  assert.deepEqual(fs.readdirSync(s.desk), ['NEWSROOM.md']);
});

test('newsroom.ps1 -Beat works in its own folder, with its own logs, and lets the lock go at the end', { skip: !shell && 'PowerShell not available' }, () => {
  const s = sandbox();
  const r = ps(runnerArgs(s, 'europe-mideast'));
  assert.equal(r.status, 1, 'stops at preflight: no keys in the sandbox');
  const beatDesk = path.join(s.desk, 'beats', 'europe-mideast');
  assert.equal(read(beatDesk, 'NEWSROOM.md'), 'standing instructions v2', 'NEWSROOM.md copied from the main desk');
  const log = read(beatDesk, 'newsroom-runs.log');
  assert.match(log, /==== newsroom v2 beat europe-mideast run for 2026-12-12 started/);
  assert.match(log, /NEWSROOM\.md copied from the main desk/);
  assert.match(log, /token is not installed/);
  assert.doesNotMatch(log, /stage research/, 'no AI stage ran');
  assert.match(log, /==== newsroom v2 beat europe-mideast run for 2026-12-12 ended \(exit 1\)/);
  assert.ok(fs.existsSync(path.join(beatDesk, 'NEWSROOM-LOG.md')), 'the beat desk has its own owner\'s log');
  assert.ok(!fs.existsSync(path.join(beatDesk, 'run', DATE, 'runner', 'beat.lock')), 'the lock is gone after the run');
  assert.deepEqual(fs.readdirSync(s.desk).sort(), ['NEWSROOM.md', 'beats'], 'nothing written in the main desk itself');
  // A second run refreshes NEWSROOM.md.
  fs.writeFileSync(path.join(s.desk, 'NEWSROOM.md'), 'standing instructions v3');
  ps(runnerArgs(s, 'europe-mideast'));
  assert.equal(read(beatDesk, 'NEWSROOM.md'), 'standing instructions v3');
});

test('beat lock: a live runner keeps a second one out; a stale lock is taken over', { skip: windowsOnly }, () => {
  const s = sandbox();
  const beatDesk = path.join(s.desk, 'beats', 'nigeria');
  const lockFile = path.join(beatDesk, 'run', DATE, 'runner', 'beat.lock');
  const runner = runnerArgs(s, 'nigeria').map((a) => `'${q(a)}'`).join(' ');
  // This PowerShell process takes the lock (as a running newsroom.ps1 would), then starts a second runner for the beat.
  const script = `. '${q(path.join(plugin, 'runner', 'beat-lock.ps1'))}'
$lock = Enter-BeatLock '${q(lockFile)}'
if (-not $lock) { 'NOLOCK'; exit 9 }
"HOLDER=$(Get-BeatLockHolder '${q(lockFile)}') ME=$PID"
"DESK=$(Get-BeatDeskRunner '${q(beatDesk)}')"
"SECOND=$([bool](Enter-BeatLock '${q(lockFile)}'))"
& '${q(path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'WindowsPowerShell', 'v1.0', 'powershell.exe'))}' -NoProfile -NonInteractive -ExecutionPolicy Bypass ${runner} 2>&1 | Out-String
"CHILD=$LASTEXITCODE"
"LAUNCH=$(& '${q(path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'WindowsPowerShell', 'v1.0', 'powershell.exe'))}' -NoProfile -NonInteractive -ExecutionPolicy Bypass -File '${q(path.join(plugin, 'runner', 'newsroom-beats.ps1'))}' -Beats nigeria -MainDesk '${q(s.desk)}' -Plugin '${q(plugin)}' -Date ${DATE} -StaggerSeconds 0 -TokenDir '${q(s.tokens)}' -ApiBase 'https://127.0.0.1:9/none' | Out-String)"
Exit-BeatLock $lock '${q(lockFile)}'
"AFTER=$(Test-Path '${q(lockFile)}')"`;
  const r = ps(['-Command', script]);
  assert.equal(r.status, 0, r.stdout + r.stderr);
  const me = /ME=(\d+)/.exec(r.stdout)?.[1];
  assert.match(r.stdout, new RegExp(`HOLDER=${me} `), 'the holder is found by its process id');
  assert.match(r.stdout, new RegExp(`DESK=${me}`));
  assert.match(r.stdout, /SECOND=False/, 'the lock cannot be taken twice');
  assert.match(r.stdout, /already has a runner working/);
  assert.match(r.stdout, /CHILD=3/, 'the second runner refuses with exit 3');
  assert.match(r.stdout, new RegExp(`LAUNCH=beat nigeria: already running \\(process ${me}\\); not started again`));
  assert.match(r.stdout, /0 of 1 beat\(s\) started/);
  assert.match(r.stdout, /AFTER=False/);
  assert.ok(!fs.existsSync(path.join(beatDesk, 'newsroom-runs.log')), 'the refused runner wrote no log');

  // Stale: a process id that is not running, and one that is running but is not PowerShell (this node process).
  for (const content of ['999999 1', `${process.pid}`]) {
    fs.mkdirSync(path.dirname(lockFile), { recursive: true });
    fs.writeFileSync(lockFile, content);
    const t = ps(['-Command', `. '${q(path.join(plugin, 'runner', 'beat-lock.ps1'))}'
"HOLDER=$(Get-BeatLockHolder '${q(lockFile)}')"
$l = Enter-BeatLock '${q(lockFile)}'
"TAKEN=$([bool]$l)"
"MINE=$(([IO.File]::Open('${q(lockFile)}', 'Open', 'Read', 'ReadWrite') | ForEach-Object { $x = (New-Object IO.StreamReader($_)).ReadToEnd(); $_.Close(); $x }) -like "$PID *")"
Exit-BeatLock $l '${q(lockFile)}'`]);
    assert.equal(t.status, 0, t.stdout + t.stderr);
    assert.match(t.stdout, /HOLDER=0/, content);
    assert.match(t.stdout, /TAKEN=True/, content);
    assert.match(t.stdout, /MINE=True/, content);
  }
});

test('newsroom.ps1 -Finish only takes back and reports, and is refused without a beat; -MaxHours is checked', { skip: windowsOnly }, () => {
  const s = sandbox();
  const noBeat = ps(['-File', path.join(plugin, 'runner', 'newsroom.ps1'), '-Finish', '-Desk', s.desk, '-Plugin', plugin, '-TokenDir', s.tokens, '-Date', DATE]);
  assert.equal(noBeat.status, 2, noBeat.stdout + noBeat.stderr);
  assert.match(noBeat.stderr, /-Finish is only for a beat run/);
  for (const h of ['0', '-1', '24']) {
    const r = ps([...runnerArgs(s, 'asia'), '-MaxHours', h]);
    assert.equal(r.status, 2, `${h}: ${r.stdout}${r.stderr}`);
    assert.match(r.stderr, /-MaxHours must be more than 0 and at most 23/);
  }
  assert.deepEqual(fs.readdirSync(s.desk), ['NEWSROOM.md'], 'nothing created');
  const fin = ps([...runnerArgs(s, 'asia'), '-Finish']);
  assert.equal(fin.status, 0, fin.stdout + fin.stderr);
  const beatDesk = path.join(s.desk, 'beats', 'asia');
  const log = read(beatDesk, 'newsroom-runs.log');
  assert.match(log, /==== newsroom v2 beat asia finish-only run for 2026-12-12 started/);
  assert.match(log, /finish only: taking back the unpublished packages/);
  assert.match(log, /runner report \(exit 0\)/);
  assert.doesNotMatch(log, /runner preflight|stage |time limit:/, 'no preflight, no AI stage, no second watchdog');
  assert.ok(fs.existsSync(path.join(beatDesk, 'NEWSROOM-LOG.md')));
  assert.ok(!fs.existsSync(path.join(beatDesk, 'run', DATE, 'runner', 'beat.lock')));
  // A normal beat run starts its watchdog (it stops at preflight here, and the watchdog then exits by itself).
  ps(runnerArgs(s, 'asia'));
  assert.match(read(beatDesk, 'newsroom-runs.log'), /time limit: this beat run is stopped after 23 hours \(watchdog process \d+\)/);
});

const alive = (pid) => { try { process.kill(pid, 0); return true; } catch { return false; } };
const until = async (cond, ms) => { const end = Date.now() + ms; while (Date.now() < end) { if (cond()) return true; await new Promise((r) => setTimeout(r, 500)); } return cond(); };

test('beat watchdog: a run past its time limit is stopped with the programs it started, then the finish step runs', { skip: windowsOnly, timeout: 120000 }, async () => {
  const s = sandbox();
  const pids = path.join(s.dir, 'pids.txt');
  const log = path.join(s.dir, 'runs.log');
  const marker = path.join(s.dir, 'finished.txt');
  const finishArgs = `-NoProfile -NonInteractive -Command "Set-Content -LiteralPath '${marker}' -Value done"`;
  // A stand-in for a hung runner: a PowerShell process that started a child program and waits for ever.
  const hung = spawn(shell, ['-NoProfile', '-NonInteractive', '-Command',
    `$c = Start-Process -FilePath '${q(path.join(process.env.SystemRoot || 'C:\\Windows', 'System32', 'WindowsPowerShell', 'v1.0', 'powershell.exe'))}' -ArgumentList '-NoProfile -Command Start-Sleep 300' -WindowStyle Hidden -PassThru
Set-Content -LiteralPath '${q(pids)}' -Value "$PID $($c.Id)"
Start-Sleep 300`], { stdio: 'ignore' });
  assert.ok(await until(() => fs.existsSync(pids) && /^\d+ \d+/.test(fs.readFileSync(pids, 'utf8')), 30000), 'the stand-in started');
  const [runnerPid, childPid] = fs.readFileSync(pids, 'utf8').trim().split(' ').map(Number);
  assert.equal(runnerPid, hung.pid);
  const w = ps(['-Command', `. '${q(path.join(plugin, 'runner', 'beat-lock.ps1'))}'
$w = Start-BeatWatchdog -RunnerPid ${runnerPid} -Seconds 3 -Log '${q(log)}' -PollSeconds 1 -FinishArgs '${q(finishArgs)}'
"WATCHDOG=$($w.Id)"`]);
  assert.equal(w.status, 0, w.stdout + w.stderr);
  const watchdog = Number(/WATCHDOG=(\d+)/.exec(w.stdout)?.[1]);
  assert.ok(watchdog > 0);
  try {
    assert.ok(await until(() => fs.existsSync(marker), 60000), 'the finish step ran');
    assert.ok(!alive(runnerPid), 'the runner is stopped');
    assert.ok(!alive(childPid), 'the program it started is stopped');
    assert.match(fs.readFileSync(log, 'utf8'), new RegExp(`!!!! BEAT RUN STOPPED: still running after 0\\.0 hours \\(process ${runnerPid}\\); it and the programs it started \\([\\d, ]*\\b${childPid}\\b[\\d, ]*\\) are stopped now`), 'the child (and its console host) are named');
    assert.ok(await until(() => !alive(watchdog), 20000), 'the watchdog ends');
  } finally {
    for (const pid of [runnerPid, childPid, watchdog]) { try { process.kill(pid); } catch { /* already gone */ } }
  }
});

test('beat watchdog: a run that ends in time is left alone and the watchdog exits', { skip: windowsOnly, timeout: 60000 }, async () => {
  const s = sandbox();
  const log = path.join(s.dir, 'runs.log');
  const quick = spawn(shell, ['-NoProfile', '-NonInteractive', '-Command', 'Start-Sleep 4'], { stdio: 'ignore' });
  const w = ps(['-Command', `. '${q(path.join(plugin, 'runner', 'beat-lock.ps1'))}'
$w = Start-BeatWatchdog -RunnerPid ${quick.pid} -Seconds 600 -Log '${q(log)}' -PollSeconds 1
"WATCHDOG=$($w.Id)"`]);
  assert.equal(w.status, 0, w.stdout + w.stderr);
  const watchdog = Number(/WATCHDOG=(\d+)/.exec(w.stdout)?.[1]);
  assert.ok(watchdog > 0, `the watchdog started: ${w.stdout}${w.stderr}`);
  try {
    assert.ok(await until(() => !alive(watchdog), 30000), 'the watchdog exits soon after the run ends');
    assert.ok(!fs.existsSync(log), 'nothing written');
  } finally {
    try { process.kill(watchdog); } catch { /* already gone */ }
  }
});

test('the beat scripts are plain ASCII and parse', { skip: !shell && 'PowerShell not available' }, () => {
  for (const f of ['newsroom-beats.ps1', 'beat-lock.ps1', 'newsroom.ps1']) {
    const file = path.join(plugin, 'runner', f);
    const r = ps(['-Command', `$e=$null; [void][System.Management.Automation.Language.Parser]::ParseFile('${q(file)}', [ref]$null, [ref]$e); $e.Count`]);
    assert.equal(r.stdout.trim(), '0', `${f}: ${r.stdout}${r.stderr}`);
    assert.doesNotMatch(fs.readFileSync(file, 'latin1'), /[^\x00-\x7f]/, `${f} is plain ASCII`);
  }
  const launcher = read(plugin, 'runner', 'newsroom-beats.ps1');
  assert.match(launcher, /\[string\[\]\]\$Beats = @\("africa", "asia", "americas", "europe-mideast"\)/);
  assert.match(launcher, /Start-Process -FilePath \$exe -ArgumentList \$arguments -WindowStyle Hidden/);
  assert.match(launcher, /Get-BeatDeskRunner \$desk/);
  assert.match(launcher, /Start-Sleep -Seconds \$StaggerSeconds/);
  assert.doesNotMatch(launcher, /Read-Token|NM_TOKEN|\.dpapi/, 'the launcher never touches a key');
});
