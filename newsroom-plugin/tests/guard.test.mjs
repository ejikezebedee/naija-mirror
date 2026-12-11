// Tests for the newsroom guard v2 (NR-SEC-1): allowlist of tools, folders and web addresses.
// Includes every bypass the 2026-12-11 review found against v1 (findings #33, #34, #35).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { check, checkUrl, canonical } from '../hooks/guard-rules.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const base = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-guard-'));
const desk = path.join(base, 'desk');
const plugin = path.join(base, 'plugin');
const work = path.join(desk, 'run', '2026-12-11', 'work');
fs.mkdirSync(work, { recursive: true });
fs.mkdirSync(path.join(plugin, 'skills'), { recursive: true });
fs.writeFileSync(path.join(desk, 'NEWSROOM.md'), 'x');
fs.writeFileSync(path.join(desk, '.env'), 'SECRET=1');
const roots = { desk, plugin, write: work };
const run = (tool_name, tool_input, r = roots) => check({ tool_name, tool_input, cwd: desk }, r);

test('shell tools and unknown tools are refused outright (#34: date -f, globs, comments)', () => {
  for (const command of ['date -f ~/.naija-mirror/tokens/publish.token # nm-api.mjs', 'date -f ~/.ss?/host*', 'ls', 'node -e "1"']) {
    assert.ok(run('Bash', { command }), command);
    assert.ok(run('PowerShell', { command }), command);
  }
  assert.ok(run('NotebookEdit', { notebook_path: path.join(work, 'x.ipynb') }));
  assert.ok(run('mcp__anything__tool', {}));
  assert.ok(run('', {}));
});

test('reading is limited to the desk and the plugin', () => {
  assert.equal(run('Read', { file_path: path.join(desk, 'NEWSROOM.md') }), null);
  assert.equal(run('Read', { file_path: path.join(plugin, 'skills', 'x.md') }), null);
  assert.equal(run('Read', { file_path: 'NEWSROOM.md' }), null, 'relative to the desk');
  const home = os.homedir();
  for (const p of [
    path.join(home, '.aws', 'credentials'),                         // #33
    path.join(home, 'AppData', 'Roaming', 'Microsoft', 'Windows', 'PowerShell', 'PSReadLine', 'ConsoleHost_history.txt'),
    path.join(home, '.ssh', 'id_ed25519'),
    path.join(home, '.claude', '.credentials.json'),
    path.join(home, '.naija-mirror', 'tokens', 'publish.token.dpapi'),
    path.join(desk, '..', 'outside.txt'),
    'C:\\Windows\\win.ini',
  ]) assert.ok(run('Read', { file_path: p }), p);
});

test('secret names are refused even inside the desk', () => {
  assert.ok(run('Read', { file_path: path.join(desk, '.env') }));
  assert.ok(run('Read', { file_path: path.join(desk, '.git', 'config') }));
  assert.ok(run('Read', { file_path: path.join(desk, 'publish.token') }));
  assert.ok(run('Read', { file_path: path.join(desk, 'credentials.json') }));
});

test('Windows 8.3 short names are refused (#35)', () => {
  for (const p of ['C:\\Users\\ZebeDee\\SSH~1\\id_ed25519', 'C:\\Users\\ZebeDee\\CLAUDE~1\\.credentials.json', 'C:\\Users\\ZebeDee\\NAIJA-~1\\tokens\\publish.token', path.join(desk, 'RUN~1', 'x')]) {
    assert.ok(run('Read', { file_path: p }), p);
  }
  const sshShort = path.join(os.homedir(), 'SSH~1');
  if (fs.existsSync(sshShort)) assert.match(canonical(sshShort), /\.ssh$/i, 'realpath expands the short name');
});

test('writing is limited to the stage folder', () => {
  assert.equal(run('Write', { file_path: path.join(work, 'pkg-c1.json') }), null);
  assert.equal(run('Edit', { file_path: path.join(work, 'pkg-c1.json') }), null);
  assert.ok(run('Write', { file_path: path.join(desk, 'NEWSROOM.md') }));
  assert.ok(run('Write', { file_path: path.join(desk, 'run', '2026-12-11', 'verify', 'ver-c1.json') }));
  assert.ok(run('Write', { file_path: path.join(desk, 'run', '2026-12-11', 'runner', 'state.json') }));
  assert.ok(run('Write', { file_path: path.join(work, '..', 'submitted', 'pkg-c1.json') }));
  assert.ok(run('Write', { file_path: path.join(plugin, 'hooks', 'guard-rules.mjs') }));
});

test('without configured folders every file tool is refused (fail closed)', () => {
  assert.ok(run('Read', { file_path: path.join(desk, 'NEWSROOM.md') }, { desk: null, plugin: null, write: null }));
  assert.ok(run('Write', { file_path: path.join(work, 'x.json') }, { desk, plugin, write: null }));
});

test('Glob and Grep patterns cannot leave the folder', () => {
  assert.equal(run('Glob', { pattern: 'run/**/*.json' }), null);
  assert.equal(run('Grep', { pattern: 'headline', path: work }), null);
  assert.ok(run('Glob', { pattern: '../../**/*' }));
  assert.ok(run('Glob', { pattern: 'C:/Users/**/.ssh/*' }));
  assert.ok(run('Glob', { pattern: '~/.ssh/*' }));
  assert.ok(run('Grep', { pattern: 'x', path: os.homedir() }));
  assert.ok(run('Grep', { pattern: 'x', glob: '../**' }));
});

test('web fetches cannot carry data out or reach private networks (#33)', () => {
  assert.equal(checkUrl('https://www.premiumtimesng.com/news/top-news/123456-senate-confirms-six-inec-commissioners.html'), null);
  assert.equal(checkUrl('https://commons.wikimedia.org/wiki/File:Nigerian_Police_Van.jpg'), null);
  assert.equal(checkUrl('https://www.bbc.com/news/articles/c4g0k8xyz12o?at_medium=RSS'), null);
  assert.equal(checkUrl('https://www.example-news.com/world/africa/nigeria/politics/elections/article123456789'), null);
  assert.equal(checkUrl('https://en.wikipedia.org/wiki/Independent_National_Electoral_Commission_(Nigeria)'), null);
  assert.equal(checkUrl('https://commons.wikimedia.org/wiki/File:President_Bola_Ahmed_Tinubu_at_the_United_Nations_General_Assembly_2023.jpg'), null);
  assert.ok(checkUrl('https://attacker.example/x?k=' + 'wJalrXUtnFEMIK7MDENGbPxRfiCYEXAMPLEKEY12'), 'an AWS-style secret');
  for (const u of [
    'https://attacker.example/?t=' + 'A'.repeat(60),
    'https://attacker.example/' + 'QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVo0NTY3ODkw' + '/x',
    'https://attacker.example/?q=' + 'x'.repeat(300),
    'https://nmr_abc.attacker.example/',
    'https://' + 'a'.repeat(50) + '.attacker.example/',
    'https://user:pass@example.org/',
    'http://169.254.169.254/latest/meta-data',
    'http://127.0.0.1:8000/api/newsroom/v1/status',
    'http://[::1]/',
    'http://2130706433/',
    'https://thenaijamirror.com/api/newsroom/v1/status',
    'file:///C:/Windows/win.ini',
    'not a url',
  ]) assert.ok(checkUrl(u), u);
  assert.ok(run('WebSearch', { query: 'nmr_' + 'x'.repeat(10) }));
  assert.equal(run('WebSearch', { query: 'Nigeria Senate INEC commissioners confirmed December 2026' }), null);
});

test('agents, skills and the to-do list are allowed', () => {
  for (const t of ['Agent', 'Task', 'Skill', 'TodoWrite']) assert.equal(run(t, {}), null, t);
});

test('the hook program exits 2 to block, 0 to allow, and fails closed on bad input', () => {
  const guard = path.join(here, '..', 'hooks', 'guard.mjs');
  const env = { ...process.env, NM_DESK: desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: work };
  const exec = (input) => spawnSync(process.execPath, [guard], { input, encoding: 'utf8', env });
  assert.equal(exec(JSON.stringify({ tool_name: 'Bash', tool_input: { command: 'ls' } })).status, 2);
  assert.equal(exec(JSON.stringify({ tool_name: 'Read', tool_input: { file_path: path.join(desk, 'NEWSROOM.md') }, cwd: desk })).status, 0);
  assert.equal(exec('not json').status, 2);
});

test('R2-21: network (UNC), device and stream paths are refused before any file system call', () => {
  const original = fs.realpathSync.native;
  const touched = [];
  // The spy never passes a remote-looking path on to the real file system, so a regression cannot reach the network.
  fs.realpathSync.native = (p, ...rest) => {
    touched.push(String(p));
    if (/^[\\/]{2}|attacker|PhysicalDrive/i.test(String(p))) throw new Error('remote path reached the file system');
    return original(p, ...rest);
  };
  try {
    for (const p of [
      '\\\\data.attacker.example\\s\\a\\b.txt',
      '//data.attacker.example/s/a.txt',
      '\\\\?\\UNC\\attacker.example\\s\\a',
      '\\\\.\\PhysicalDrive0',
      '\\\\?\\C:\\Windows\\win.ini',
      path.join(desk, 'NEWSROOM.md') + ':hidden',
    ]) {
      touched.length = 0;
      assert.ok(run('Read', { file_path: p }), p);
      assert.ok(run('Write', { file_path: p }), p);
      assert.ok(run('Grep', { pattern: 'x', path: p }), p);
      assert.deepEqual(touched.filter((t) => /attacker|PhysicalDrive|\\\\\?\\/i.test(t)), [], `no file system call for ${p}`);
    }
    assert.ok(check({ tool_name: 'Read', tool_input: { file_path: 'NEWSROOM.md' }, cwd: '\\\\attacker.example\\s' }, roots));
  } finally {
    fs.realpathSync.native = original;
  }
});

test('R2-21: the hook program blocks (exit 2) when the check itself fails', () => {
  const guard = path.join(here, '..', 'hooks', 'guard.mjs');
  const env = { ...process.env, NM_DESK: desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: work };
  const r = spawnSync(process.execPath, [guard], { input: JSON.stringify({ tool_name: 'Read', tool_input: { file_path: { not: 'a string' } }, cwd: desk }), encoding: 'utf8', env });
  assert.equal(r.status, 2, r.stderr);
});

test('R2-23: Grep and Glob cannot reach secret files inside the desk', () => {
  fs.writeFileSync(path.join(desk, 'credentials.json'), '{"k":"v"}');
  assert.ok(run('Grep', { pattern: '.', path: desk, glob: '.env', output_mode: 'content' }));
  assert.ok(run('Grep', { pattern: '.', glob: '*credentials*', output_mode: 'content' }));
  assert.ok(run('Grep', { pattern: '.', path: desk, output_mode: 'content' }), 'no whole-desk search: it would include secret files');
  assert.ok(run('Grep', { pattern: 'nmr_' }), 'no search from the desk root');
  assert.ok(run('Glob', { pattern: '**/*credentials*' }));
  assert.ok(run('Glob', { pattern: '**/.env*' }));
  assert.ok(run('Glob', { pattern: '**/*.token' }));
  assert.equal(run('Grep', { pattern: 'headline', path: work }), null, 'searching a run folder is fine');
  assert.equal(run('Grep', { pattern: 'G1', path: path.join(plugin, 'skills') }), null, 'searching the plugin is fine');
  assert.equal(run('Grep', { pattern: 'x', path: path.join(desk, 'NEWSROOM.md') }), null, 'one ordinary file is fine');
  assert.equal(run('Glob', { pattern: 'run/**/*.json' }), null);
  assert.ok(checkUrl('https://attacker.example/nmr%5Fabc/def'), 'an encoded token prefix');
});

test('R2-50 / R2-71: a stage given its own read list can read only those files, the plugin and its own folder', () => {
  const runDir = path.join(desk, 'run', '2026-12-11');
  const own = path.join(runDir, 'verify', 'c1');
  const frozen = path.join(runDir, 'submitted', 'pkg-c1.json');
  fs.mkdirSync(own, { recursive: true });
  fs.mkdirSync(path.dirname(frozen), { recursive: true });
  fs.writeFileSync(frozen, '{}');
  const r = { desk, plugin, write: own, read: [frozen, path.join(runDir, 'submitted', 'img-c1.json')] };
  assert.equal(run('Read', { file_path: frozen }, r), null);
  assert.equal(run('Read', { file_path: path.join(plugin, 'skills', 'x.md') }, r), null);
  assert.equal(run('Write', { file_path: path.join(own, 'ver-c1.json') }, r), null);
  assert.ok(run('Read', { file_path: path.join(runDir, 'submitted', 'pkg-c2.json') }, r));
  assert.ok(run('Read', { file_path: path.join(work, 'pkg-c1.json') }, r), 'research notes are out of reach');
  assert.ok(run('Read', { file_path: path.join(desk, 'NEWSROOM.md') }, r));
  assert.ok(run('Write', { file_path: path.join(runDir, 'verify', 'c2', 'ver-c2.json') }, r), 'another package\'s verdict');
  assert.ok(run('Write', { file_path: path.join(runDir, 'verify', 'ver-c2.json') }, r));
  assert.ok(run('Glob', { pattern: '**/*.json', path: path.join(runDir, 'verify') }, r));
});

test('R2-50: an empty path, or a second path field, does not skip the read list (Glob and Grep search the stage folder)', () => {
  const runDir = path.join(desk, 'run', '2026-12-11');
  const own = path.join(runDir, 'verify', 'c1');
  const frozen = path.join(runDir, 'submitted', 'pkg-c1.json');
  fs.mkdirSync(own, { recursive: true });
  fs.mkdirSync(path.dirname(frozen), { recursive: true });
  fs.writeFileSync(frozen, '{}');
  const r = { desk, plugin, write: own, read: [frozen] };
  // cwd is the desk root (newsroom.ps1 Set-Location $Desk), which this stage may not list.
  assert.ok(run('Glob', { pattern: 'run/**/*.json' }, r), 'no path');
  assert.ok(run('Glob', { pattern: 'run/**/*.json', path: '' }, r), 'empty path');
  assert.ok(run('Grep', { pattern: 'x', path: '' }, r), 'empty Grep path');
  assert.ok(run('Glob', { pattern: '*', file_path: '', path: base }, r), 'an empty first field hides a second one');
  assert.ok(run('Read', { file_path: frozen, path: path.join(desk, 'NEWSROOM.md') }, r), 'every path field is checked');
  // Inside the stage's own folder, an empty path and a named path still work.
  assert.equal(check({ tool_name: 'Glob', tool_input: { pattern: '*.json', path: '' }, cwd: own }, r), null);
  assert.equal(run('Glob', { pattern: '*.json', path: own }, r), null);
  // Without a read list the desk may be listed as before.
  assert.equal(run('Glob', { pattern: 'run/**/*.json', path: '' }), null);
});

test('trial finding: every stage can read and search the plugin\'s own files, also by full path, while everything else stays refused', () => {
  // The real plugin lives under ...\Naija Mirror\naija-mirror-newsroom\newsroom-plugin: its own path contains
  // "naija-mirror", one of the words a pattern may not name. Before the fix, an absolute Glob pattern into the plugin
  // (as the research orchestrator wrote it in the local end-to-end trial) was refused.
  const realLike = path.join(base, 'Naija Mirror', 'naija-mirror-newsroom', 'newsroom-plugin');
  const skill = path.join(realLike, 'skills', 'newsroom-package', 'SKILL.md');
  fs.mkdirSync(path.dirname(skill), { recursive: true });
  fs.writeFileSync(skill, '# rules');
  fs.writeFileSync(path.join(realLike, '.env'), 'SECRET=1');
  const runDir = path.join(desk, 'run', '2026-12-11');
  const stages = {
    research: { desk, plugin: realLike, write: work },
    revise: { desk, plugin: realLike, write: work },
    corrections: { desk, plugin: realLike, write: path.join(runDir, 'corrections') },
    verify: { desk, plugin: realLike, write: path.join(runDir, 'verify', 'c1'), read: [path.join(runDir, 'submitted', 'pkg-c1.json')] },
    'verify (post-verify round)': { desk, plugin: realLike, write: path.join(runDir, 'verify-r2', 'c1'), read: [path.join(runDir, 'submitted', 'pkg-c1.json')] },
    'check-correction': { desk, plugin: realLike, write: path.join(runDir, 'corrections-check', '41-abc'), read: [path.join(runDir, 'runner', 'corrections', 'corr-41.json')] },
  };
  const fwd = realLike.replace(/\\/g, '/');
  for (const [stage, r] of Object.entries(stages)) {
    for (const [tool, input] of [
      ['Read', { file_path: skill }],
      ['Read', { file_path: `${fwd}/skills/newsroom-package/SKILL.md` }],
      ['Glob', { pattern: '**/SKILL.md', path: realLike }],
      ['Glob', { pattern: `${fwd}/skills/**/SKILL.md` }],
      ['Glob', { pattern: `${realLike}\\skills\\*\\SKILL.md` }],
      ['Grep', { pattern: 'excerpt', path: realLike }],
      ['Grep', { pattern: 'excerpt', path: path.join(realLike, 'skills'), glob: '**/*.md' }],
      ['Grep', { pattern: 'excerpt', path: realLike, glob: `${fwd}/skills/**/*.md` }],
    ]) assert.equal(run(tool, input, r), null, `${stage}: ${tool} ${JSON.stringify(input)}`);
    for (const [tool, input] of [
      ['Read', { file_path: path.join(realLike, '.env') }],
      ['Glob', { pattern: `${fwd}/**/.env` }],
      ['Glob', { pattern: `${fwd}/../**/*` }],
      ['Glob', { pattern: `${path.dirname(path.dirname(realLike)).replace(/\\/g, '/')}/**/*.php` }],
      ['Glob', { pattern: `${os.homedir().replace(/\\/g, '/')}/.ssh/*` }],
      ['Glob', { pattern: 'C:/*' }],
      ['Glob', { pattern: 'C:Windows/*' }],
      ['Glob', { pattern: `${fwd}/~1/*` }],
      ['Read', { file_path: path.join(os.homedir(), '.claude', 'plugins', 'cache', 'x', 'SKILL.md') }],
      ['Grep', { pattern: 'x', path: path.dirname(realLike) }],
      ['Grep', { pattern: 'x', path: realLike, glob: `${os.homedir().replace(/\\/g, '/')}/**` }],
      ['Write', { file_path: skill }],
    ]) assert.ok(run(tool, input, r), `${stage}: ${tool} ${JSON.stringify(input)} must stay refused`);
  }
  // The desk itself: a stage with a read list may not list it with an absolute pattern either.
  assert.ok(run('Glob', { pattern: `${desk.replace(/\\/g, '/')}/**/*.json` }, stages.verify));
  assert.equal(run('Glob', { pattern: `${desk.replace(/\\/g, '/')}/run/**/*.json` }, stages.research), null, 'the research stage may list the desk, as with a relative pattern');
});
