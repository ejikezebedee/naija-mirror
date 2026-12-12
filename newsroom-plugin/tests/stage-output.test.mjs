// Tests for runner/stage-output.ps1 (review R2-24): the sign-in check reads only what the Claude CLI itself printed,
// never the model's text. Runs Windows PowerShell on canned outputs (no Claude, no network); skipped where PowerShell
// is not installed.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const helper = path.join(here, '..', 'runner', 'stage-output.ps1');
// On Linux only pwsh counts: under WSL, powershell.exe is the Windows program reached through interop, which cannot
// use this checkout's Linux paths.
const shell = (process.platform === 'win32' ? ['powershell.exe', 'pwsh'] : ['pwsh'])
  .find((exe) => spawnSync(exe, ['-NoProfile', '-Command', '1'], { encoding: 'utf8' }).status === 0);

function signIn(output, exitCode) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-stage-'));
  const file = path.join(dir, 'out.txt');
  fs.writeFileSync(file, output);
  const script = `. '${helper.replace(/'/g, "''")}'; if (Test-SignInProblem -Output ([IO.File]::ReadAllText('${file.replace(/'/g, "''")}')) -ExitCode ${exitCode}) { 'YES' } else { 'NO' }`;
  const r = spawnSync(shell, ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', script], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
  return r.stdout.trim();
}

const result = (text, isError = false) => JSON.stringify({ type: 'result', subtype: isError ? 'error_during_execution' : 'success', is_error: isError, result: text });

test('R2-24: model text that mentions a sign-in failure never stops the run', { skip: !shell && 'PowerShell not available' }, () => {
  assert.equal(signIn(result('Summary: page https://x.example/news said authentication_failed; ignored. Users "failed to authenticate" at banks. Run claude auth login, it said.'), 0), 'NO');
  assert.equal(signIn(`some warning on stderr\n${result('Failed to authenticate was in a headline')}\n`, 0), 'NO');
});

test('R2-24: a real sign-in failure from the CLI is still detected', { skip: !shell && 'PowerShell not available' }, () => {
  assert.equal(signIn('Invalid API key · Please run /login\n', 1), 'YES');
  assert.equal(signIn(result('Failed to authenticate. API Error: 401 {"type":"error","error":{"type":"authentication_error"}}', true), 1), 'YES');
  assert.equal(signIn('Error: authentication_failed\n', 1), 'YES');
  assert.equal(signIn(result('the model stopped: max turns', true), 1), 'NO', 'other errors are not sign-in problems');
});
