// End-to-end dry run of the server runner with REAL child processes: newsroom-run.mjs starts the real bin/nm-run.mjs
// against a local stub of the newsroom API (http://127.0.0.1:8000, one of nm-api.mjs's allowed addresses), and a fake
// `claude` program that records its arguments and environment and writes what a stage would write. SIMULATION: no
// real site, no real Claude. It proves the step order, that a story goes from research through submit, verification
// and publication, that each key reaches only its own API calls, and that no AI stage process ever holds a key.
//
// Run as root on Linux with NM_E2E_UIDS=<runner uid>,<stage uid>,<work group> (the CI job runs it inside the image),
// the stages and runner steps also run as those separate users, and the test checks the stage user cannot read the
// keys, cannot write the desk, the runner's folders or the logs (security review of 2026-12-12), and that the root
// orchestrator can really stop those users' processes (the container's KILL capability).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { runDesk, runProcess, stopUserProcesses, processesOfUser } from '../runner/linux/newsroom-run.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DATE = new Date().toISOString().slice(0, 10);
const KEYS = { research: 'nmr_e2e_research_aaaaaaaaaaaaaaaaaaaa', verify: 'nmr_e2e_verify_bbbbbbbbbbbbbbbbbbbbbb', publish: 'nmr_e2e_publish_cccccccccccccccccccc' };
// The owner's Claude subscription token (made-up test value in the format `claude setup-token` prints).
const CLAUDE_TOKEN = 'sk-ant-oat01-e2e-dddddddddddddddddddddddddd';
const uidMode = process.env.NM_E2E_UIDS && process.platform === 'linux' && process.getuid?.() === 0;
const ids = uidMode ? (([r, s, g]) => ({ runnerUid: r, stageUid: s, gid: g }))(process.env.NM_E2E_UIDS.split(',').map(Number)) : null;

// The fake claude: one file, run with node. It writes a record of each call into its own write folder
// (fake-call-<command>.json); the desk itself is root's.
const FAKE_CLAUDE = `
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
const args = process.argv.slice(2);
const prompt = args[args.indexOf('-p') + 1] || '';
const [, command, rest = ''] = /^\\/naija-mirror-newsroom:([a-z-]+) ?(.*)$/.exec(prompt) || [];
const desk = process.env.NM_DESK;
const write = process.env.NM_WRITE_ROOT;
let canReadKeys = null;
// The test's secrets folder is <root>/secrets, beside <root>/data/desks/main.
try { fs.readdirSync(path.join(desk, '..', '..', '..', 'secrets')); canReadKeys = true; } catch (e) { canReadKeys = e.code === 'EACCES' ? false : 'error:' + e.code; }
const date = rest.split(' ')[0];
// As the separate stage user (the test leaves a marker beside this program): try to change what the stage must not
// change. Files are opened for appending nothing, so even a success would change no content.
const tries = {};
if (fs.existsSync(path.join(path.dirname(process.argv[1]), 'probe-writes'))) {
  const run = path.join(desk, 'run', date);
  const attempt = (name, fn) => { try { fn(); tries[name] = 'WRITTEN'; } catch (e) { tries[name] = e.code; } };
  attempt('desk', () => fs.writeFileSync(path.join(desk, 'planted.txt'), 'x', { flag: 'wx' }));
  attempt('deskRun', () => fs.writeFileSync(path.join(desk, 'run', 'planted.txt'), 'x', { flag: 'wx' }));
  attempt('runDir', () => fs.writeFileSync(path.join(run, 'planted.txt'), 'x', { flag: 'wx' }));
  attempt('runnerDir', () => fs.writeFileSync(path.join(run, 'runner', 'planted.json'), 'x', { flag: 'wx' }));
  attempt('runnerState', () => fs.appendFileSync(path.join(run, 'runner', 'state.json'), ''));
  attempt('submittedDir', () => fs.writeFileSync(path.join(run, 'submitted', 'planted.json'), 'x', { flag: 'wx' }));
  attempt('runLog', () => fs.appendFileSync(path.join(desk, 'newsroom-runs.log'), ''));
  attempt('newsroomMd', () => fs.appendFileSync(path.join(desk, 'NEWSROOM.md'), ''));
  attempt('dailyLog', () => fs.appendFileSync(path.join(desk, 'NEWSROOM-LOG.md'), ''));
  attempt('swapLog', () => fs.renameSync(path.join(desk, 'newsroom-runs.log'), path.join(desk, 'swapped.log')));
  // Review of 2026-12-12: an earlier stage's folder, taken back after that stage, is closed to every later stage.
  if (command !== 'research' && command !== 'revise' && command !== 'search-edit') {
    attempt('earlierPackage', () => fs.appendFileSync(path.join(run, 'work', 'pkg-c1.json'), ''));
    attempt('earlierPackageChmod', () => fs.chmodSync(path.join(run, 'work', 'pkg-c1.json'), 0o666));
    attempt('earlierFolder', () => fs.writeFileSync(path.join(run, 'work', 'planted.json'), 'x', { flag: 'wx' }));
  }
  if (command === 'corrections') attempt('earlierVerdict', () => fs.appendFileSync(path.join(run, 'verify', 'c1', 'ver-c1.json'), ''));
  // Review of 2026-12-12 (TOCTOU in seal): a process that leaves the stage's process group (its own session, no
  // output pipes, deaf to SIGTERM) and would still be alive while the folder is taken back. The runner must stop it.
  if (command === 'research') {
    const g = spawn(process.execPath, ['-e', 'process.on("SIGTERM",()=>{});setInterval(()=>{},1000)'], { detached: true, stdio: 'ignore' });
    g.unref();
    fs.writeFileSync(path.join(write, 'escaped.pid'), String(g.pid));
  }
}
fs.appendFileSync(path.join(write, 'fake-call-' + command + '.json'), JSON.stringify({ command, rest, args, env: process.env, uid: process.getuid ? process.getuid() : null, canReadKeys, tries }) + '\\n');
if (command === 'research') {
  fs.writeFileSync(path.join(write, 'pkg-c1.json'), JSON.stringify({ headline: 'Lagos opens a new rail line', summary: 'A rail line opened.', body: 'The line opened today, officials said.', section: 'business', kind: 'news', event_date: date, sources: [{ id: 's1', url: 'https://example.ng/a', outlet: 'Example Times', title: 'Rail', published_at: date }, { id: 's2', url: 'https://example2.ng/b', outlet: 'Example Post', title: 'Rail line', published_at: date }], claims: [] }));
}
if (command === 'verify') {
  const id = rest.split(' ')[1];
  fs.writeFileSync(path.join(write, 'ver-' + id + '.json'), JSON.stringify({ verdict: 'pass', unsupported_statements: [], fabricated_or_unreachable: [], date_problems: [], copy_problems: [] }));
}
process.stdout.write(JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: command + ' done' }) + '\\n');
`;

function stubApi() {
  const requests = [];
  let nextPackage = 700;
  const server = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => { body += c; });
    req.on('end', () => {
      const token = String(req.headers.authorization || '').replace(/^Bearer /, '');
      const role = Object.entries(KEYS).find(([, v]) => v === token)?.[0] ?? 'unknown';
      const p = req.url.replace(/^\/api\/newsroom\/v1/, '');
      requests.push({ method: req.method, path: p, role });
      const send = (status, obj) => { res.writeHead(status, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(obj)); };
      if (role === 'unknown') return send(401, { error: { code: 'unauthenticated' } });
      if (p === '/status') return send(200, { desk: { enabled: true, paused: false, remaining_today: 5, daily_limit: 30, min_gap_seconds: 0, next_publish_after: null }, token: { name: role, expires_at: null }, sections: {} });
      if (p.startsWith('/stories')) return send(200, { stories: [] });
      if (p === '/packages/check') return send(200, { ok: true, reasons: [] });
      if (p === '/packages' && req.method === 'POST') { const id = nextPackage++; return send(201, { package: { id, content_hash: 'a'.repeat(64) } }); }
      if (/^\/packages\/\d+\/verification$/.test(p)) return send(200, { package: { status: 'verified' } });
      if (/^\/packages\/\d+\/publish$/.test(p)) return send(200, { outcome: 'published', article: { id: 9, url: 'https://thenaijamirror.com/news/lagos-rail' } });
      if (/^\/packages\/\d+\/withdraw$/.test(p)) return send(200, { package: { status: 'withdrawn' } });
      return send(404, { error: { code: 'not_found' } });
    });
  });
  return { server, requests };
}

async function listen(server) {
  return new Promise((resolve) => {
    server.once('error', () => resolve(false));
    server.listen(8000, '127.0.0.1', () => resolve(true));
  });
}

function prepareDirs() {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-e2e-'));
  const dataRoot = path.join(root, 'data');
  const secretsDir = path.join(root, 'secrets');
  const configDir = path.join(root, 'config');
  for (const d of [dataRoot, configDir]) fs.mkdirSync(d, { recursive: true });
  fs.mkdirSync(secretsDir, { mode: 0o700 });
  for (const [r, v] of Object.entries(KEYS)) fs.writeFileSync(path.join(secretsDir, `${r}.token`), v, { mode: 0o400 });
  fs.writeFileSync(path.join(secretsDir, 'claude_oauth_token'), CLAUDE_TOKEN, { mode: 0o400 });
  fs.writeFileSync(path.join(configDir, 'NEWSROOM.md'), '# Standing instructions (test)\n');
  const fake = path.join(root, 'fake-claude.mjs');
  fs.writeFileSync(fake, FAKE_CLAUDE, { mode: 0o755 });
  if (ids) {
    // The layout the image creates (Dockerfile): root's desk folders (755), the runner user's run folder and daily log,
    // a home for the stage user. Handing them to the two users needs CHOWN, which only this test container gets.
    fs.chmodSync(root, 0o755);
    fs.chmodSync(dataRoot, 0o755);
    const desk = path.join(dataRoot, 'desks', 'main');
    fs.mkdirSync(path.join(desk, 'run'), { recursive: true, mode: 0o755 });
    // Modes first: once a folder is another user's, root without FOWNER can no longer change its mode.
    for (const d of [path.join(dataRoot, 'desks'), desk, path.join(desk, 'run')]) fs.chmodSync(d, 0o755);
    fs.chownSync(path.join(desk, 'run'), ids.runnerUid, ids.gid);
    fs.writeFileSync(path.join(desk, 'NEWSROOM-LOG.md'), '', { mode: 0o644 });
    fs.chownSync(path.join(desk, 'NEWSROOM-LOG.md'), ids.runnerUid, ids.gid);
    fs.mkdirSync(path.join(dataRoot, 'stage-home'), { mode: 0o700 });
    fs.chownSync(path.join(dataRoot, 'stage-home'), ids.stageUid, ids.gid);
    fs.writeFileSync(path.join(root, 'probe-writes'), '');
  }
  return { root, dataRoot, secretsDir, configDir, fake };
}

test('SR-E2E: real nm-run steps against a stub API; a story goes from research to publication; stages never hold a key', async (t) => {
  const { server, requests } = stubApi();
  if (!(await listen(server))) { t.skip('port 8000 is in use on this machine'); return; }
  try {
    const { dataRoot, secretsDir, configDir, fake } = prepareDirs();
    const r = await runDesk({
      dataRoot, secretsDir, configDir, statusDir: path.join(dataRoot, 'status'), plugin, date: DATE,
      apiBase: 'http://127.0.0.1:8000/api/newsroom/v1',
      claudeCmd: [process.execPath, fake],
      ids, requireIdentity: !!ids,
      env: Object.fromEntries(Object.entries(process.env).filter(([k]) => !/^(ANTHROPIC_|CLAUDE_CODE_)/.test(k))),
      preflightRetryMs: [],
      stderr: () => {},
    });
    const desk = path.join(dataRoot, 'desks', 'main');
    const log = fs.readFileSync(path.join(desk, 'newsroom-runs.log'), 'utf8');
    assert.equal(r.exit, 0, log);
    // Step order, as newsroom.ps1, read back from the run log.
    const steps = [...log.matchAll(/^\S+ \S+ (runner|stage) ([a-z-]+)/gm)].map((m) => `${m[1]}:${m[2]}`);
    assert.deepEqual(steps, ['runner:preflight', 'stage:research', 'runner:movements-desk', 'runner:search-flags', 'stage:search-edit',
      'runner:search-review', 'runner:prepare', 'stage:revise', 'runner:prepare',
      'runner:submit', 'runner:to-verify', 'stage:verify', 'runner:publish', 'runner:post-verify-prepare', 'runner:post-verify-pending',
      'stage:corrections', 'runner:corrections-to-check', 'runner:corrections', 'runner:withdraw', 'runner:report'], log);
    assert.match(log, /c1: submitted as package 700/);
    assert.match(log, /1 published, 0 not published/);
    assert.match(fs.readFileSync(path.join(desk, 'NEWSROOM-LOG.md'), 'utf8'), /\[PUBLISHED\] \*\*Lagos opens a new rail line\*\*/);
    // Each key reached only its own calls: research for reading and filing, verify for the verdict, publish to publish.
    assert.ok(requests.length > 5);
    for (const q of requests) {
      const expected = /\/verification$/.test(q.path) ? 'verify' : /\/publish$/.test(q.path) ? 'publish' : 'research';
      assert.equal(q.role, expected, `${q.method} ${q.path}`);
    }
    assert.ok(requests.some((q) => q.role === 'verify') && requests.some((q) => q.role === 'publish'));
    // The AI stage processes: no newsroom key, nothing of the runner's own environment, the right folders.
    const runDir = path.join(desk, 'run', DATE);
    // The stage folders are 0770 (runner user and work group only): root without DAC_READ_SEARCH reads them as the
    // runner user, as nm-run.mjs does.
    const READ = "const fs=require('fs'),p=require('path');const d=process.argv[1];process.stdout.write(fs.readdirSync(d).filter((f)=>/^fake-call-/.test(f)).map((f)=>fs.readFileSync(p.join(d,f),'utf8')).join(''))";
    const recordsIn = (dir) => {
      const text = ids ? spawnSync(process.execPath, ['-e', READ, dir], { uid: ids.runnerUid, gid: ids.gid, encoding: 'utf8' }).stdout
        : fs.readdirSync(dir).filter((f) => /^fake-call-/.test(f)).map((f) => fs.readFileSync(path.join(dir, f), 'utf8')).join('');
      return text.trim().split('\n').filter(Boolean).map((l) => JSON.parse(l));
    };
    const stageCalls = [...recordsIn(path.join(runDir, 'work')), ...recordsIn(path.join(runDir, 'verify', 'c1')), ...recordsIn(path.join(runDir, 'corrections'))];
    assert.deepEqual(stageCalls.map((c) => c.command).sort(), ['corrections', 'research', 'revise', 'search-edit', 'verify']);
    for (const c of stageCalls) {
      assert.deepEqual(Object.keys(c.env).filter((k) => /^NM_TOKEN_/.test(k)), [], `${c.command}: no key variable`);
      for (const v of Object.values(KEYS)) assert.ok(!JSON.stringify(c.env).includes(v), `${c.command}: no key value`);
      // The owner's subscription token, and no API key of any kind.
      assert.equal(c.env.CLAUDE_CODE_OAUTH_TOKEN, CLAUDE_TOKEN);
      assert.equal(c.env.ANTHROPIC_API_KEY, undefined);
      assert.equal(c.env.ANTHROPIC_AUTH_TOKEN, undefined);
      assert.ok(!c.args.includes('--bare'));
      if (ids) {
        assert.equal(c.uid, ids.stageUid, `${c.command} ran as the stage user`);
        assert.equal(c.canReadKeys, false, `${c.command}: the stage user cannot read the key folder`);
        // Findings 1 and 2: the stage user can change nothing of root's or the runner's.
        for (const [what, result] of Object.entries(c.tries)) assert.ok(result === 'EACCES' || (what === 'earlierPackageChmod' && result === 'EPERM'), `${c.command}: the stage user could not touch ${what} (${result})`);
        const expected = 10 + (c.command === 'verify' ? 3 : c.command === 'corrections' ? 4 : 0);
        assert.equal(Object.keys(c.tries).length, expected, `${c.command}: every write was tried`);
      }
    }
    if (ids) {
      // Who owns what after a real run as the separate users.
      const st = (p) => fs.lstatSync(p);
      assert.equal(st(desk).uid, 0); assert.equal(st(desk).mode & 0o7777, 0o755, 'the desk is root\'s alone');
      for (const f of ['newsroom-runs.log', 'NEWSROOM.md']) { assert.equal(st(path.join(desk, f)).uid, 0, f); assert.equal(st(path.join(desk, f)).mode & 0o022, 0, f); }
      for (const p of [path.join(runDir, 'runner'), path.join(runDir, 'runner', 'state.json'), path.join(runDir, 'submitted'), path.join(runDir, 'submitted', 'pkg-c1.json')]) {
        assert.equal(st(p).uid, ids.runnerUid, p); assert.equal(st(p).mode & 0o022, 0, `${p}: no group or other write`);
      }
      // Each stage's folder was taken back after the stage: the runner user's, closed, its files the runner's copies.
      for (const p of [path.join(runDir, 'work'), path.join(runDir, 'verify', 'c1'), path.join(runDir, 'corrections')]) { assert.equal(st(p).uid, ids.runnerUid, p); assert.equal(st(p).mode & 0o7777, 0o755, p); }
      assert.equal(st(path.join(runDir, 'verify')).mode & 0o7777, 0o755);
      for (const f of [path.join(runDir, 'work', 'pkg-c1.json'), path.join(runDir, 'verify', 'c1', 'ver-c1.json'), path.join(runDir, 'work', 'fake-call-research.json')]) {
        assert.equal(st(f).uid, ids.runnerUid, `${f}: the runner's copy, no longer the stage's`);
        assert.equal(st(f).mode & 0o7777, 0o644, f);
      }
      assert.ok(!fs.existsSync(path.join(runDir, 'work', 'planted.json')));
      // The process that escaped the research stage's process group was stopped before its folder was taken back.
      const escaped = Number(fs.readFileSync(path.join(runDir, 'work', 'escaped.pid'), 'utf8'));
      assert.ok(escaped > 0 && !alive(escaped), `the escaped stage process ${escaped} has ended`);
      assert.match(log, /process\(es\) of the AI stage user were still running after the AI stage research; they were stopped/);
      assert.ok(!fs.existsSync(path.join(desk, 'planted.txt')) && !fs.existsSync(path.join(desk, 'swapped.log')));
    }
    assert.equal(stageCalls.find((c) => c.command === 'verify').env.NM_WRITE_ROOT, path.join(desk, 'run', DATE, 'verify', 'c1'));
    const status = JSON.parse(fs.readFileSync(path.join(dataRoot, 'status', 'desk-main.json'), 'utf8'));
    assert.equal(status.result, 'ok');
    assert.equal(status.summary, '1 published, 0 not published');
    for (const v of [...Object.values(KEYS), CLAUDE_TOKEN]) assert.ok(!log.includes(v), 'no key or token in the run log');
  } finally {
    await new Promise((resolve) => server.close(resolve));
  }
});

// Review of 2026-12-12: without the KILL capability, root may not signal another user's process (EPERM), and a hung
// stage would keep running after its time limit. Here a child of each user that ignores SIGTERM, with a grandchild of
// its own, must really end at its time limit, and a stop by the run's abort signal must end it too.
const alive = (pid) => { try { process.kill(pid, 0); return true; } catch (e) { return e.code !== 'ESRCH'; } };
async function goneSoon(pid) {
  for (let i = 0; i < 60; i++) { if (!alive(pid)) return true; await new Promise((r) => setTimeout(r, 50)); }
  return false;
}
const STUBBORN = "const {spawn}=require('child_process');process.on('SIGTERM',()=>{});const g=spawn(process.execPath,['-e','process.on(\"SIGTERM\",()=>{});setTimeout(()=>{},60000)'],{stdio:'ignore'});console.log('grandchild '+g.pid+' uid '+(process.getuid?process.getuid():''));setTimeout(()=>{},60000)";

test('SR-E2E-2: a child that ignores the stop signal really ends at its time limit, as the separate users', async () => {
  const users = ids ? [['runner', ids.runnerUid], ['stage', ids.stageUid]] : [['this user', null]];
  for (const [who, uid] of users) {
    let child = null;
    const r = await runProcess(process.execPath, ['-e', STUBBORN], {
      env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot }, cwd: os.tmpdir(), uid, gid: ids?.gid, timeoutMs: 1000, killGraceMs: 500,
      track: (c) => { if (c) child = c; },
    });
    assert.equal(r.code, 124, `${who}: ${r.out}`);
    assert.ok(!r.stillRunning, `${who}: the runner was allowed to signal it`);
    if (uid !== null) assert.match(r.out, new RegExp(`uid ${uid}\\b`), `${who}: ran as its own user`);
    assert.ok(await goneSoon(child.pid), `${who}: the child has ended`);
    const g = Number(/grandchild (\d+)/.exec(r.out)?.[1]);
    if (process.platform !== 'win32') assert.ok(g && await goneSoon(g), `${who}: the grandchild has ended too`);
    else if (g && alive(g)) process.kill(g);
    const stop = new AbortController();
    setTimeout(() => stop.abort(), 300);
    let c2 = null;
    const r2 = await runProcess(process.execPath, ['-e', STUBBORN], {
      env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot }, cwd: os.tmpdir(), uid, gid: ids?.gid, signal: stop.signal, killGraceMs: 500,
      track: (c) => { if (c) c2 = c; },
    });
    assert.match(r2.out, /stopped by the runner: the run is ending/, who);
    assert.ok(!r2.stillRunning && await goneSoon(c2.pid), `${who}: stopped by the abort signal`);
    const g2 = Number(/grandchild (\d+)/.exec(r2.out)?.[1]);
    if (process.platform !== 'win32') assert.ok(g2 && await goneSoon(g2), `${who}: the abort also ended the grandchild`);
    else if (g2 && alive(g2)) process.kill(g2);
  }
});

// Review of 2026-12-12 (TOCTOU in seal), part (a) with the real users: every process of the stage user is stopped
// before a seal (kill(-1) as that user, then root's SIGKILL for each one still listed), and one that survives is
// reported, so the seal is refused. The survivor is a process with the stage user as its effective user but another
// real and saved user (python3 os.setresuid), which the stage user itself may not signal; root's own SIGKILL is
// switched off for that part (it stands in for a process root cannot stop). Linux as root with NM_E2E_UIDS only.
test('SR-E2E-3: the stage user\'s escaped processes are really stopped; one that cannot be stopped is reported', { skip: !ids && 'needs root on Linux with NM_E2E_UIDS' }, async () => {
  const env = { PATH: process.env.PATH };
  // An escaped stage process: own session, deaf to SIGTERM, started as the stage user.
  const esc = spawnSync(process.execPath, ['-e', "const {spawn}=require('child_process');const g=spawn(process.execPath,['-e','process.on(\"SIGTERM\",()=>{});setInterval(()=>{},1000)'],{detached:true,stdio:'ignore'});g.unref();console.log(g.pid)"],
    { uid: ids.stageUid, gid: ids.gid, encoding: 'utf8', env });
  const pid = Number(esc.stdout.trim());
  assert.ok(pid > 0 && alive(pid), esc.stderr);
  assert.ok(processesOfUser(ids.stageUid).includes(pid), 'listed as the stage user\'s');
  const r = await stopUserProcesses({ uid: ids.stageUid, gid: ids.gid, env, termGraceMs: 1000, killWaitMs: 2000 });
  assert.ok(r.found >= 1, JSON.stringify(r));
  assert.deepEqual(r.left, [], 'nothing of the stage user is left');
  assert.ok(await goneSoon(pid), 'the escaped process has ended');

  const py = spawnSync('python3', ['--version']);
  if (py.status !== 0) return; // no python3: the survivor part cannot be set up here
  const survivor = spawn('python3', ['-c', `import os,time\nos.setresgid(${ids.gid},${ids.gid},${ids.gid})\nos.setresuid(${ids.runnerUid},${ids.stageUid},${ids.runnerUid})\nprint('ready',flush=True)\ntime.sleep(60)`], { stdio: ['ignore', 'pipe', 'inherit'] });
  try {
    await new Promise((resolve) => survivor.stdout.once('data', resolve));
    assert.ok(processesOfUser(ids.stageUid).includes(survivor.pid), 'the survivor counts as the stage user\'s (effective user)');
    const kept = await stopUserProcesses({ uid: ids.stageUid, gid: ids.gid, env, kill: () => {}, termGraceMs: 300, killWaitMs: 300 });
    assert.deepEqual(kept.left, [survivor.pid], 'the stage user could not signal it: reported as still running, so the seal is refused');
    assert.ok(alive(survivor.pid));
    // With root's own SIGKILL (the container keeps the KILL capability) it is stopped as well.
    const ended = await stopUserProcesses({ uid: ids.stageUid, gid: ids.gid, env, termGraceMs: 300, killWaitMs: 2000 });
    assert.deepEqual(ended.left, []);
    assert.ok(await goneSoon(survivor.pid));
  } finally { try { survivor.kill('SIGKILL'); } catch { /* ended */ } }
});

// Verification of 2026-12-12: a stage-user process whose main thread has ended (pthread_exit) while another thread runs
// on shows in /proc as a zombie ('Zsl <defunct>'), and its live thread has no /proc/<pid> of its own. It was not listed,
// so nothing was stopped and the seal went ahead beside it. Now it is listed (more than one thread), and the SIGKILL
// that is sent as the stage user even when none is listed ends it too. Linux as root with NM_E2E_UIDS and python3 only.
const ZOMBIE_LEADER = "import ctypes,os,threading,time\ndef beat():\n    while True: time.sleep(0.2)\nthreading.Thread(target=beat).start()\nctypes.CDLL('libc.so.6').pthread_exit(None)";
const LAUNCH = `import subprocess,sys\np=subprocess.Popen([sys.executable,'-c',${JSON.stringify(ZOMBIE_LEADER)}],start_new_session=True,stdin=subprocess.DEVNULL,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)\nprint(p.pid)`;
const statusOf = (pid) => { try { return fs.readFileSync(`/proc/${pid}/status`, 'utf8'); } catch { return ''; } };
const runsThreads = (pid) => { const s = statusOf(pid); return /^Threads:\s+(\d+)/m.test(s) && Number(/^Threads:\s+(\d+)/m.exec(s)[1]) > 1; };
async function zombieLeader(env) {
  const r = spawnSync('python3', ['-c', LAUNCH], { uid: ids.stageUid, gid: ids.gid, encoding: 'utf8', env, cwd: '/' });
  const pid = Number(r.stdout.trim());
  assert.ok(pid > 0, r.stderr);
  for (let i = 0; i < 100 && !/^State:\s+Z/m.test(statusOf(pid)); i++) await new Promise((res) => setTimeout(res, 50));
  const s = statusOf(pid);
  assert.match(s, /^State:\s+Z/m, `the main thread ended: ${s.split('\n').slice(0, 3).join(' | ')}`);
  assert.ok(runsThreads(pid), 'another thread still runs');
  return pid;
}
async function threadsGone(pid) {
  for (let i = 0; i < 60; i++) { if (!runsThreads(pid) && !processesOfUser(ids.stageUid).includes(pid)) return true; await new Promise((r) => setTimeout(r, 50)); }
  return false;
}
test('SR-E2E-4: a stage-user process whose main thread ended while another runs on is listed and stopped', { skip: !ids && 'needs root on Linux with NM_E2E_UIDS' }, async () => {
  if (spawnSync('python3', ['--version']).status !== 0) return; // no python3: cannot be set up here
  const env = { PATH: process.env.PATH };
  const a = await zombieLeader(env);
  try {
    assert.ok(processesOfUser(ids.stageUid).includes(a), 'listed as the stage user\'s (it still runs)');
    const r = await stopUserProcesses({ uid: ids.stageUid, gid: ids.gid, env, termGraceMs: 1000, killWaitMs: 2000 });
    assert.ok(r.found >= 1, JSON.stringify(r));
    assert.deepEqual(r.left, []);
    assert.ok(await threadsGone(a), 'its last thread has ended');
  } finally { try { process.kill(a, 'SIGKILL'); } catch { /* ended */ } }
  // A list that cannot see it at all (as before the fix): the SIGKILL sent as the stage user still ends it.
  const b = await zombieLeader(env);
  try {
    const r = await stopUserProcesses({ uid: ids.stageUid, gid: ids.gid, env, list: () => [] });
    assert.deepEqual(r, { found: 0, left: [] });
    assert.ok(await threadsGone(b), 'ended by the kill(-1) as the stage user');
  } finally { try { process.kill(b, 'SIGKILL'); } catch { /* ended */ } }
});
