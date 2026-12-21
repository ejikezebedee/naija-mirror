// Tests for the weekly allowance (runner/linux/allowance.mjs, usage-scan.mjs, usage-reader.mjs, scheduler.mjs; owner's
// decision of 2026-12-21: spread the Claude plan over the week so the site never goes silent). The four-week runs are a
// SIMULATION (allowance-sim.mjs) with the desks' measured medians; the clock test starts the real scheduler process on
// made-up session records and a runner that refuses to start (no keys), so no Claude and no server anywhere.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import {
  DEFAULT_ALLOWANCE, MEASURED_COST, validateAllowance, weekOf, zonedTime, localDay, addDays, parseLimitMessage, activeLimit, weekUsage, deskRuns, lastTurn, typicalCost, planDay, decide,
} from '../runner/linux/allowance.mjs';
import { scan, readLine, unitsOf, folderName, CACHE_FILE } from '../runner/linux/usage-scan.mjs';
import { readUsage, noteLimit, limitsSeenFile, loadReading, loadPlans, savePlan, usageFile, planFile, USAGE_METER_ENV } from '../runner/linux/usage-reader.mjs';
import { DEFAULT_SCHEDULE, validateSchedule, due, canStartToday, expectedDesks, statusText, allowanceView, allowanceOn } from '../runner/linux/scheduler.mjs';
import { runDesk, runProcess, PAID_ENV, stageLockFile } from '../runner/linux/newsroom-run.mjs';
import { testCreditProblem, testPlanLimit } from '../runner/linux/stage-output.mjs';
import { simulate, realHistory, allDesks, lagos, TZ } from './allowance-sim.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const SCHEDULER = path.join(plugin, 'runner', 'linux', 'scheduler.mjs');
const tmp = (n) => fs.mkdtempSync(path.join(os.tmpdir(), `nm-${n}-`));
const cleanEnv = () => Object.fromEntries(Object.entries(process.env).filter(([k]) => !PAID_ENV.includes(k) && k !== 'CLAUDE_CODE_OAUTH_TOKEN'));
const DATED = "You've hit your weekly limit · resets Dec 21, 2am (Africa/Lagos)";
const UNDATED = "You've hit your weekly limit · resets 2am (Africa/Lagos)";
const SESSION = "You've hit your session limit · resets 3pm (Africa/Lagos)";
const RESET = lagos('2026-12-21T02:00');
const sec = (ms) => Math.floor(ms / 1000);

// ---- session records on disk ----

const line = (at, id, usage, extra = {}) => JSON.stringify({ type: 'assistant', timestamp: new Date(at).toISOString(), message: { id, model: 'claude-x', usage, ...extra } });
const limitLine = (at, text = DATED) => JSON.stringify({ type: 'assistant', timestamp: new Date(at).toISOString(), error: 'rate_limit', isApiErrorMessage: true,
  message: { id: `limit-${at}`, model: '<synthetic>', usage: { input_tokens: 0, output_tokens: 0 }, content: [{ type: 'text', text }] } });
function records(dataRoot, desk, name, lines, { end = '\n', mtime } = {}) {
  const dir = path.join(dataRoot, 'stage-home', '.claude', 'projects', folderName(path.join(dataRoot, 'desks', ...(desk === 'main' ? ['main'] : ['beats', desk]))), path.dirname(name));
  fs.mkdirSync(dir, { recursive: true });
  const file = path.join(dir, path.basename(name));
  fs.writeFileSync(file, lines.join('\n') + end);
  if (mtime) fs.utimesSync(file, mtime / 1000, mtime / 1000);
  return file;
}

test('WA-1: a session line counts input, cache writes, a tenth of cache reads and five times output; other lines count nothing', () => {
  assert.equal(unitsOf({ input_tokens: 100, cache_creation_input_tokens: 200, cache_read_input_tokens: 1000, output_tokens: 10 }), 450);
  assert.equal(unitsOf(null), 0);
  assert.equal(unitsOf({ input_tokens: 'x', output_tokens: -5 }), 0);
  const at = lagos('2026-12-14T07:00');
  assert.deepEqual(readLine(line(at, 'm1', { input_tokens: 7 })), { row: ['m1', sec(at), 7] });
  assert.equal(readLine(line(at, 'm1', { input_tokens: 7 }).slice(0, -20)), null, 'a half-written last line');
  assert.equal(readLine(JSON.stringify({ type: 'user', message: { content: `"assistant" "usage" ${DATED}` } })), null);
  assert.deepEqual(readLine(limitLine(at)), { limit: [sec(at), DATED] });
  // A story or web page that quotes the message is not the CLI saying it.
  assert.equal(readLine(line(at, 'm2', { output_tokens: 0 }, { content: [{ type: 'text', text: `"isApiErrorMessage" ${DATED}` }] })), null);
});

test('WA-2: the reading adds up each desk once per message, with sub-agents, over a half-written file; unchanged and old files are not read again', async () => {
  const dataRoot = tmp('wa');
  const t = lagos('2026-12-14T07:00');
  const since = sec(lagos('2026-12-10T00:00'));
  const u = { input_tokens: 1000 };
  records(dataRoot, 'main', 's1.jsonl', [line(t, 'a', u), line(t + 5000, 'a', u), line(t + 9000, 'a', { input_tokens: 1000, output_tokens: 100 }), line(t + 700000, 'b', u), limitLine(t + 800000), '{"type":"assistant","message":{"usa'], { end: '' });
  records(dataRoot, 'main', 's1/subagents/deep/agent-1.jsonl', [line(t, 'c', u)]);
  records(dataRoot, 'main', 's2.jsonl', [line(t, 'a', u)]); // a continued session repeats message a
  records(dataRoot, 'europe-mideast', 'e.jsonl', [line(t, 'd', u)]);
  const old = records(dataRoot, 'nigeria', 'old.jsonl', [line(t, 'z', u)], { mtime: lagos('2026-12-01T00:00') });
  const stageHome = path.join(dataRoot, 'stage-home');
  const first = await scan({ stageHome, dataRoot, since });
  assert.deepEqual(first.usage, { main: [[sec(t), 2500], [sec(t) + 600, 1000]], 'europe-mideast': [[sec(t), 1000]] });
  assert.deepEqual(first.limits, [{ desk: 'main', at: sec(t + 800000), text: DATED }]);
  assert.equal(first.read, 4, 'the file last changed before the period is not read');
  const again = await scan({ stageHome, dataRoot, since });
  assert.equal(again.read, 0, 'nothing changed: nothing is read again');
  assert.deepEqual(again.usage, first.usage);
  records(dataRoot, 'europe-mideast', 'e.jsonl', [line(t, 'd', u), line(t + 1000, 'e', u)]);
  const more = await scan({ stageHome, dataRoot, since });
  assert.equal(more.read, 1, 'only the changed file is read');
  assert.deepEqual(more.usage['europe-mideast'], [[sec(t), 2000]]);
  assert.ok(fs.existsSync(old));
  fs.writeFileSync(path.join(stageHome, CACHE_FILE), 'broken');
  assert.deepEqual((await scan({ stageHome, dataRoot, since })).usage, more.usage, 'a broken cache is only slower');
  // A cache that can be read but holds damaged entries (the AI stage user may write it) repairs itself.
  for (const damage of [(f) => { delete f.rows; }, (f) => { f.limits = 'x'; }, (f) => { f.rows[0][2] = -1; }, (f) => { f.rows = [null]; }]) {
    const c = JSON.parse(fs.readFileSync(path.join(stageHome, CACHE_FILE), 'utf8'));
    damage(c.files[Object.keys(c.files).find((k) => k.endsWith('s1.jsonl'))]);
    fs.writeFileSync(path.join(stageHome, CACHE_FILE), JSON.stringify(c));
    const repaired = await scan({ stageHome, dataRoot, since });
    assert.deepEqual([repaired.usage, repaired.limits, repaired.read], [more.usage, more.limits, 1], String(damage));
    assert.equal((await scan({ stageHome, dataRoot, since })).read, 0, 'and is whole again');
  }
  // A home without sessions is no usage; a missing home is an error (the timetable then works as before).
  const empty = tmp('wa'); fs.mkdirSync(path.join(empty, 'stage-home'));
  assert.deepEqual((await scan({ stageHome: path.join(empty, 'stage-home'), dataRoot: empty, since })).usage, {});
  await assert.rejects(scan({ stageHome: path.join(empty, 'none'), dataRoot: empty, since }));
  assert.equal(folderName('/var/lib/newsroom/desks/beats/europe-mideast'), '-var-lib-newsroom-desks-beats-europe-mideast');
});

test('WA-3: the reading runs as a separate process, is checked and is kept in the state folder; a failure is an error', async () => {
  const dataRoot = tmp('wa');
  const t = Date.now() - 3600000;
  records(dataRoot, 'asia', 's.jsonl', [line(t, 'a', { input_tokens: 5 })]);
  const r = await readUsage({ dataRoot, exec: runProcess, env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot ?? '' } });
  assert.equal(r.usage.asia[0][1], 5);
  assert.deepEqual(loadReading(dataRoot), r);
  const calls = [];
  const fake = (out, code = 0) => async (cmd, args, opts) => { calls.push(opts); return { code, out }; };
  await assert.rejects(readUsage({ dataRoot, exec: fake('usage could not be read: EACCES', 1), ids: { runnerUid: 1, stageUid: 10002, gid: 10000 } }), /EACCES/);
  assert.equal(calls[0].uid, 10002, 'as the AI stage user, the only one who may open its home');
  await assert.rejects(readUsage({ dataRoot, exec: fake('{"v":1,"since":1,"usage":{"main":[["x",1]]},"limits":[]}') }));
  assert.deepEqual(loadReading(dataRoot), r, 'a failed reading leaves the last good one');
});

test('WA-3b: a limit message in the session records counts only inside an AI step that the runner itself saw end on a limit', async () => {
  const dataRoot = tmp('wa');
  const t = Date.now() - 3600000;
  records(dataRoot, 'main', 's.jsonl', [line(t - 7200000, 'a', { input_tokens: 5 }), limitLine(t, "You've hit your weekly limit")]);
  const limits = async () => (await readUsage({ dataRoot, exec: runProcess, env: { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot ?? '' } })).limits.length;
  assert.equal(await limits(), 0, 'made up by an AI step, or not seen by the runner: ignored');
  noteLimit(dataRoot, t - 86400000, t - 80000000);
  assert.equal(await limits(), 0, 'another step\'s limit does not vouch for it');
  noteLimit(dataRoot, t - 600000, t + 1000);
  assert.equal(await limits(), 1);
  fs.writeFileSync(limitsSeenFile(dataRoot), '{damaged');
  assert.equal(await limits(), 0);
});

// ---- settings ----

test('WA-4: no block means on with 95 million units; a wrong setting is named and its default used; the timetable goes on', () => {
  assert.deepEqual(validateAllowance(undefined), { config: { enabled: true, units: 95_000_000, always: ['nigeria'], week_start: 'monday 02:00' }, errors: [] });
  assert.deepEqual(validateAllowance({ enabled: false, units: 60e6, always: ['main', 'nigeria', 'main'], week_start: 'Sunday 9:30', note: 'x' }).config,
    { enabled: false, units: 60e6, always: ['main', 'nigeria'], week_start: 'Sunday 9:30' });
  const bad = validateAllowance({ enabled: 'no', units: 'lots', always: ['sport'], week_start: 'moonday 2am', unit: 5 });
  assert.deepEqual(bad.config, validateAllowance(undefined).config);
  assert.equal(bad.errors.length, 5);
  for (const k of ['enabled', 'units', 'always', 'week_start', 'unit']) assert.ok(bad.errors.some((e) => e.startsWith(`weekly_allowance.${k} `)), k);
  for (const raw of [null, 5, [], 'on']) { const r = validateAllowance(raw); assert.equal(r.errors.length, 1); assert.equal(r.config.enabled, true); }
  const s = validateSchedule({ ...DEFAULT_SCHEDULE, weekly_allowance: { units: -1 } });
  assert.deepEqual(s.errors, [], 'the timetable itself is fine');
  assert.match(s.allowanceErrors[0], /^weekly_allowance\.units must be/);
  assert.equal(s.schedule.weekly_allowance.units, DEFAULT_ALLOWANCE.units);
  const example = JSON.parse(fs.readFileSync(path.join(repo, 'deploy', 'newsroom-runner', 'schedule.example.json'), 'utf8'));
  assert.deepEqual(validateSchedule(example).allowanceErrors, []);
  assert.deepEqual(validateSchedule(example).schedule.weekly_allowance, validateAllowance(undefined).config);
});

// ---- the week and the limit message ----

test('WA-5: the subscription week runs from Monday 02:00 to Monday 02:00 in Lagos', () => {
  const w = weekOf(lagos('2026-12-24T12:00'));
  assert.equal(w.start, Date.parse('2026-12-21T01:00:00Z'));
  assert.equal(w.end, Date.parse('2026-12-28T01:00:00Z'));
  assert.equal(weekOf(lagos('2026-12-21T01:59')).first, '2026-12-14');
  assert.equal(weekOf(lagos('2026-12-21T02:00')).first, '2026-12-21');
  // Other settings and a time zone with summer time.
  assert.equal(weekOf(Date.parse('2026-03-29T12:00:00Z'), { weekStart: 'sunday 09:30', timeZone: 'Europe/London' }).start, Date.parse('2026-03-29T08:30:00Z'));
  assert.equal(zonedTime('2026-12-21', 120, TZ), RESET);
});

test('WA-6: both forms of the weekly-limit message give the reset; other limits do not count', () => {
  const thu = lagos('2026-12-18T07:58');
  assert.equal(parseLimitMessage(DATED, thu).reset, RESET);
  assert.equal(parseLimitMessage(UNDATED, lagos('2026-12-20T14:00')).reset, RESET);
  assert.equal(parseLimitMessage(UNDATED, lagos('2026-12-21T01:59')).reset, RESET);
  assert.equal(parseLimitMessage(UNDATED, lagos('2026-12-21T02:01')).reset, RESET, 'written just after the reset: that reset, not the next day');
  assert.equal(parseLimitMessage("You've hit your weekly limit · resets Jan 4, 2:30pm (Africa/Lagos)", lagos('2026-12-31T10:00')).reset, lagos('2027-01-04T14:30'));
  assert.equal(parseLimitMessage("You've hit your weekly limit · resets 1am (UTC)", lagos('2026-12-20T14:00')).reset, RESET);
  assert.equal(parseLimitMessage("You've hit your session limit · resets 3pm (Africa/Lagos)", thu), null);
  assert.equal(parseLimitMessage(undefined, thu), null);
  for (const t of ["You've hit your weekly limit", "You've hit your weekly limit · resets Foo 21, 2am", "You've hit your weekly limit · resets 25am", "You've hit your weekly limit · resets Mar 3, 2am"]) assert.equal(parseLimitMessage(t, thu).reset, null, t);
  // Unreadable time: until the next week start.
  assert.equal(activeLimit({ limits: [{ at: sec(thu), text: "You've hit your weekly limit" }] }, thu + 1000).reset, RESET);
  const l = [{ at: sec(thu), text: DATED }];
  assert.equal(activeLimit({ limits: l }, RESET - 1000).reset, RESET);
  assert.equal(activeLimit({ limits: l }, RESET), null, 'over by itself at the reset');
  assert.equal(activeLimit({ limits: [] }, thu), null);
  // Real work after the message: the limit was lifted early. Answers under way at that moment, or a few tokens, are not it.
  const with_ = (...rows) => activeLimit({ limits: l, usage: { main: [[sec(thu) - 3600, 5e6]], nigeria: rows } }, thu + 86400000);
  assert.equal(with_([sec(thu) + 600, 2e6]).reset, RESET);
  assert.equal(with_([sec(thu) + 7200, 20_000]).reset, RESET);
  assert.equal(with_([sec(thu) + 7200, 60_000], [sec(thu) + 7500, 60_000]), null);
  // Reached again after that work: it holds again.
  assert.equal(activeLimit({ limits: [...l, { at: sec(thu) + 9000, text: DATED }], usage: { nigeria: [[sec(thu) + 7200, 1e6]] } }, thu + 86400000).at, thu + 9000000);
});

// ---- runs and costs ----

test('WA-7: a run is what followed its start, also after midnight; runs that ended on the limit or used nothing do not count', () => {
  const at = (s) => sec(lagos(s));
  const claims = ['2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'].map((date) => ({ date, at: lagos(`${date}T13:00`) }));
  const reading = {
    usage: { americas: [[at('2026-12-15T13:00'), 5e6], [at('2026-12-16T13:00'), 3e6], [at('2026-12-17T00:30'), 3e6], [at('2026-12-17T13:30'), 4e6], [at('2026-12-18T13:30'), 2e6]] },
    limits: [{ desk: 'americas', at: at('2026-12-18T14:00'), text: DATED }, { desk: 'americas', at: at('2026-12-19T13:01'), text: DATED }, { desk: 'main', at: at('2026-12-17T14:00'), text: DATED }],
  };
  const runs = deskRuns('americas', reading, claims, TZ);
  assert.deepEqual(runs.map((r) => [r.date, r.units, r.real]), [['2026-12-15', 5e6, true], ['2026-12-16', 6e6, true], ['2026-12-17', 4e6, true], ['2026-12-18', 2e6, false], ['2026-12-19', 0, false]]);
  assert.equal(typicalCost('americas', runs), 5e6, 'the median of three real runs');
  assert.equal(typicalCost('americas', []), MEASURED_COST.americas);
  assert.equal(typicalCost('americas', [{ real: true, units: 50e6 }, { real: true, units: 5.7e6 }]), 5.7e6, 'one odd run does not set it');
  // A limit that passed while the run went on (the work continued) is not its end.
  reading.usage.americas.push([at('2026-12-18T15:00'), 3e6]);
  assert.equal(deskRuns('americas', reading, claims, TZ)[3].real, true);
  assert.deepEqual(runs.map((r) => r.limited), [null, null, null, 'weekly', 'weekly']);
  assert.equal(deskRuns('asia', { usage: {}, limits: [{ desk: 'asia', at: at('2026-12-19T13:01'), text: SESSION }] }, claims, TZ).at(-1).limited, 'other');
  const w = weekUsage({ usage: { main: [[sec(RESET) - 300, 9], [sec(RESET), 1]], other: [[at('2026-12-22T00:00'), 2]] }, limits: [] }, weekOf(RESET), TZ);
  assert.deepEqual([w.total, w.byDay, w.byDesk.main], [3, { '2026-12-21': 1, '2026-12-22': 2 }, { '2026-12-21': 1 }]);
});

test('WA-7b: a run that spent half its usual cost is a turn also when a limit ended it; two runs in a row that did less are one; the weekly limit takes no turn', () => {
  const r = (n, units, o = {}) => ({ n, units, real: false, limited: null, ...o });
  const turn = (...runs) => lastTurn(runs, 10e6)?.n ?? null;
  assert.equal(turn(), null);
  assert.equal(turn(r(1, 9e6, { real: true }), r(2, 0)), 1, 'failed once: keeps its place for one more try');
  assert.equal(turn(r(1, 9e6, { real: true }), r(2, 0), r(3, 0)), 3, 'failed twice: behind the others');
  assert.equal(turn(r(1, 9e6, { real: true }), r(2, 0), r(3, 0), r(4, 0)), 3, 'and one more try when its turn comes');
  assert.equal(turn(r(1, 9e6, { real: true }), r(2, 5e6, { limited: 'other' })), 2);
  assert.equal(turn(r(1, 9e6, { real: true }), r(2, 4e6, { limited: 'other' })), 1);
  assert.equal(turn(r(1, 9e6, { real: true }), r(2, 0, { limited: 'weekly' }), r(3, 0, { limited: 'weekly' }), r(4, 0, { limited: 'weekly' })), 1);
});

// ---- the plan ----

const names = allDesks.desks.map((d) => d.desk);
const week = weekOf(lagos('2026-12-22T12:00'));
const planWith = (o = {}) => planDay({ date: '2026-12-22', week, units: 95e6, always: ['nigeria'], enabled: names, candidates: names, usedBefore: 13.5e6, costs: { ...MEASURED_COST }, lastRun: {}, ...o });
const ran = (map) => Object.fromEntries(Object.entries(map).map(([d, date]) => [d, { at: lagos(`${date}T12:00`), date }]));

test('WA-8: nigeria first and kept aside for every later day; then the longest waiting; the first in line may borrow', () => {
  const lastRun = ran({ main: '2026-12-19', americas: '2026-12-20', igbo: '2026-12-21', science: '2026-12-21', africa: '2026-12-21', 'europe-mideast': '2026-12-21', oceania: '2026-12-21', asia: '2026-12-21', accountability: '2026-12-21' });
  const p = planWith({ lastRun });
  assert.equal(p.keep, 5 * MEASURED_COST.nigeria);
  assert.equal(Math.round(p.share), Math.round(81.5e6 / 6));
  assert.deepEqual(p.planned, ['nigeria', 'main'], 'main (12.8M) passes the share of 13.6M with nigeria, and borrows because it is first in line');
  // Not first in line: main does not borrow, and desks that ran yesterday do not overtake it.
  const second = planWith({ lastRun: { ...lastRun, ...ran({ americas: '2026-12-18' }) } });
  assert.deepEqual(second.planned, ['nigeria', 'americas']);
  // A rested desk may take what is left of the share.
  assert.deepEqual(planWith({ lastRun: { ...lastRun, ...ran({ americas: '2026-12-18', asia: '2026-12-20' }) } }).planned, ['nigeria', 'americas', 'asia']);
  // Never beyond the week less what is kept aside.
  const late = planWith({ lastRun, usedBefore: 95e6 - 6 * 2.9e6 - 6e6 });
  assert.deepEqual(late.planned, ['nigeria', 'americas']);
  assert.deepEqual(planWith({ lastRun, usedBefore: 95e6 - 5e6 }).planned, ['nigeria'], 'only the always-desk while little is left');
  assert.deepEqual(planWith({ lastRun, usedBefore: 95e6 }).planned, ['nigeria'], 'nothing left by our own estimate: the always-desk still runs');
  assert.deepEqual(planWith({ lastRun, usedBefore: 140e6 }).planned, ['nigeria']);
  assert.deepEqual(planWith({ units: 400e6 }).held, [], 'plenty for everybody: every desk every day');
  assert.equal(planWith({ units: 400e6, maxDesks: 7 }).planned.length, 7, 'max_starts_per_day still holds');
  assert.equal(planWith({ always: [] }).keep, 5 * MEASURED_COST.science, 'without always-desks the cheapest is kept aside for each later day');
  // A desk that already ran today keeps its place; one that failed at once took nobody's turn.
  assert.deepEqual(planWith({ lastRun, candidates: names.filter((d) => d !== 'asia'), started: new Map([['asia', 4.3e6]]) }).planned, ['asia', 'nigeria', 'americas'], 'the turn to borrow is taken: main waits, americas fits');
  assert.deepEqual(planWith({ lastRun, candidates: names.filter((d) => d !== 'asia'), started: new Map([['asia', 0]]) }).planned, ['asia', 'nigeria', 'main']);
});

const readingOf = (history, now, limits = []) => {
  const usage = {}; const claims = {};
  for (const h of history) { const at = lagos(h.at); (claims[h.desk] ??= []).push({ date: h.at.slice(0, 10), at }); (usage[h.desk] ??= []).push([sec(at) + 600, h.units]); }
  return { reading: { at: now, since: sec(now) - 21 * 86400, usage, limits }, claims };
};
const look = (now, { reading, claims }, o = {}) => {
  const claimed = new Set(Object.entries(claims).filter(([, l]) => l.some((c) => c.date === localDay(now, TZ))).map(([d]) => d));
  return decide({ now, config: validateAllowance(o.allowance).config, timeZone: TZ, desks: allDesks.desks, reading, claims, running: new Set(), canStart: canStartToday({ schedule: allDesks, now: new Date(now), claimed }), maxDesks: 10, ...o });
};

test('WA-9: the plan stays the same all day and over a restart; a planned desk is dropped only when the week is really used up', () => {
  const h = realHistory();
  const morning = look(lagos('2026-12-22T00:01'), readingOf(h, lagos('2026-12-22T00:01')));
  assert.ok(morning.isNew);
  assert.deepEqual(morning.plan.planned, ['nigeria', 'americas', 'accountability']);
  // Nigeria used twice its usual: nothing changes. The plan went through the file, as after a restart.
  const dir = tmp('wa'); savePlan(dir, {}, morning.plan);
  const plan = loadPlans(dir)['2026-12-22'];
  const noon = lagos('2026-12-22T12:55');
  const later = look(noon, readingOf([...h, { desk: 'nigeria', at: '2026-12-22T07:30', units: 6e6 }], noon), { plan });
  assert.equal(later.isNew, false);
  assert.deepEqual([...later.allowed].sort(), ['accountability', 'americas']);
  assert.deepEqual(later.plan, { ...plan, blocked: {} });
  // The week is gone (the runs used far more than thought): the turn-takers are held, nigeria is not until nothing is left.
  const broke = look(noon, readingOf([...h, { desk: 'science', at: '2026-12-22T11:01', units: 50e6 }], noon), { plan });
  assert.deepEqual([...broke.allowed], ['nigeria']);
  assert.deepEqual(broke.plan.blocked, { americas: 'allowance', accountability: 'allowance' });
  const nothing = look(noon, readingOf([...h, { desk: 'science', at: '2026-12-22T11:01', units: 70e6 }], noon), { plan });
  assert.deepEqual([...nothing.allowed], ['nigeria'], 'our estimate never silences the site; only Claude\'s own limit does');
  assert.deepEqual(nothing.plan.blocked, { americas: 'allowance', accountability: 'allowance' });
  // Changed settings make a new plan the same day; so does the next day.
  assert.equal(look(noon, readingOf(h, noon), { plan, allowance: { units: 60e6 } }).isNew, true);
  assert.equal(look(noon + 86400000, readingOf(h, noon + 86400000), { plan }).isNew, true);
});

test('WA-10: the hours before the reset on Monday belong to the old week; the new week starts with its full allowance', () => {
  const h = [{ desk: 'main', at: '2026-12-20T07:00', units: 94.9e6 }];
  const before = look(lagos('2026-12-21T01:00'), readingOf(h, lagos('2026-12-21T01:00')));
  assert.equal(before.plan.key, '2026-12-21~');
  assert.deepEqual([before.plan.planned, before.plan.held], [[], []], 'no desk is due before 02:00');
  const after = look(RESET, readingOf(h, RESET), { plan: before.plan });
  assert.equal(after.plan.key, '2026-12-21');
  assert.equal(after.used, 0);
  assert.ok(after.plan.planned.includes('nigeria') && after.plan.planned.length > 1);
});

test('WA-11: at the weekly limit only the day\'s probe (nigeria) starts until the reset, then the desks start again by themselves; an old message does nothing', () => {
  const thu = lagos('2026-12-18T07:58');
  const limits = [{ desk: 'main', at: sec(thu), text: DATED }];
  const h = [{ desk: 'main', at: '2026-12-18T07:00', units: 3e6 }];
  const now = thu + 60000;
  const d = look(now, readingOf(h, now, limits));
  assert.equal(d.limit.reset, RESET);
  assert.deepEqual([...d.allowed], ['nigeria']);
  assert.equal(d.probe, 'nigeria');
  assert.ok(Object.values(d.plan.blocked).every((w) => w === 'limit'));
  assert.deepEqual(d.plan.planned.filter((x) => !d.plan.blocked[x]), ['main', 'nigeria'], 'main had started already; nobody else may');
  // Already tried today: nothing more. Two always-desks: one tries. No always-desk: the first in line does.
  const tried = readingOf([...h, { desk: 'nigeria', at: '2026-12-18T07:30', units: 0 }], now, limits);
  assert.equal(look(now, tried).allowed.size, 0);
  assert.deepEqual([...look(now, readingOf(h, now, limits), { allowance: { always: ['nigeria', 'asia'] } }).allowed], ['nigeria']);
  // The next day Nigeria is broken and never reaches Claude: one other desk tries. Main tested it today already, or
  // Nigeria was stopped by the limit itself: nobody else does.
  assert.equal(look(now, tried, { settled: new Set(['nigeria']) }).allowed.size, 0);
  const day2 = lagos('2026-12-19T07:45');
  const day2h = [...h, { desk: 'nigeria', at: '2026-12-19T07:30', units: 0 }];
  const broken = look(day2, readingOf(day2h, day2, limits), { settled: new Set(['nigeria']) });
  assert.ok(broken.probe && broken.probe !== 'nigeria', String(broken.probe));
  assert.deepEqual([...broken.allowed], [broken.probe]);
  const refused = readingOf(day2h, day2, [...limits, { desk: 'nigeria', at: sec(day2) - 890, text: DATED }]);
  assert.equal(look(day2, refused, { settled: new Set(['nigeria']) }).allowed.size, 0);
  const next = lagos('2026-12-19T07:00');
  assert.equal(look(next, readingOf(h, next, limits), { allowance: { always: [] } }).allowed.size, 1);
  // The probe could work: the limit is over, whatever the message said, and every planned desk may start.
  const later = thu + 3 * 3600000;
  const lifted = look(later, readingOf([...h, { desk: 'nigeria', at: '2026-12-18T08:30', units: 1e6 }], later, limits));
  assert.equal(lifted.limit, null);
  assert.ok(lifted.allowed.size > 0 && Object.keys(lifted.plan.blocked).length === 0);
  const sunday = lagos('2026-12-20T14:00');
  assert.deepEqual([...look(sunday, readingOf(h, sunday, limits)).allowed], ['africa'], 'also with only the old, dated message; nigeria\'s time has passed, so the first planned desk tries');
  const monday = lagos('2026-12-21T07:30');
  const back = look(monday, readingOf(h, monday, limits));
  assert.equal(back.limit, null);
  assert.ok(back.allowed.has('nigeria') && back.allowed.has('main'), 'main ended on the limit, so it still waits for its turn');
});

test('WA-12: without a usable reading nothing is held back; a running desk is never touched; switched off is exactly the old timetable', () => {
  const now = lagos('2026-12-22T07:31');
  assert.equal(look(now, { reading: null, claims: {} }).open, true);
  assert.equal(look(now, { reading: { at: now - 25 * 3600000, since: 0, usage: {}, limits: [] }, claims: {} }).open, true);
  // decide only ever answers which desks may START.
  const r = look(now, readingOf(realHistory(), now), { running: new Set(['main']) });
  assert.ok(!('stop' in r) && r.plan.held.includes('main') === !r.plan.planned.includes('main'));
  const cfg = { configDir: tmp('wa') };
  const off = validateSchedule({ ...DEFAULT_SCHEDULE, weekly_allowance: { enabled: false } }).schedule;
  assert.equal(allowanceOn(cfg, off), false);
  assert.equal(allowanceOn(cfg, allDesks), true);
  fs.writeFileSync(path.join(cfg.configDir, 'providers.json'), JSON.stringify({ provider: 'openai-compatible', openai_compatible: { base_url: 'http://127.0.0.1:1/v1', model: 'm' } }));
  assert.equal(allowanceOn(cfg, allDesks), false, 'another AI provider does not use the owner\'s Claude plan');
  const at = { schedule: allDesks, now: new Date(now), claimed: new Set(), running: new Set(), startsToday: 0 };
  assert.deepEqual(due({ ...at, allowed: null }), due(at));
  assert.deepEqual(due(at), ['main', 'nigeria']);
  assert.deepEqual(due({ ...at, allowed: new Set(['nigeria', 'igbo']) }), ['nigeria', 'igbo']);
});

test('WA-12b: a planned desk that ended without doing anything: the plan is made again once, planned desks stay and others get its share', () => {
  const at0 = lagos('2026-12-23T00:01');
  const h = [...realHistory(), ...['nigeria:07:30', 'americas:13:00', 'accountability:13:01'].map((x) => { const [desk, ...t] = x.split(':'); return { desk, at: `2026-12-22T${t.join(':')}`, units: MEASURED_COST[desk] }; })];
  const { plan } = look(at0, readingOf(h, at0));
  assert.deepEqual(plan.planned, ['nigeria', 'main']);
  const now = lagos('2026-12-23T07:20');
  const broken = readingOf([...h, { desk: 'main', at: '2026-12-23T07:00', units: 0 }], now);
  assert.deepEqual(look(now, broken, { plan }).remade, [], 'not before the reading that follows the end of the run');
  assert.deepEqual(look(now, broken, { plan, running: new Set(['main']), settled: new Set(['main']) }).remade, []);
  const again = look(now, broken, { plan, settled: new Set(['main']) });
  assert.deepEqual([again.isNew, again.remade], [false, ['main']]);
  assert.ok(again.allowed.has('nigeria') && again.allowed.size >= 3, [...again.allowed].join());
  assert.ok(again.plan.planned.reduce((a, d) => a + (d === 'main' ? 0 : MEASURED_COST[d]), 0) <= again.plan.share * 1.1 + 1);
  const next = look(now, broken, { plan: again.plan, settled: new Set(['main']) });
  assert.deepEqual([next.remade, next.plan.planned], [[], again.plan.planned], 'once');
  // Stopped by a limit: the others would meet it too, so nothing changes.
  broken.reading.limits = [{ desk: 'main', at: sec(now) - 600, text: SESSION }];
  assert.deepEqual(look(now, broken, { plan, settled: new Set(['main']) }).remade, []);
});

// ---- four simulated weeks ----

const LIMIT = DEFAULT_ALLOWANCE.units;
const weekDays = (first) => [0, 1, 2, 3, 4, 5, 6].map((i) => addDays(first, i));
function checkWeeks(sim, fullWeeks, { slack }) {
  for (const [day, desks] of Object.entries(sim.perDay)) {
    assert.ok(desks.length > 0, `${day}: no silent day`);
    assert.ok(desks.includes('nigeria'), `${day}: nigeria`);
    assert.deepEqual(new Set(desks), new Set(sim.planned[day].planned), `${day}: everything planned ran and nothing else`);
  }
  for (const first of fullWeeks) {
    const ranThen = weekDays(first).flatMap((d) => sim.perDay[d]);
    for (const d of names) assert.ok(ranThen.includes(d), `week of ${first}: ${d}`);
  }
  for (const [first, units] of Object.entries(sim.weeks)) assert.ok(units <= LIMIT + slack, `week of ${first}: ${units}`);
}
const mainRuns = (sim, weeks) => weeks.map((w) => weekDays(w).filter((d) => sim.perDay[d].includes('main')).length);

test('WA-13: SIMULATION, four weeks from a fresh Monday: no silent day, nigeria daily, every desk every week, within the allowance', () => {
  const weeks = ['2026-12-28', '2027-01-04', '2027-01-11', '2027-01-18'];
  const sim = simulate({ start: '2026-12-28T00:00', days: 28, restart: true });
  checkWeeks(sim, weeks, { slack: 0 });
  assert.deepEqual(mainRuns(sim, weeks), [2, 2, 1, 2]);
});

test('WA-14: SIMULATION, from the real situation of Tuesday 22 December (32.3M used on Monday), to 24 January', () => {
  const weeks = ['2026-12-28', '2027-01-04', '2027-01-11', '2027-01-18'];
  const sim = simulate({ start: '2026-12-22T00:00', days: 34, history: realHistory() });
  checkWeeks(sim, weeks, { slack: 0 });
  assert.deepEqual(sim.perDay['2026-12-22'].slice().sort(), ['accountability', 'americas', 'nigeria'], 'the two desks that waited since the 17th come first');
  assert.ok(sim.perDay['2026-12-23'].includes('main'));
  assert.ok(mainRuns(sim, weeks).every((n) => n >= 1));
});

test('WA-15: SIMULATION with runs that cost 30% more or less than usual: the same promises, at most one run\'s error over', () => {
  for (const seed of [1, 2, 3]) {
    let x = seed * 7919;
    const random = () => { x = (x * 48271) % 2147483647; return x / 2147483647; };
    const sim = simulate({ start: '2026-12-22T00:00', days: 27, history: realHistory(), cost: (d) => MEASURED_COST[d] * (0.7 + 0.6 * random()) });
    for (const [day, desks] of Object.entries(sim.perDay)) assert.ok(desks.includes('nigeria'), `seed ${seed}, ${day}`);
    for (const first of ['2026-12-28', '2027-01-04', '2027-01-11']) for (const d of names) assert.ok(weekDays(first).some((day) => sim.perDay[day].includes(d)), `seed ${seed}, week of ${first}: ${d}`);
    for (const [first, units] of Object.entries(sim.weeks)) assert.ok(units <= LIMIT + 0.3 * MEASURED_COST.main, `seed ${seed}, week of ${first}: ${(units / 1e6).toFixed(1)}M`);
  }
});

const gaps = (sim, desk, first) => { let last = first; let worst = 0; for (const [day, desks] of Object.entries(sim.perDay)) if (desks.includes(desk)) { worst = Math.max(worst, Math.round((Date.parse(day) - Date.parse(last)) / 86400000)); last = day; } return worst; };

test('WA-15b: SIMULATION with runs that cost far more than thought: no silent day while Claude itself reports no limit', () => {
  const costs = [() => 1.6, () => 2, () => 2.5];
  for (let seed = 1; seed <= 6; seed++) { let x = seed * 7919; costs.push(() => { x = (x * 48271) % 2147483647; return 0.6 + 1.4 * (x / 2147483647); }); }
  for (const [i, factor] of costs.entries()) {
    const sim = simulate({ start: '2026-12-22T00:00', days: 20, history: realHistory(), cost: (d) => MEASURED_COST[d] * factor() });
    for (const [day, desks] of Object.entries(sim.perDay)) assert.ok(desks.includes('nigeria'), `series ${i}, ${day}`);
  }
});

test('WA-15c: SIMULATION, the main desk always ends on a session limit, or always fails at once: the other desks still get their turns', () => {
  const others = names.filter((d) => d !== 'main');
  const run = (o) => simulate({ start: '2026-12-28T00:00', days: 21, ...o });
  const cut = (share) => run({ cost: (d) => MEASURED_COST[d] * (d === 'main' ? share : 1), cutBy: (d) => (d === 'main' ? SESSION : null) });
  for (const [name, sim] of [['whole cost', cut(1)], ['a third of its cost', cut(1 / 3)], ['fails at once', run({ cost: (d) => (d === 'main' ? 0 : MEASURED_COST[d]) })]]) {
    for (const d of others) assert.ok(gaps(sim, d, '2026-12-28') <= 6, `${name}: ${d} waits ${gaps(sim, d, '2026-12-28')} days`);
    for (const [day, desks] of Object.entries(sim.perDay)) assert.ok(desks.filter((d) => d !== 'main').length >= (name === 'fails at once' ? 2 : 1), `${name}, ${day}: ${desks}`);
  }
});

test('WA-16: SIMULATION, the owner uses the plan up on Thursday: until the reset only nigeria tries once a day, and Monday goes on by itself; lifted early, the desks go on that day', () => {
  const at = lagos('2026-12-31T12:00');
  const text = "You've hit your weekly limit · resets Jan 4, 2am (Africa/Lagos)";
  const play = (end) => {
    const holds = (now) => now >= at && now < end;
    return simulate({ start: '2026-12-28T00:00', days: 9, limits: (now) => (now >= at ? [{ desk: 'main', at: sec(at), text }] : []), cost: (d, now) => (holds(now) ? 0 : MEASURED_COST[d]), cutBy: (d, now) => (holds(now) ? text : null) });
  };
  const sim = play(lagos('2027-01-04T02:00'));
  assert.ok(sim.perDay['2026-12-30'].length > 0);
  for (const d of ['2027-01-01', '2027-01-02', '2027-01-03']) assert.deepEqual(sim.perDay[d], ['nigeria'], 'the try; the health watch mails about its failure');
  assert.ok(sim.perDay['2027-01-04'].includes('nigeria') && sim.perDay['2027-01-04'].length > 1);
  const early = play(lagos('2027-01-01T20:00'));
  assert.deepEqual(early.perDay['2027-01-01'], ['nigeria']);
  assert.ok(early.perDay['2027-01-02'].includes('nigeria') && early.perDay['2027-01-02'].length > 1, 'nigeria could work, so the others start too');
});

// ---- the health watch, status and the owner commands ----

test('WA-17: a held desk is no missing run for the health watch; a planned one that never started still is', () => {
  const now = new Date(lagos('2026-12-23T20:00'));
  const plan = (key, planned, blocked = {}) => ({ key, planned, held: [], blocked, costs: {} });
  const plans = { '2026-12-22': plan('2026-12-22', ['nigeria', 'main']), '2026-12-23': plan('2026-12-23', ['nigeria', 'asia', 'africa'], { africa: 'limit' }) };
  assert.deepEqual(expectedDesks({ schedule: allDesks, now, plans }).map((d) => d.desk), ['nigeria', 'asia']);
  assert.deepEqual(expectedDesks({ schedule: allDesks, now: new Date(lagos('2026-12-23T07:00')), plans }).map((d) => d.desk), ['nigeria'], 'main ran at 07:00 yesterday: its day is over; today\'s desks are not late yet');
  assert.equal(expectedDesks({ schedule: allDesks, now, plans: {} }).length, 10, 'no plan for the day: every desk, as before');
});

const cfgWith = (weekly_allowance, all = true) => {
  const root = tmp('wa');
  const cfg = { dataRoot: path.join(root, 'data'), configDir: path.join(root, 'config'), statusDir: path.join(root, 'status'), secretsDir: path.join(root, 'secrets') };
  for (const d of [path.join(cfg.dataRoot, 'state'), path.join(cfg.dataRoot, 'stage-home'), cfg.configDir, cfg.statusDir, cfg.secretsDir]) fs.mkdirSync(d, { recursive: true });
  const minute = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date());
  fs.writeFileSync(path.join(cfg.configDir, 'schedule.json'), JSON.stringify({ ...DEFAULT_SCHEDULE, max_starts_per_day: 10, desks: DEFAULT_SCHEDULE.desks.map((d) => ({ ...d, at: all ? minute : d.at, enabled: true })), ...(weekly_allowance ? { weekly_allowance } : {}) }));
  return { cfg, env: { ...cleanEnv(), NM_DATA_ROOT: cfg.dataRoot, NM_CONFIG_DIR: cfg.configDir, NM_STATUS_DIR: cfg.statusDir, NM_SECRETS_DIR: cfg.secretsDir } };
};

test('WA-18: status shows the week, today, the plan, held desks and the reset; run gives a note, also at the limit; a wrong time zone is named', () => {
  const { cfg, env } = cfgWith();
  const ctl = (...a) => spawnSync(process.execPath, [SCHEDULER, ...a], { env, encoding: 'utf8' });
  assert.match(statusText(cfg), /Weekly allowance: ON, but the plan's usage has not been read: the timetable works as if there were no allowance/);
  const now = Date.now();
  const w = weekOf(now); const day = localDay(now, TZ);
  fs.writeFileSync(usageFile(cfg.dataRoot), JSON.stringify({ at: now, since: 1, usage: { main: [[sec(now), 32.3e6]] }, limits: [] }));
  const key = day === w.next ? `${day}~` : day;
  savePlan(cfg.dataRoot, {}, { key, planned: ['nigeria', 'asia'], held: ['main', 'igbo'], blocked: { asia: 'allowance' }, costs: {}, share: 10.5e6 });
  const s = ctl('status').stdout;
  assert.match(s, /Weekly allowance: 32\.3M of 95\.0M used \(34%\)/);
  assert.match(s, /today: 32\.3M of a share of about 10\.5M/);
  assert.match(s, /planned today: nigeria, asia/);
  assert.match(s, /held: weekly allowance: main, igbo/);
  assert.match(s, /asia: held: weekly allowance \(this week's allowance is used up\)/);
  assert.match(s, /Claude's weekly limit: not reached; the week's next reset: Mon,? .*02:00 Africa\/Lagos/);
  assert.match(s, /main +\S+ Africa\/Lagos {2}on \(held: weekly allowance today\)/);
  assert.ok(!/problem/i.test(s), s);
  const run = ctl('run', 'main');
  assert.equal(run.status, 0);
  assert.match(run.stdout, /Note: the main desk is held: weekly allowance today; this run happens anyway and counts against this week's allowance/);
  assert.ok(fs.existsSync(path.join(cfg.dataRoot, 'state', 'requests', 'main.request')));
  fs.writeFileSync(usageFile(cfg.dataRoot), JSON.stringify({ at: now, since: 1, usage: {}, limits: [{ desk: 'main', at: sec(now) - 5, text: "You've hit your weekly limit" }] }));
  assert.match(ctl('status').stdout, /Claude's weekly limit: REACHED, the desks wait until Mon,? .*02:00.* \(one desk a day still tries\)/);
  const anyway = ctl('run', 'asia');
  assert.equal(anyway.status, 0);
  assert.match(anyway.stdout, /Note: Claude's weekly limit is reached \(You've hit your weekly limit\); while that holds, the run stops within minutes/);
  assert.ok(fs.existsSync(path.join(cfg.dataRoot, 'state', 'requests', 'asia.request')));
  const file = path.join(cfg.configDir, 'schedule.json');
  fs.writeFileSync(file, JSON.stringify({ ...JSON.parse(fs.readFileSync(file, 'utf8')), timezone: 'Africa/Lagoss' }));
  const wrong = ctl('status');
  assert.equal(wrong.status, 0, wrong.stderr);
  assert.match(wrong.stdout, /Timetable problem .*unknown time zone Africa\/Lagoss/);
  assert.equal(ctl('run', 'asia').status, 0);
  assert.deepEqual(allowanceView(cfgWith({ enabled: false }).cfg).lines, ['Weekly allowance: OFF']);
});

// ---- the real clock process ----

// Runs the scheduler until `until` holds in its output (or 25 s), with no keys: every desk it starts refuses at once.
async function clock(env, until) {
  const child = spawn(process.execPath, [SCHEDULER, 'daemon'], { env, stdio: ['ignore', 'pipe', 'pipe'] });
  let out = '';
  child.stdout.on('data', (b) => { out += b; }); child.stderr.on('data', (b) => { out += b; });
  try { for (let i = 0; i < 250 && !until(out); i++) await new Promise((r) => setTimeout(r, 100)); } finally {
    child.kill('SIGTERM');
    await new Promise((r) => { if (child.exitCode !== null || child.signalCode !== null) r(); else child.on('close', r); });
  }
  return out;
}
const heartbeat = (cfg) => { try { return JSON.parse(fs.readFileSync(path.join(cfg.statusDir, 'scheduler.json'), 'utf8')); } catch { return null; } };
const switchOn = (cfg) => fs.writeFileSync(path.join(cfg.dataRoot, 'state', 'scheduler-enabled'), new Date(Date.now() - 3 * 86400000).toISOString() + '\n');
const started = (out) => [...out.matchAll(/starting the ([a-z-]+) desk/g)].map((m) => m[1]);

test('WA-19: the clock reads the usage, starts only the day\'s plan, says once which desks are held, and keeps the plan over a restart', async () => {
  const { cfg, env } = cfgWith({ units: 1_000_000, always: ['nigeria'], colour: 'red' });
  switchOn(cfg);
  // The heartbeat is written at the end of a tick, after its starts: wait for it too.
  const out = await clock(env, (o) => /starting the nigeria desk/.test(o) && heartbeat(cfg)?.weekly_allowance?.planned);
  assert.deepEqual(started(out), ['nigeria'], out);
  assert.match(out, /weekly allowance setting .*weekly_allowance\.colour is not a known setting/);
  assert.match(out, /weekly allowance: 0\.0M of 1\.0M used this week; .*planned today: nigeria/);
  assert.equal(out.match(/the main desk is held: weekly allowance/g).length, 1);
  assert.ok(fs.existsSync(planFile(cfg.dataRoot)));
  const hb = heartbeat(cfg);
  assert.equal(hb.timetable_problem, null);
  assert.deepEqual(hb.weekly_allowance.planned, ['nigeria']);
  assert.equal(hb.weekly_allowance.held.length, 9);
  let ticks = 0;
  const again = await clock(env, () => ticks++ > 25);
  assert.deepEqual(started(again), []);
  assert.ok(!again.includes('held: weekly allowance'), `not said again after a restart: ${again}`);
});

test('WA-20: while the weekly limit holds the clock starts only nigeria, as a try, and a run asked for by hand', async () => {
  const { cfg, env } = cfgWith();
  switchOn(cfg);
  records(cfg.dataRoot, 'main', 's.jsonl', [limitLine(Date.now() - 1000, "You've hit your weekly limit")]);
  noteLimit(cfg.dataRoot, Date.now() - 5000);
  fs.mkdirSync(path.join(cfg.dataRoot, 'state', 'requests'));
  fs.writeFileSync(path.join(cfg.dataRoot, 'state', 'requests', 'asia.request'), 'x\n');
  let ticks = 0;
  const out = await clock(env, (o) => started(o).length >= 2 && ticks++ > 15);
  assert.match(out, /Claude's weekly limit is reached \("You've hit your weekly limit"\): the desks wait until \d{4}-.*; only the nigeria desk still starts, once a day/);
  assert.deepEqual(started(out).sort(), ['asia', 'nigeria']);
  assert.match(out, /starting the asia desk for \S+ \(asked for by hand\)/);
});

test('WA-21: when the usage cannot be read, or the allowance is off, the clock starts the desks as before', async () => {
  const broken = cfgWith({ units: 1_000_000 });
  switchOn(broken.cfg);
  fs.rmSync(path.join(broken.cfg.dataRoot, 'stage-home'), { recursive: true });
  const off = cfgWith({ units: 1_000_000, enabled: false });
  switchOn(off.cfg);
  const two = (cfg) => (o) => started(o).length >= 2 && heartbeat(cfg);
  const [a, b] = await Promise.all([clock(broken.env, two(broken.cfg)), clock(off.env, two(off.cfg))]);
  assert.equal(a.match(/the plan's usage could not be read/g)?.length, 1, a);
  assert.deepEqual(started(a), ['main', 'nigeria']);
  assert.deepEqual(started(b), ['main', 'nigeria']);
  assert.ok(!/allowance/.test(b), b);
  const hb = heartbeat(off.cfg);
  assert.ok(!('weekly_allowance' in hb));
  assert.equal(hb.desks_scheduled.length, 10);
});

test('WA-21b: the clock makes the plan again when a planned desk ended without doing anything', async () => {
  const { cfg, env } = cfgWith({ units: 95_000_000 });
  switchOn(cfg);
  // No keys: every desk refuses at once, so the plan is made again (the timetable as it was before would start them all).
  const first = await clock(env, (o) => (o.match(/desk run ended/g) ?? []).length >= 2);
  assert.ok(!/made again/.test(first), first);
  const out = await clock(env, (o) => /made again/.test(o) && started(o).length > 0);
  assert.ok(!started(out).some((d) => started(first).includes(d)), 'nobody starts twice');
  assert.match(out, /weekly allowance: [a-z -]+ ended without doing anything, so today's plan was made again: .*nigeria/);
});

test('WA-21c: Claude\'s own weekly and session limits are recognised without stopping the run; a story that quotes one is not a limit', () => {
  const error = (result) => JSON.stringify({ type: 'result', subtype: 'success', is_error: true, result });
  for (const t of [DATED, UNDATED, SESSION, "You've hit your weekly Opus limit"]) assert.deepEqual([testPlanLimit(error(t), 1), testCreditProblem(error(t), 1)], [true, false], t);
  assert.equal(testPlanLimit(JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: DATED }), 0), false);
  assert.equal(testPlanLimit(error('the model stopped: max turns'), 1), false);
});

// ---- inside a run ----

test('WA-22: a run started by the clock reads the usage after each AI stage, in the stage user\'s turn; a failed reading changes nothing', async () => {
  const run = async (meterEnv, out, ai = null) => {
    const dataRoot = tmp('wa'); const configDir = tmp('wa'); const secretsDir = tmp('wa');
    for (const r of ['research', 'verify', 'publish']) fs.writeFileSync(path.join(secretsDir, `${r}.token`), `nmr_${r}_aaaaaaaaaaaaaaaaaaaaaaaa\n`, { mode: 0o400 });
    fs.writeFileSync(path.join(secretsDir, 'claude_oauth_token'), 'sk-ant-oat01-dddddddddddddddddddddddddddddddd\n', { mode: 0o400 });
    fs.chmodSync(secretsDir, 0o700);
    fs.writeFileSync(path.join(configDir, 'NEWSROOM.md'), '# Standing instructions\n');
    const calls = [];
    const exec = async (cmd, args, opts) => {
      calls.push({ ...opts, locked: fs.existsSync(stageLockFile(dataRoot)) });
      if (opts.step === 'usage') return { code: out ? 0 : 1, out: out ?? 'usage could not be read' };
      if (opts.kind === 'runner') return { code: 0, out: args[1] === 'report' ? '1 published, 0 not published\n' : 'done\n' };
      return ai ?? { code: 0, out: JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: 'ok' }) };
    };
    const r = await runDesk({ dataRoot, configDir, secretsDir, statusDir: path.join(dataRoot, 'status'), plugin, date: '2026-12-22', ids: null, requireIdentity: false, stderr: () => {}, env: { ...cleanEnv(), ...meterEnv }, exec, stageProcesses: () => [] });
    return { r, dataRoot, steps: calls.filter((c) => c.kind === 'runner').map((c) => c.step), stages: calls.filter((c) => c.kind === 'stage').length, usage: calls.filter((c) => c.step === 'usage') };
  };
  const good = await run({ [USAGE_METER_ENV]: '1' }, '{"v":1,"since":1,"usage":{"main":[[300,5]]},"limits":[],"failed":0}\n');
  assert.equal(good.r.exit, 0, good.r.problems.join('\n'));
  assert.ok(good.stages > 0 && good.usage.length === good.stages);
  assert.ok(good.usage.every((c) => c.locked && !Object.keys(c.env).some((k) => /TOKEN/.test(k))), 'in the turn, with no key');
  assert.deepEqual(loadReading(good.dataRoot).usage, { main: [[300, 5]] });
  const bad = await run({ [USAGE_METER_ENV]: '1' }, null);
  assert.deepEqual([bad.r.exit, bad.r.problems], [good.r.exit, good.r.problems]);
  assert.equal((await run({}, null)).usage.length, 0, 'without the clock\'s switch: exactly as before');
  // Claude cuts the steps off: the runner writes it down (a story's text cannot), and goes on to publish what is ready.
  const cut = await run({ [USAGE_METER_ENV]: '1' }, '{"v":1,"since":1,"usage":{},"limits":[],"failed":0}\n', { code: 1, out: JSON.stringify({ type: 'result', subtype: 'success', is_error: true, result: DATED }) });
  assert.ok(cut.r.problems.some((p) => /usage limit reached/.test(p)), cut.r.problems.join('\n'));
  assert.deepEqual(cut.steps, good.steps, 'the same runner steps as a good run, publishing included');
  assert.equal(JSON.parse(fs.readFileSync(limitsSeenFile(cut.dataRoot), 'utf8')).length, cut.stages);
  assert.ok(!fs.existsSync(limitsSeenFile(good.dataRoot)));
});
