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
