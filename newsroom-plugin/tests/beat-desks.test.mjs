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
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { check } from '../hooks/guard-rules.mjs';
import { dirs } from '../bin/nm-run.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const BEATS = ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo'];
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
    'BEATS\\asia\\NEWSROOM.md',
  ]) assert.ok(run(r, 'Read', { file_path: p }), p);
  assert.ok(run(r, 'Glob', { pattern: '**/*.json', path: path.join(main, 'beats') }));
  assert.ok(run(r, 'Grep', { pattern: 'x', path: path.join(africa, 'run') }));
  assert.ok(run(r, 'Write', { file_path: path.join(africa, 'run', DATE, 'work', 'pkg-c9.json') }, rootsFor(main, { write: path.join(main, 'beats') })));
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
  assert.match(ps, /\$out = & node \$runner \$step --desk \$Desk --date \$Date 2>&1 \| Out-String/);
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
  assert.match(research, /`remaining_today` \+ 3, and never more than 10/);
  assert.match(research, /Movement stories and corrections are the main desk's work/);
  const editor = read(plugin, 'agents', 'discovery-editor.md');
  const block = /<!-- beat-desks: begin[\s\S]*<!-- beat-desks: end -->/.exec(editor)?.[0] ?? '';
  for (const b of BEATS) assert.ok(block.includes(`\`${b}\`:`), b);
  assert.match(block, /Without a beat, skip this section/);
  assert.match(block, /Sahel/);
  assert.match(block, /outlets-africa\.md[\s\S]*outlets-asia\.md[\s\S]*outlets-americas\.md/);
  assert.match(block, /except the five South-East states/);
  assert.match(block, /`remaining_today` \+ 3 candidates, and never more than 10/);
  assert.match(block, /movement stories left to the movements desk/);
  assert.match(block, /sections\.movements_open: true/);
  // The existing rules are still there.
  assert.match(editor, /within the last 48 hours[\s\S]*within the last 72 hours/);
  assert.match(editor, /<!-- igbo-desk: begin/);
  assert.match(editor, /Pick at most `remaining_today` \+ 5 candidates/);
});

const shell = ['powershell.exe', 'pwsh'].find((exe) => spawnSync(exe, ['-NoProfile', '-Command', '1'], { encoding: 'utf8' }).status === 0);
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
    assert.match(r.stderr, /Unknown beat\. Allowed beats: africa, asia, americas, europe-mideast, nigeria, igbo\. Nothing was started\./);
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

test('beat lock: a live runner keeps a second one out; a stale lock is taken over', { skip: !shell && 'PowerShell not available' }, () => {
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

test('the beat scripts are plain ASCII and parse', { skip: !shell && 'PowerShell not available' }, () => {
  for (const f of ['newsroom-beats.ps1', 'beat-lock.ps1']) {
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
