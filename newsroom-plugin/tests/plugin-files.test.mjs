// Static checks of the plugin's wiring (agents, commands, skills, PowerShell runner scripts) against the server's real
// token command. Reads files only: no Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const frontmatter = (text) => /^---\r?\n([\s\S]*?)\r?\n---/.exec(text)?.[1] ?? '';

test('R2-25 / R2-58: install-tokens.ps1 calls newsroom:token as the command defines it, with a fresh name each run', () => {
  const script = read(plugin, 'runner', 'install-tokens.ps1');
  const command = read(repo, 'app', 'Console', 'Commands', 'NewsroomTokenCommand.php');
  const signature = /\$signature\s*=\s*'([\s\S]*?)';/.exec(command)[1];
  assert.match(signature, /\{name\?/, 'the name is a positional argument');
  assert.doesNotMatch(signature, /--name/, 'there is no --name option');
  assert.doesNotMatch(script, /--name/);
  assert.match(script, /newsroom:token create \$name --role=\$role --days=\$Days --plain/);
  for (const option of script.match(/--[a-z]+/g)) assert.match(signature, new RegExp(`\\{${option}[=\\s}]`), `${option} exists`);
  assert.match(script, /Get-Date -Format "yyyyMMdd-HHmmss"/, 'a time stamp, so a second run on the same day gets new names');
  const nameRule = new RegExp(/preg_match\('\/(.+?)\/i'/.exec(command)[1], 'i');
  assert.match('pc-research-20261211-153000', nameRule, 'the generated name passes the command\'s name rule');
});

test('R2-26: every agent can actually get the skills it is told to follow', () => {
  const skills = new Set(fs.readdirSync(path.join(plugin, 'skills')));
  for (const file of fs.readdirSync(path.join(plugin, 'agents'))) {
    const fm = frontmatter(read(plugin, 'agents', file));
    const tools = /^tools:\s*(.+)$/m.exec(fm)?.[1].split(',').map((t) => t.trim()) ?? [];
    assert.ok(tools.includes('Skill'), `${file}: Skill in tools`);
    const listed = [...fm.matchAll(/^\s+-\s+naija-mirror-newsroom:([a-z-]+)\s*$/gm)].map((m) => m[1]);
    assert.ok(/^skills:\s*$/m.test(fm) && listed.length > 0, `${file}: skills preloaded`);
    for (const s of listed) assert.ok(skills.has(s), `${file}: skill ${s} exists`);
  }
  const reporter = frontmatter(read(plugin, 'agents', 'reporter.md'));
  assert.match(reporter, /naija-mirror-newsroom:newsroom-package/);
  assert.match(frontmatter(read(plugin, 'agents', 'verifier.md')), /naija-mirror-newsroom:newsroom-package/);
  const guard = read(plugin, 'hooks', 'guard-rules.mjs');
  assert.match(guard, /'Skill'/, 'the guard allows the Skill tool');
  assert.ok(JSON.parse(read(plugin, 'runner', 'run-settings.json')).permissions.allow.includes('Skill'));
});

test('R2-71 / R2-22: verification and the correction check are one process per item, with their own folders', () => {
  const ps = read(plugin, 'runner', 'newsroom.ps1');
  assert.match(ps, /foreach \(\$id in \(Get-RunnerList "to-verify"\)\)/);
  assert.match(ps, /Invoke-Stage "verify" "verify\\\$id" "\$Date \$id"/);
  assert.match(ps, /Invoke-Stage "check-correction" "corrections-check\\\$folder"/);
  assert.match(ps, /Invoke-Runner "withdraw" @\("research"\)/);
  assert.match(read(plugin, 'commands', 'verify.md'), /run\/<date>\/verify\/<id>\/ver-<id>\.json/);
  assert.match(read(plugin, 'commands', 'check-correction.md'), /correction-verifier/);
  assert.ok(fs.existsSync(path.join(plugin, 'agents', 'correction-verifier.md')));
});

test('R2-57: the skills tell reporters that PDF sources are refused', () => {
  assert.match(read(plugin, 'skills', 'newsroom-package', 'SKILL.md'), /PDF files are refused/);
  assert.match(read(plugin, 'skills', 'verification-protocol', 'SKILL.md'), /not a PDF/);
  assert.match(read(plugin, 'skills', 'source-intelligence', 'SKILL.md'), /never the PDF/);
});

test('R2-27 / R2-31: the operations guide covers withdrawal and key renewal', () => {
  const ops = read(repo, 'docs', 'newsroom', 'OPERATIONS.md');
  assert.doesNotMatch(ops, /the rest wait for tomorrow/);
  assert.match(ops, /withdrawn/i);
  assert.match(ops, /status check failed: unauthenticated/);
  assert.match(ops, /Renewing the keys \(every 90 days\)/);
});

// On Linux only pwsh counts: under WSL, powershell.exe is the Windows program reached through interop, which cannot
// use this checkout's Linux paths.
const shell = (process.platform === 'win32' ? ['powershell.exe', 'pwsh'] : ['pwsh'])
  .find((exe) => spawnSync(exe, ['-NoProfile', '-Command', '1'], { encoding: 'utf8' }).status === 0);
test('the runner\'s PowerShell scripts parse', { skip: !shell && 'PowerShell not available' }, () => {
  for (const f of ['newsroom.ps1', 'install-tokens.ps1', 'stage-output.ps1']) {
    const file = path.join(plugin, 'runner', f).replace(/'/g, "''");
    const r = spawnSync(shell, ['-NoProfile', '-NonInteractive', '-Command',
      `$e=$null; [void][System.Management.Automation.Language.Parser]::ParseFile('${file}', [ref]$null, [ref]$e); $e.Count`], { encoding: 'utf8' });
    assert.equal(r.stdout.trim(), '0', `${f}: ${r.stdout}${r.stderr}`);
    assert.doesNotMatch(fs.readFileSync(path.join(plugin, 'runner', f), 'latin1'), /[^\x00-\x7f]/, `${f} is plain ASCII (Windows PowerShell 5.1 reads it as ANSI)`);
  }
});

test('commands take their arguments only through $ARGUMENTS (positional $N numbering differs between Claude Code versions; found in the local end-to-end trial)', () => {
  const dir = path.join(plugin, 'commands');
  for (const f of fs.readdirSync(dir).filter((n) => n.endsWith('.md'))) {
    const text = fs.readFileSync(path.join(dir, f), 'utf8');
    assert.doesNotMatch(text, /\$\d|\$ARGUMENTS\[/, `${f} uses a positional placeholder`);
  }
});

test('post-verify round: newsroom.ps1 runs it once after publish, only when a story needs it, with a fresh verify folder', () => {
  const ps = read(plugin, 'runner', 'newsroom.ps1');
  const order = ['Invoke-Runner "publish"', 'Invoke-Runner "post-verify-prepare" @("research")', 'Get-RunnerList "post-verify-pending"',
    'Invoke-Stage "revise" "work" "$Date post-verify"', 'Invoke-Runner "prepare-revised" @("research")', 'Invoke-Runner "submit-revised" @("research")',
    'Get-RunnerList "to-verify-revised"', 'Invoke-Stage "verify" "verify-r2\\$id" "$Date $id verify-r2"', 'Invoke-Stage "corrections"'];
  let at = -1;
  for (const step of order) { const i = ps.indexOf(step, at + 1); assert.ok(i > at, `${step} in order`); at = i; }
  assert.match(ps, /if \(\$elapsed -lt \$RoundLatestHour -and @\(Get-RunnerList "post-verify-pending"\)\.Count -gt 0\) \{/, 'skipped when nothing is pending or the run is late');
  assert.match(ps, /\$RoundLatestHour = 18/, 'the round starts only in the first 18 hours of the run (review R3)');
  assert.match(ps, /if \(\$elapsed -ge \$RoundLatestHour\) \{\s*Write-Log \("post-verify revision round skipped/, 'a late run skips the round and says so');
  assert.equal(ps.split('Invoke-Runner "post-verify-prepare"').length, 2, 'one round per run');
  assert.match(read(plugin, 'commands', 'verify.md'), /verify-r2/);
  const revise = read(plugin, 'commands', 'revise.md');
  assert.match(revise, /post-verify-round\.json/);
  assert.match(revise, /never argues with the verifier/);
  assert.match(read(plugin, 'agents', 'reporter.md'), /Post-verify round/);
  assert.match(read(plugin, 'agents', 'discovery-editor.md'), /within the last 48 hours[\s\S]*within the last 72 hours/);
  assert.match(read(plugin, 'commands', 'research.md'), /Skill tool/);
});
