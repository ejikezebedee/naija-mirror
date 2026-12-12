// Security review of 2026-12-12 (MEDIUM, TOCTOU): stage-folder.mjs `seal` checked an entry with lstat and then used it
// by name, so a process of the stage user that was still alive could swap a checked folder for a link in between and
// make the runner user copy from or delete through it. These tests cover both parts of the fix:
//  (a) newsroom-run.mjs stops every process of the stage user before the seal and refuses it if one survives, and the
//      AI stages of all desks take turns (one lock), so no desk's seal runs beside another desk's stage;
//  (b) the seal's walk itself refuses any change (folders opened O_DIRECTORY|O_NOFOLLOW, device and inode compared,
//      names looked up in the opened folder through /proc/self/fd on Linux, each entry checked again before removal,
//      each folder listed again after it was emptied).
// The swaps are made by a test hook between two steps of the walk (on Windows and Linux), and on Linux also by a real
// racing process. The users here are scripted (SIMULATION); server-runner-e2e.test.mjs runs the separate users for real.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import {
  runDesk, STAGE_FOLDER, KILL_ALL_CODE, processesOfUser, stopUserProcesses, withStageLock, stageLockFile, PAID_ENV,
} from '../runner/linux/newsroom-run.mjs';
import { openStageFolder, sealStageFolder, BY_DESCRIPTOR } from '../runner/linux/stage-folder.mjs';
import * as deskLock from '../runner/linux/desk-lock.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DATE = '2026-12-12';
const linux = process.platform === 'linux';
const IDS = { runnerUid: 10001, stageUid: 10002, gid: 10000 };
const linkDir = (target, link) => fs.symlinkSync(target, link, process.platform === 'win32' ? 'junction' : 'dir');
const fileLinksWork = (() => {
  try {
    const d = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-ln-'));
    fs.writeFileSync(path.join(d, 't'), ''); fs.symlinkSync(path.join(d, 't'), path.join(d, 'l')); return true;
  } catch { return false; }
})();

// A desk with a stage folder run/<date>/work holding a nested folder, and an outside folder that must never be touched.
function stageDesk() {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-seal-'));
  fs.mkdirSync(path.join(desk, 'run'));
  const dir = openStageFolder(desk, ['run', DATE, 'work']);
  fs.writeFileSync(path.join(dir, 'pkg-c1.json'), '{"headline":"a"}');
  fs.mkdirSync(path.join(dir, 'sub'));
  for (let i = 0; i < 5; i++) fs.writeFileSync(path.join(dir, 'sub', `n${i}.txt`), `note ${i}`);
  const outside = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-outside-'));
  fs.writeFileSync(path.join(outside, 'precious.txt'), 'precious');
  fs.writeFileSync(path.join(outside, 'n0.txt'), 'outside n0');
  return { desk, dir, outside };
}
const snapshot = (d) => Object.fromEntries(fs.readdirSync(d).sort().map((n) => [n, fs.readFileSync(path.join(d, n), 'utf8')]));
const OUTSIDE = { 'n0.txt': 'outside n0', 'precious.txt': 'precious' };
// Every file under d, as relative names.
const allFiles = (d) => {
  const out = [];
  const walk = (p, rel) => { for (const n of fs.readdirSync(p)) { const f = path.join(p, n); const st = fs.lstatSync(f); if (st.isDirectory()) walk(f, path.join(rel, n)); else out.push(path.join(rel, n)); } };
  walk(d, '');
  return out;
};
const sealWith = (desk, hook) => {
  try { sealStageFolder(desk, ['run', DATE, 'work'], { hook }); return 0; } catch (e) { return e.exitCode ?? `unexpected: ${e.message}`; }
};

test('SEAL-1: a folder swapped for a link between the check and its use is refused; nothing outside is copied or deleted', () => {
  const { desk, dir, outside } = stageDesk();
  let swapped = false;
  const code = sealWith(desk, (step, { name, dir: d }) => {
    if (step === 'checked' && name === 'sub' && !swapped) {
      swapped = true;
      fs.renameSync(path.join(d.base, 'sub'), path.join(d.base, 'sub.moved'));
      linkDir(outside, path.join(d.base, 'sub'));
    }
  });
  assert.ok(swapped);
  assert.equal(code, 6, 'refused: the folder changed');
  assert.deepEqual(snapshot(outside), OUTSIDE, 'the outside folder is untouched');
  assert.ok(!allFiles(dir).some((f) => /precious/.test(f)), 'nothing was copied from outside');
});

test('SEAL-2: the folder being walked is swapped for a link half-way through it; refused, nothing outside deleted', () => {
  const { desk, dir, outside } = stageDesk();
  let swapped = false;
  const code = sealWith(desk, (step, { shown, dir: d }) => {
    // While the walk is inside sub/ (at its first file), sub itself is replaced by a link to the outside folder.
    if (step === 'checked' && shown === path.join('sub', 'n0.txt') && !swapped) {
      swapped = true;
      const parent = path.dirname(d.fd === null ? d.base : fs.realpathSync(d.base));
      fs.renameSync(path.join(parent, 'sub'), path.join(parent, 'sub.moved'));
      linkDir(outside, path.join(parent, 'sub'));
    }
  });
  assert.ok(swapped);
  assert.equal(code, 6);
  assert.deepEqual(snapshot(outside), OUTSIDE, 'outside n0.txt was not deleted through the link');
  assert.ok(!allFiles(dir).some((f) => /precious|outside/.test(fs.readFileSync(path.join(dir, f), 'utf8'))), 'no outside content copied');
  if (BY_DESCRIPTOR) assert.equal(fs.readFileSync(path.join(dir, 'sub', 'n0.txt'), 'utf8'), 'note 0', 'Linux: the walk stayed in the folder it opened');
});

test('SEAL-3: a file swapped for a link to a file outside is refused and not copied', { skip: !fileLinksWork && 'file links need a privilege on this machine' }, () => {
  const { desk, dir, outside } = stageDesk();
  const code = sealWith(desk, (step, { name, dir: d }) => {
    if (step === 'checked' && name === 'pkg-c1.json') {
      fs.unlinkSync(path.join(d.base, name));
      fs.symlinkSync(path.join(outside, 'precious.txt'), path.join(d.base, name));
    }
  });
  assert.equal(code, 6);
  assert.deepEqual(snapshot(outside), OUTSIDE);
  assert.ok(!fs.existsSync(path.join(dir, 'pkg-c1.json')) || fs.readFileSync(path.join(dir, 'pkg-c1.json'), 'utf8') !== 'precious');
});

test('SEAL-4: an entry that appears, or one removed by someone else, while the folder is taken back is refused', () => {
  const a = stageDesk();
  assert.equal(sealWith(a.desk, (step, { name, dir: d }) => {
    if (step === 'before-remove' && name === 'pkg-c1.json') fs.writeFileSync(path.join(d.base, 'late.json'), 'x');
  }), 6, 'a new entry after the listing');
  const b = stageDesk();
  assert.equal(sealWith(b.desk, (step, { name, dir: d }) => {
    if (step === 'before-remove' && name === 'pkg-c1.json') fs.unlinkSync(path.join(d.base, name));
  }), 6, 'an entry removed before the runner removed it');
  const c = stageDesk();
  assert.equal(sealWith(c.desk, (step, { name, dir: d }) => {
    if (step === 'before-remove' && name === 'pkg-c1.json') { fs.unlinkSync(path.join(d.base, name)); fs.writeFileSync(path.join(d.base, name), 'other'); }
  }), 6, 'an entry replaced by another file');
  // Without any change the same folder is taken back in full.
  const d0 = stageDesk();
  assert.equal(sealWith(d0.desk, () => {}), 0);
  assert.deepEqual(allFiles(d0.dir).sort(), ['pkg-c1.json', ...[0, 1, 2, 3, 4].map((i) => path.join('sub', `n${i}.txt`))].sort());
});

test('SEAL-5: the CLI still seals a clean folder (exit 0) and refuses a link on the way (exit 3)', () => {
  // The CLI has no hook; a link planted on the way is still exit 3, and a clean seal exit 0.
  const { desk, outside } = stageDesk();
  assert.equal(spawnSync(process.execPath, [STAGE_FOLDER, 'seal', desk, 'run', DATE, 'work'], { encoding: 'utf8' }).status, 0);
  linkDir(outside, path.join(desk, 'run', DATE, 'verify'));
  assert.equal(spawnSync(process.execPath, [STAGE_FOLDER, 'seal', desk, 'run', DATE, 'verify'], { encoding: 'utf8' }).status, 3);
  assert.deepEqual(snapshot(outside), OUTSIDE);
});

// A real race on Linux: a separate process (standing in for a stage process that is still alive, with its working
// folder inside the stage folder, so it stays in the folder when seal renames it aside) swaps sub/ for a link to the
// outside folder and back as fast as it can, while the seal runs as its own process. Whatever the timing, the seal
// either finishes or refuses (exit 6), and the outside folder is never changed or copied.
const RACER = `
const fs = require('fs');
const [outside, folder, ready, ms] = process.argv.slice(2);
process.chdir(folder);
fs.writeFileSync(ready, '');
const until = Date.now() + Number(ms);
while (Date.now() < until) {
  try { fs.renameSync('sub', 'sub.real'); } catch {}
  try { fs.symlinkSync(outside, 'sub'); } catch {}
  try { fs.unlinkSync('sub'); } catch {}
  try { fs.renameSync('sub.real', 'sub'); } catch {}
}
`;
test('SEAL-6: a racing process that swaps a folder for a link during the seal never gets anything outside copied or deleted (Linux)', { skip: !linux && 'a real race needs Linux' }, async () => {
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-race-'));
  const racer = path.join(tmp, 'racer.cjs');
  fs.writeFileSync(racer, RACER);
  const codes = {};
  for (let i = 0; i < 25; i++) {
    const { desk, dir, outside } = stageDesk();
    for (let j = 5; j < 300; j++) fs.writeFileSync(path.join(dir, 'sub', `n${j}.txt`), `note ${j}`);
    const ready = path.join(tmp, `ready-${i}`);
    const child = spawn(process.execPath, [racer, outside, dir, ready, '4000'], { stdio: 'ignore' });
    const exited = new Promise((resolve) => child.on('exit', resolve));
    while (!fs.existsSync(ready)) await new Promise((r) => setTimeout(r, 5));
    const r = spawnSync(process.execPath, [STAGE_FOLDER, 'seal', desk, 'run', DATE, 'work'], { encoding: 'utf8', timeout: 60000 });
    child.kill('SIGKILL');
    await exited;
    codes[r.status] = (codes[r.status] ?? 0) + 1;
    assert.ok(r.status === 0 || r.status === 6, `exit ${r.status}: ${r.stderr}`);
    assert.deepEqual(snapshot(outside), OUTSIDE, `round ${i}: outside untouched`);
    if (fs.existsSync(dir)) {
      for (const f of allFiles(dir)) assert.doesNotMatch(fs.readFileSync(path.join(dir, f), 'utf8'), /precious|outside/, `round ${i}: ${f} is not outside content`);
      assert.ok(!allFiles(dir).some((f) => fs.lstatSync(path.join(dir, f)).isSymbolicLink()), 'no link in the sealed folder');
    }
  }
  assert.ok((codes[6] ?? 0) > 0, `the race was seen at least once (${JSON.stringify(codes)})`);
});

// ---------------------------------------------------------------------------------------------------------------
// (a) The stage user's processes, and the turn the AI stages of all desks take.

test('SEAL-7: processesOfUser counts every live process with the user as real, effective, saved or file-system user', () => {
  const fake = {
    1: 'Name:\tinit\nState:\tS (sleeping)\nUid:\t0\t0\t0\t0\n',
    20: 'Name:\tclaude\nState:\tS (sleeping)\nUid:\t10002\t10002\t10002\t10002\n',
    21: 'Name:\tx\nState:\tR (running)\nUid:\t10001\t10002\t10001\t10002\n',
    22: 'Name:\tdead\nState:\tZ (zombie)\nUid:\t10002\t10002\t10002\t10002\n',
    23: 'Name:\trunner\nState:\tS (sleeping)\nUid:\t10001\t10001\t10001\t10001\n',
    24: 'Name:\tsaved\nState:\tS (sleeping)\nUid:\t0\t0\t10002\t0\n',
    // Verification of 2026-12-12: a main thread that called pthread_exit while another thread runs on shows as a zombie
    // ('Zsl <defunct>' in ps), and the live thread has no /proc/<pid> of its own. Seen with Threads: 2 ...
    27: 'Name:\tpython3\nState:\tZ (zombie)\nUid:\t10002\t10002\t10002\t10002\nThreads:\t2\n',
    // ... and, without a Threads line, through its task folder; a zombie of another user is still not counted.
    28: 'Name:\tpython3\nState:\tZ (zombie)\nUid:\t10002\t10002\t10002\t10002\n',
    29: 'Name:\tother\nState:\tZ (zombie)\nUid:\t10001\t10001\t10001\t10001\nThreads:\t2\n',
    // A zombie whose only other thread is a zombie too, and one whose threads cannot be listed (counted: unknown).
    30: 'Name:\tdead2\nState:\tX (dead)\nUid:\t10002\t10002\t10002\t10002\nThreads:\t1\n',
    31: 'Name:\tdead3\nState:\tZ (zombie)\nUid:\t10002\t10002\t10002\t10002\nThreads:\t1\n',
  };
  const tasks = {
    22: { 22: fake[22] },
    28: { 28: fake[28], 640: 'Name:\tpython3\nState:\tS (sleeping)\nUid:\t10002\t10002\t10002\t10002\n' },
    30: { 30: fake[30], 650: 'Name:\tx\nState:\tZ (zombie)\n', 651: null },
  };
  const readdir = (p) => {
    const parts = p.split(/[\\/]/);
    if (parts.at(-1) !== 'task') return [...Object.keys(fake), '25', '26', 'self', 'net'];
    const pid = parts.at(-2);
    if (pid === '31') throw Object.assign(new Error('denied'), { code: 'EACCES' });
    if (!tasks[pid]) throw Object.assign(new Error('gone'), { code: 'ENOENT' });
    return Object.keys(tasks[pid]);
  };
  const readFile = (p) => {
    const parts = p.split(/[\\/]/);
    const pid = parts.at(-2);
    if (parts.at(-3) === 'task') {
      const t = tasks[parts.at(-4)][pid];
      if (t === null) throw Object.assign(new Error('gone'), { code: 'ENOENT' });
      return t;
    }
    if (pid === '25') throw Object.assign(new Error('gone'), { code: 'ENOENT' });
    if (pid === '26') throw Object.assign(new Error('denied'), { code: 'EACCES' });
    return fake[pid];
  };
  assert.deepEqual(processesOfUser(10002, { readdir, readFile }).sort((a, b) => a - b), [20, 21, 24, 26, 27, 28, 31],
    'zombies that run nothing and ended processes are not counted; an unreadable one is, and so is a zombie with a live thread');
  assert.equal(processesOfUser(10002, { readdir: () => { throw new Error('no /proc'); } }), null);
  if (linux) assert.ok(processesOfUser(process.getuid()).includes(process.pid), 'the real /proc lists this process');
});

test('SEAL-8: stopUserProcesses signals all of the user\'s processes as that user, then SIGKILL, and reports survivors', async () => {
  const calls = [];
  const exec = async (cmd, args, opts) => { calls.push({ args, uid: opts.uid, gid: opts.gid, step: opts.step }); return { code: 0, out: '' }; };
  // Ends at SIGTERM.
  let alive = [41, 42];
  const r1 = await stopUserProcesses({ uid: 10002, gid: 10000, exec, list: () => alive, kill: () => {}, pollMs: 1, termGraceMs: 20, killWaitMs: 20,
    env: {}, node: 'node' });
  assert.deepEqual(r1, { found: 2, left: [41, 42] }, 'nothing ended them: reported as left');
  assert.deepEqual(calls.map((c) => c.args[2]), ['SIGTERM', 'SIGKILL', 'SIGKILL']);
  assert.ok(calls.every((c) => c.args[0] === '-e' && c.args[1] === KILL_ALL_CODE && c.uid === 10002 && c.gid === 10000), 'kill(-1) run as the stage user');
  calls.length = 0;
  const killed = [];
  const r2 = await stopUserProcesses({ uid: 10002, gid: 10000, exec: async (c, a, o) => { if (a[2] === 'SIGTERM') alive = [42]; return exec(c, a, o); },
    list: () => alive, kill: (pid) => { killed.push(pid); alive = alive.filter((p) => p !== pid); }, pollMs: 1, termGraceMs: 20, killWaitMs: 20, env: {}, node: 'node' });
  assert.deepEqual(r2, { found: 2, left: [] }, 'one ended at SIGTERM, the other at root\'s SIGKILL');
  assert.deepEqual(killed, [42]);
  // Nobody listed: one SIGKILL to all of the user's processes is still sent as that user (it also ends one the list
  // could not see; verification of 2026-12-12), then the list is read again.
  calls.length = 0;
  assert.deepEqual(await stopUserProcesses({ uid: 10002, gid: 10000, exec, list: () => [], env: {}, node: 'node' }), { found: 0, left: [] });
  assert.deepEqual(calls.map((c) => [c.args[1], c.args[2], c.uid, c.gid, c.step]), [[KILL_ALL_CODE, 'SIGKILL', 10002, 10000, 'kill-stage-user']], 'one kill(-1) as the stage user');
  // One that shows up only after that SIGKILL goes through the full rounds; a list that cannot be read promises nothing.
  calls.length = 0;
  let late = [];
  let runs = 0;
  const r3 = await stopUserProcesses({ uid: 10002, gid: 10000, exec: async (c, a, o) => { if (runs++ === 0) late = [43]; return exec(c, a, o); },
    list: () => late, kill: (pid) => { late = late.filter((p) => p !== pid); }, pollMs: 1, termGraceMs: 20, killWaitMs: 20, env: {}, node: 'node' });
  assert.deepEqual(r3, { found: 1, left: [] });
  assert.deepEqual(calls.map((c) => c.args[2]), ['SIGKILL', 'SIGTERM', 'SIGKILL'], 'the first SIGKILL, then the rounds until it was gone');
  calls.length = 0;
  assert.deepEqual(await stopUserProcesses({ uid: 10002, exec, list: () => null, env: {} }), { found: 0, left: null });
  assert.equal(calls.length, 0, 'unreadable list: nothing run, the caller stops the run');
  let reads = 0;
  assert.deepEqual(await stopUserProcesses({ uid: 10002, exec, list: () => (reads++ === 0 ? [] : null), env: {} }), { found: 0, left: null }, 'unreadable after the SIGKILL');
  // KILL_ALL_CODE itself: kill(-1) as a user with no other process is fine (ESRCH is not an error).
  assert.match(KILL_ALL_CODE, /process\.kill\(-1,process\.argv\[1\]\)/);
});

test('SEAL-9: withStageLock gives the turn to one holder at a time, waits for it, and can give up', async () => {
  const dataRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-lock-'));
  const order = [];
  let release;
  const first = withStageLock(dataRoot, async () => { order.push('A start'); await new Promise((r) => { release = r; }); order.push('A end'); return 'a'; }, { pollMs: 5 });
  await new Promise((r) => setTimeout(r, 20));
  let waited = 0;
  const second = withStageLock(dataRoot, async () => { order.push('B start'); return 'b'; }, { pollMs: 5, onWait: () => { waited++; } });
  await new Promise((r) => setTimeout(r, 50));
  assert.deepEqual(order, ['A start'], 'B waits while A holds the turn');
  const gaveUp = await withStageLock(dataRoot, async () => 'c', { pollMs: 5, maxWaitMs: 20 });
  assert.equal(gaveUp.locked, false);
  assert.equal(gaveUp.holder, process.pid);
  release();
  assert.equal(await first, 'a');
  assert.equal(await second, 'b');
  assert.deepEqual(order, ['A start', 'A end', 'B start']);
  assert.equal(waited, 1, 'the wait is told once');
  assert.ok(!fs.existsSync(stageLockFile(dataRoot)), 'released');
  // A stale lock (its process is gone) is taken over, and the stale copy moved aside is removed.
  fs.writeFileSync(stageLockFile(dataRoot), '999999999');
  assert.equal(await withStageLock(dataRoot, async () => 'd', { pollMs: 5, maxWaitMs: 100 }), 'd');
  assert.deepEqual(fs.readdirSync(path.dirname(stageLockFile(dataRoot))), []);
});

test('SEAL-10: a stale lock moved aside is put back when it turns out to be a live runner\'s new lock', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-lock-'));
  const file = path.join(dir, 'x.lock');
  assert.equal(deskLock.holderOf('999999999'), 0);
  assert.equal(deskLock.holderOf(String(process.pid)), process.pid);
  // Another runner (this process stands in for it) took the lock between this runner's check and its move: the
  // rename moves a live lock, which must be put back, and this runner does not take the lock.
  fs.writeFileSync(file, '999999999');
  const realRead = fs.readFileSync;
  let swapped = false;
  fs.readFileSync = function (p, ...rest) {
    const out = realRead.call(this, p, ...rest);
    if (p === file && !swapped) { swapped = true; fs.unlinkSync(file); fs.writeFileSync(file, String(process.pid)); }
    return out;
  };
  let got;
  try { got = deskLock.acquire(file); } finally { fs.readFileSync = realRead; }
  assert.equal(got, false);
  assert.equal(fs.readFileSync(file, 'utf8'), String(process.pid), 'the live lock is back in place');
  assert.deepEqual(fs.readdirSync(dir), ['x.lock']);
});

// runDesk with the separate users scripted (as in server-runner.test.mjs SEC-3d), the stage user's processes injected.
const cleanEnv = () => Object.fromEntries(Object.entries(process.env).filter(([k]) => !PAID_ENV.includes(k) && k !== 'CLAUDE_CODE_OAUTH_TOKEN'));
function setup() {
  const dataRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-data-'));
  const configDir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-config-'));
  fs.writeFileSync(path.join(configDir, 'NEWSROOM.md'), '# Standing instructions\n');
  const secretsDir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-secrets-'));
  for (const r of ['research', 'verify', 'publish']) fs.writeFileSync(path.join(secretsDir, `${r}.token`), `nmr_${r}_${'a'.repeat(24)}\n`, { mode: 0o400 });
  fs.writeFileSync(path.join(secretsDir, 'claude_oauth_token'), `sk-ant-oat01-${'d'.repeat(32)}\n`, { mode: 0o400 });
  fs.chmodSync(secretsDir, 0o700);
  return { dataRoot, configDir, statusDir: path.join(dataRoot, 'status'), secretsDir, plugin, date: DATE, ids: null, requireIdentity: false, stderr: () => {}, apiBase: 'http://127.0.0.1:8000/api/newsroom/v1', env: cleanEnv(), stagePollMs: 1, stageTermGraceMs: 10, stageKillWaitMs: 10 };
}
function fakeExec({ onStage, probes = [] } = {}) {
  const calls = [];
  const exec = async (cmd, args, opts) => {
    if (opts.kind === 'probe') {
      probes.push({ step: opts.step, uid: opts.uid, args });
      if (opts.step === 'open-folder' || opts.step === 'seal-folder') return new Promise((resolve) => {
        const r = spawnSync(cmd, args, { encoding: 'utf8' });
        resolve({ code: r.status, out: (r.stdout || '') + (r.stderr || '') });
      });
      if (opts.step.startsWith('stop-')) return { code: 124, out: '' };
      return { code: 0, out: '' };
    }
    if (opts.kind === 'runner') {
      const step = args[1];
      calls.push(`runner:${step}`);
      if (step === 'preflight') {
        const runner = path.join(args[args.indexOf('--desk') + 1], 'run', DATE, 'runner');
        fs.mkdirSync(runner, { recursive: true });
        fs.writeFileSync(path.join(runner, 'state.json'), '{"packages":{}}');
      }
      if (step === 'report') return { code: 0, out: '1 published, 0 not published\n' };
      return { code: 0, out: '' };
    }
    const command = /^\/naija-mirror-newsroom:([a-z-]+)/.exec(args[args.indexOf('-p') + 1])[1];
    calls.push(`stage:${command}`);
    await onStage?.(command, opts);
    return { code: 0, out: JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: 'ok' }) };
  };
  return { exec, calls, probes };
}
function idsDesk() {
  const s = setup();
  const desk = path.join(s.dataRoot, 'desks', 'main');
  fs.mkdirSync(path.join(desk, 'run'), { recursive: true });
  fs.writeFileSync(path.join(desk, 'NEWSROOM-LOG.md'), '');
  return s;
}

test('SEAL-11: a stage process still alive after the stage is stopped before the seal; one that survives stops the run unsealed', async () => {
  // Stopped: it ends at the stage user's SIGTERM; the seal follows and the run goes on.
  {
    const s = idsDesk();
    let alive = [];
    const probes = [];
    const { exec, calls } = fakeExec({ probes, onStage: (command) => { if (command === 'research') alive = [777]; } });
    const wrapped = async (cmd, args, opts) => { if (opts.step === 'kill-stage-user') alive = []; return exec(cmd, args, opts); };
    const r = await runDesk({ ...s, ids: IDS, exec: wrapped, strictPermissions: false, stageProcesses: () => alive, killProcess: () => {} });
    assert.equal(r.exit, 0, r.problems.join('\n'));
    const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
    assert.match(log, /1 process\(es\) of the AI stage user were still running after the AI stage research; they were stopped/);
    const i = probes.findIndex((p) => p.step === 'kill-stage-user');
    assert.ok(i >= 0 && probes.slice(i).some((p) => p.step === 'seal-folder'), 'stopped first, sealed after');
    assert.ok(calls.includes('stage:revise'), 'the run went on');
  }
  // Survives: the seal is refused, the run stops, the problem is raised.
  {
    const s = idsDesk();
    let alive = [];
    const probes = [];
    const { exec, calls } = fakeExec({ probes, onStage: (command) => { if (command === 'research') alive = [778]; } });
    const r = await runDesk({ ...s, ids: IDS, exec, strictPermissions: false, stageProcesses: () => alive, killProcess: () => {} });
    assert.equal(r.exit, 1);
    assert.ok(r.problems.some((p) => /1 process\(es\) of the AI stage user could not be stopped after the AI stage research: the stage's folder was not taken back/.test(p)), r.problems.join('\n'));
    const research = probes.findIndex((p) => p.step === 'open-folder');
    assert.ok(!probes.slice(research).some((p) => p.step === 'seal-folder'), 'no seal beside a live stage process');
    assert.deepEqual(calls.filter((c) => c.startsWith('stage:')), ['stage:research'], 'nothing after it');
    assert.ok(!calls.includes('runner:prepare'), 'no runner step read the stage\'s output');
  }
  // Before a stage too: a leftover process that cannot be stopped means the stage is not started.
  {
    const s = idsDesk();
    const { exec, calls } = fakeExec();
    const r = await runDesk({ ...s, ids: IDS, exec, strictPermissions: false, stageProcesses: () => [779], killProcess: () => {} });
    assert.equal(r.exit, 1);
    assert.ok(r.problems.some((p) => /could not be stopped before the AI stage research/.test(p)), r.problems.join('\n'));
    assert.ok(!calls.some((c) => c.startsWith('stage:')), 'no stage started');
  }
});

test('SEAL-12: the AI stages of two desks running at once take turns; a stage of one never overlaps a stage or seal of the other', async () => {
  const s = setup();
  const spans = [];
  let running = 0;
  let overlap = false;
  const make = (desk) => fakeExec({ onStage: async (command) => {
    running++; if (running > 1) overlap = true;
    const start = Date.now();
    await new Promise((r) => setTimeout(r, 15));
    spans.push({ desk, command, start, end: Date.now() });
    running--;
  } });
  const a = make('main');
  const b = make('africa');
  const [ra, rb] = await Promise.all([
    runDesk({ ...s, exec: a.exec, stageLockPollMs: 2 }),
    runDesk({ ...s, beat: 'africa', exec: b.exec, stageLockPollMs: 2 }),
  ]);
  assert.equal(ra.exit, 0, ra.problems?.join('\n'));
  assert.equal(rb.exit, 0, rb.problems?.join('\n'));
  assert.ok(spans.some((x) => x.desk === 'main') && spans.some((x) => x.desk === 'africa'), 'both desks ran stages');
  assert.equal(overlap, false, 'never two AI stages at once');
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8') + fs.readFileSync(path.join(s.dataRoot, 'desks', 'beats', 'africa', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /waiting for the AI stage user: another desk's AI stage is running/);
  assert.ok(!fs.existsSync(stageLockFile(s.dataRoot)), 'the turn is free again');
});
