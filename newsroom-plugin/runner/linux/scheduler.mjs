#!/usr/bin/env node
// scheduler.mjs - the clock of the server runner (docs/newsroom/SERVER-RUNNER.md). Runs as the container's main
// process and starts newsroom-run.mjs for each desk at its time, so nothing on the owner's PC is needed.
//
//   node scheduler.mjs daemon            the container's main process (started by the image)
//   node scheduler.mjs on | off          switch the timetable on or off (off is the default after installation)
//   node scheduler.mjs status            what is switched on, what is running, how each desk's last run went
//   node scheduler.mjs run <desk>        ask for one run of a desk now (main or a beat), even when switched off
//   node scheduler.mjs health            the container's health check (exit 0 = the clock is ticking)
//
// Safety rules:
//  * At most ONE scheduled start per desk per day. The start is written down ("claimed") on the data volume before the
//    run begins, so a crash, a container restart or a crash loop can never start the same desk twice that day and
//    burn usage. A run asked for by hand (run <desk>) is the only way to start a desk again the same day.
//  * At most max_parallel runs at once (2 by default; the server has 4 CPUs and the site comes first).
//  * A desk is never started while its previous run is still going (newsroom-run.mjs also holds a lock per desk).
//  * Missed times are caught up for catchup_hours (6 by default), for example after the server restarted at 07:00;
//    after that the desk waits for the next day.
//  * Off by default: installing the container publishes nothing until the owner switches it on.
//  * Claude only through the owner's subscription (owner decision of 2026-12-12): while an API key or another
//    pay-per-use switch is in the container's environment, or an API key file is in the secrets folder, nothing is
//    started at all and the heartbeat carries the problem for the health watch (newsroom-run.mjs refuses as well).
//  * A run that ends without writing its final status (killed, crashed, container stopped mid-run) is marked
//    "interrupted" with a problem line for the health watch. After a restart, the interrupted runs of today and
//    yesterday get a finish-only run (newsroom-run --finish: withdraw and report, no Claude), as newsroom.ps1 -Finish.
//  * The owner's Claude plan is spread over the week (allowance.mjs, owner's decision of 2026-12-21): each day only the
//    desks of that day's plan start. While Claude's weekly limit is reached only one desk a day starts, to see whether it
//    still holds. A running desk is never stopped for it, and when the usage cannot be read the timetable works as if
//    there were no allowance.
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { BEATS, localDate, parseArgs as runArgs, deskPaths, paidAccessProblems, parseIds, runProcess, baseEnv, withStageLock } from './newsroom-run.mjs';
import { validateAllowance, decide, activeLimit, weekOf, weekUsage, localDay, addDays, zonedTime, USAGE_MAX_AGE_HOURS } from './allowance.mjs';
import { readUsage, loadReading, loadPlans, savePlan, USAGE_METER_ENV } from './usage-reader.mjs';
import { loadProviderConfig } from '../providers/config.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const RUN_JS = path.join(HERE, 'newsroom-run.mjs');
export const DESKS = ['main', ...BEATS];
const TICK_MS = 30000;
const HEALTHY_SECONDS = 180;
// The usage is read again this long after the last reading while the clock is idle, and after every run.
const USAGE_EVERY_MS = 15 * 60000;
const HELD = 'held: weekly allowance';

// The timetable when <config>/schedule.json does not exist. Times are Africa/Lagos (WAT, UTC+1, no summer time). The
// main desk runs at 07:00 like the PC task. The beat desks are listed switched off: whether they run daily on the server
// is the owner's decision (SERVER-RUNNER.md); if switched on, they start two at a time, after the main desk's research.
export const DEFAULT_SCHEDULE = {
  timezone: 'Africa/Lagos',
  max_parallel: 2,
  catchup_hours: 6,
  max_starts_per_day: 7,
  desks: [
    { desk: 'main', at: '07:00', enabled: true },
    { desk: 'nigeria', at: '07:30', enabled: false },
    { desk: 'igbo', at: '07:31', enabled: false },
    { desk: 'africa', at: '09:00', enabled: false },
    { desk: 'europe-mideast', at: '09:01', enabled: false },
    { desk: 'asia', at: '11:00', enabled: false },
    { desk: 'americas', at: '13:00', enabled: false },
    // Worldwide coverage (2026-12-14): three more beats, also off. Switching on more than six desks in all also needs a
    // higher max_starts_per_day (at most 14); every desk switched on uses the owner's plan allowance.
    { desk: 'oceania', at: '09:02', enabled: false },
    { desk: 'science', at: '11:01', enabled: false },
    { desk: 'accountability', at: '13:01', enabled: false },
  ],
};

export function validateSchedule(s) {
  const errors = [];
  if (!s || typeof s !== 'object') return { errors: ['the timetable is not a JSON object'] };
  const out = {
    timezone: s.timezone ?? DEFAULT_SCHEDULE.timezone,
    max_parallel: s.max_parallel ?? DEFAULT_SCHEDULE.max_parallel,
    catchup_hours: s.catchup_hours ?? DEFAULT_SCHEDULE.catchup_hours,
    max_starts_per_day: s.max_starts_per_day ?? DEFAULT_SCHEDULE.max_starts_per_day,
    desks: [],
  };
  try { new Intl.DateTimeFormat('en-GB', { timeZone: out.timezone }); } catch { errors.push(`unknown time zone ${out.timezone}`); }
  if (!Number.isInteger(out.max_parallel) || out.max_parallel < 1 || out.max_parallel > 3) errors.push('max_parallel must be 1, 2 or 3');
  if (!Number.isInteger(out.catchup_hours) || out.catchup_hours < 0 || out.catchup_hours > 12) errors.push('catchup_hours must be 0 to 12');
  if (!Number.isInteger(out.max_starts_per_day) || out.max_starts_per_day < 1 || out.max_starts_per_day > 14) errors.push('max_starts_per_day must be 1 to 14');
  const seen = new Set();
  for (const d of Array.isArray(s.desks) ? s.desks : []) {
    if (!d || !DESKS.includes(d.desk)) { errors.push(`unknown desk ${JSON.stringify(d?.desk)}`); continue; }
    if (seen.has(d.desk)) { errors.push(`desk ${d.desk} is listed twice`); continue; }
    const m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(String(d.at ?? ''));
    if (!m) { errors.push(`desk ${d.desk}: time must be HH:MM`); continue; }
    seen.add(d.desk);
    out.desks.push({ desk: d.desk, at: d.at, minute: Number(m[1]) * 60 + Number(m[2]), enabled: d.enabled === true });
  }
  if (!Array.isArray(s.desks)) errors.push('desks must be a list');
  // A wrong weekly_allowance block never stops the timetable: its defaults are used and the reason is shown.
  const allowance = validateAllowance(s.weekly_allowance, DESKS);
  out.weekly_allowance = allowance.config;
  return { schedule: out, errors, allowanceErrors: allowance.errors };
}

export function loadSchedule(configDir) {
  const file = path.join(configDir, 'schedule.json');
  let raw = DEFAULT_SCHEDULE; let source = 'built-in timetable';
  if (fs.existsSync(file)) {
    try { raw = JSON.parse(fs.readFileSync(file, 'utf8')); source = file; } catch (e) { return { errors: [`${file} is not valid JSON: ${e.message}`], source: file }; }
  }
  return { ...validateSchedule(raw), source };
}

export function localMinute(now, timeZone) {
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(now).map((x) => [x.type, x.value]));
  return Number(p.hour) * 60 + Number(p.minute);
}

// The first minute of today from which a desk's time counts (see due below).
function notBeforeToday(schedule, now, enabledAt) {
  const sameDay = enabledAt && localDate(enabledAt, schedule.timezone) === localDate(now, schedule.timezone);
  return sameDay ? localMinute(enabledAt, schedule.timezone) : -1;
}

// Desks that can still start today by the timetable, now or later, in timetable order.
export function canStartToday({ schedule, now, claimed, enabledAt = null }) {
  const minute = localMinute(now, schedule.timezone);
  const notBefore = notBeforeToday(schedule, now, enabledAt);
  return schedule.desks.filter((d) => d.enabled && d.minute >= notBefore && minute - d.minute <= schedule.catchup_hours * 60 && !claimed.has(d.desk))
    .sort((a, b) => a.minute - b.minute).map((d) => d.desk);
}

// Which desks to start now. Pure, for the tests: claimed = desks already started today, running = desks running now,
// startsToday = number of claims of today (all desks), enabledAt = when the timetable was switched on, allowed = the
// desks the weekly allowance lets start (null: no allowance, every desk).
// A desk whose time had already passed when the timetable was switched on waits until the next day: switching on at
// 10:00 must not start a 07:00 run that the PC may already have done that morning (one desk, one runner, one day).
export function due({ schedule, now, claimed, running, startsToday, enabledAt = null, allowed = null }) {
  const minute = localMinute(now, schedule.timezone);
  const free = schedule.max_parallel - running.size;
  const room = schedule.max_starts_per_day - startsToday;
  if (free <= 0 || room <= 0) return [];
  const notBefore = notBeforeToday(schedule, now, enabledAt);
  return schedule.desks
    .filter((d) => d.enabled && d.minute >= notBefore && d.minute <= minute && minute - d.minute <= schedule.catchup_hours * 60 && !claimed.has(d.desk) && !running.has(d.desk) && (!allowed || allowed.has(d.desk)))
    .sort((a, b) => a.minute - b.minute)
    .slice(0, Math.min(free, room))
    .map((d) => d.desk);
}

// ---------------------------------------------------------------------------------------------------------------
// State on the data volume (root-only folder, out of reach of the AI stages)

export function paths(dataRoot, statusDir) {
  const state = path.join(dataRoot, 'state');
  return {
    state,
    enabled: path.join(state, 'scheduler-enabled'),
    claims: path.join(state, 'claims'),
    requests: path.join(state, 'requests'),
    heartbeat: path.join(statusDir, 'scheduler.json'),
    statusDir,
  };
}

export function enabledSince(p) {
  try { const t = fs.readFileSync(p.enabled, 'utf8').trim(); return Number.isNaN(Date.parse(t)) ? null : t; } catch { return null; }
}

export function claimedToday(p, date) {
  try { return new Set(fs.readdirSync(path.join(p.claims, date)).map((f) => f.replace(/\.json$/, '')).filter((d) => DESKS.includes(d))); } catch { return new Set(); }
}

// Writes the claim before the run starts. Returns false when the desk was already claimed today.
export function claim(p, date, desk, how) {
  fs.mkdirSync(path.join(p.claims, date), { recursive: true, mode: 0o700 });
  try {
    fs.writeFileSync(path.join(p.claims, date, `${desk}.json`), JSON.stringify({ desk, date, how, at: new Date().toISOString() }) + '\n', { flag: 'wx', mode: 0o600 });
    return true;
  } catch (e) {
    if (e.code === 'EEXIST') return false;
    throw e;
  }
}

// Every start written down (30 days), by desk: which usage belongs to which run (allowance.mjs deskRuns).
export function allClaims(p) {
  const out = {};
  let days = [];
  try { days = fs.readdirSync(p.claims).filter((d) => /^\d{4}-\d{2}-\d{2}$/.test(d)).sort(); } catch { /* none yet */ }
  for (const date of days) {
    for (const desk of claimedToday(p, date)) {
      const at = Date.parse(readJson(path.join(p.claims, date, `${desk}.json`))?.at);
      if (!Number.isNaN(at)) (out[desk] ??= []).push({ date, at });
    }
  }
  return out;
}

// The weekly allowance applies: switched on, and the stages use the owner's Claude plan (docs/newsroom/AI-PROVIDERS.md).
export function allowanceOn(cfg, schedule) {
  if (!schedule?.weekly_allowance?.enabled) return false;
  try { return (loadProviderConfig(cfg.configDir).config?.provider ?? 'claude-code') === 'claude-code'; } catch { return true; }
}

// The desks that should have started in the last day, for the health watch ("no run started in the last 26 hours"): a
// desk whose turn it was not is left out, so it raises no alert. A day without a plan (allowance new, or usage
// unreadable) counts as before: every desk switched on. Looks at the times that passed between 24 hours ago and the end
// of the catch-up time.
export function expectedDesks({ schedule, now, plans }) {
  const latest = now.getTime() - Math.max(2, schedule.catchup_hours) * 3600000;
  const today = localDay(now.getTime(), schedule.timezone);
  return schedule.desks.filter((d) => d.enabled && [addDays(today, -1), today].some((date) => {
    const at = zonedTime(date, d.minute, schedule.timezone);
    if (at <= now.getTime() - 86400000 || at > latest) return false;
    const plan = [plans[date], plans[`${date}~`]].filter(Boolean);
    return plan.length === 0 || plan.some((x) => x.planned.includes(d.desk) && !x.blocked[d.desk]);
  }));
}

function pruneClaims(p, keepDays = 30) {
  try {
    const cutoff = new Date(Date.now() - keepDays * 86400000).toISOString().slice(0, 10);
    for (const d of fs.readdirSync(p.claims)) if (/^\d{4}-\d{2}-\d{2}$/.test(d) && d < cutoff) fs.rmSync(path.join(p.claims, d), { recursive: true, force: true });
  } catch { /* nothing to prune */ }
}

function writeJsonAtomic(file, data) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const tmp = `${file}.${process.pid}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(data, null, 2) + '\n', { mode: 0o644 });
  fs.renameSync(tmp, file);
}

function writeRefusal(statusDir, desk, date, code, why) {
  const now = new Date();
  writeJsonAtomic(path.join(statusDir, `desk-${desk}.json`), {
    desk, date, result: 'not-started', exit: code, summary: null,
    problems: [`${desk} desk could not start (exit ${code}): ${String(why || 'see docker logs').replace(/[\u0000-\u001f\u007f]+/g, ' ').slice(0, 160)}`],
    started_epoch: Math.floor(now / 1000), ended_epoch: Math.floor(now / 1000), started_at: now.toISOString(), ended_at: now.toISOString(),
  });
}

// A run that ended without writing its final status (killed by a signal, a crash of the runner itself, or the
// container stopped before it finished) still says "running". It is marked as interrupted, with a problem line, so
// the health watch emails about it (review of 2026-12-12). Returns the status as it was, or null if nothing changed.
export function markInterrupted(statusDir, desk, { date = null, how }) {
  const file = path.join(statusDir, `desk-${desk}.json`);
  let prev;
  try { prev = JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; }
  if (prev?.result !== 'running' || (date && prev.date !== date)) return null;
  const now = new Date();
  writeJsonAtomic(file, {
    ...prev, result: 'interrupted', exit: null,
    problems: [...(Array.isArray(prev.problems) ? prev.problems : []),
      `the ${desk} desk run of ${prev.date} stopped before it finished (${String(how).replace(/[\u0000-\u001f\u007f]+/g, ' ').slice(0, 120)})`],
    ended_at: now.toISOString(), ended_epoch: Math.floor(now / 1000),
  });
  return prev;
}

// Interrupted runs of the last two days whose run folder has a runner state: their unpublished packages are taken back
// by a finish-only run (newsroom-run --finish, no Claude, as newsroom.ps1 -Finish). Pure apart from reading files.
export function finishCandidates(dataRoot, interrupted, today) {
  const yesterday = new Date(Date.parse(`${today}T12:00:00Z`) - 86400000).toISOString().slice(0, 10);
  return interrupted.filter(({ desk, date }) => DESKS.includes(desk) && /^\d{4}-\d{2}-\d{2}$/.test(String(date))
    && (date === today || date === yesterday)
    && fs.existsSync(path.join(deskPaths({ dataRoot, beat: desk === 'main' ? null : desk }).desk, 'run', date, 'runner', 'state.json')));
}

// ---------------------------------------------------------------------------------------------------------------
// The daemon

async function daemon(cfg) {
  const p = paths(cfg.dataRoot, cfg.statusDir);
  fs.mkdirSync(p.state, { recursive: true, mode: 0o700 });
  const running = new Map(); // desk -> child process
  const say = (t) => process.stdout.write(`${new Date().toISOString()} scheduler: ${t}\n`);
  let stopping = false;
  let lastProblem = null;
  let lastCredential = null;
  let recovered = false;
  let lastAllowance = null;
  let lastLimit = null;
  let lastFault = null;
  const finishing = new Set(); // finish-only runs: they use no Claude
  const bootAt = Date.now();
  const endedAt = new Map(); // desk -> when its last run since the start of this process ended (ms)
  const meter = { busy: false, asked: null, at: 0, stale: true, failed: false };

  function start(desk, date, how, { finish = false } = {}) {
    const args = [RUN_JS, ...(desk === 'main' ? [] : ['--beat', desk]), '--date', date, ...(finish ? ['--finish'] : [])];
    say(`starting the ${desk} desk for ${date} (${how})`);
    const { schedule } = loadSchedule(cfg.configDir);
    const env = allowanceOn(cfg, schedule) ? { ...process.env, [USAGE_METER_ENV]: '1' } : process.env;
    const child = spawn(process.execPath, args, { env, stdio: ['ignore', 'pipe', 'pipe'] });
    let lastErr = '';
    child.stdout.on('data', (b) => process.stdout.write(`[${desk}] ${b}`));
    child.stderr.on('data', (b) => { lastErr = String(b).trim().split('\n').pop(); process.stdout.write(`[${desk}] ${b}`); });
    running.set(desk, child);
    if (finish) finishing.add(desk);
    child.on('close', (code, signal) => {
      running.delete(desk); finishing.delete(desk); endedAt.set(desk, Date.now()); meter.stale = true;
      say(`the ${desk} desk run ended (${code === null ? `signal ${signal}` : `exit ${code}`})`);
      if (code === 2 || code === 3) writeRefusal(cfg.statusDir, desk, date, code, lastErr);
      else if (code !== 0) markInterrupted(cfg.statusDir, desk, { date, how: code === null ? `stopped by signal ${signal}` : `exit ${code}: ${lastErr || 'see docker logs'}` });
    });
    child.on('error', (e) => { running.delete(desk); finishing.delete(desk); endedAt.set(desk, Date.now()); meter.stale = true; writeRefusal(cfg.statusDir, desk, date, 1, e.message); });
  }

  // After a restart nothing is running yet, so a desk status that still says "running" belongs to a run that was cut
  // off (for example Docker killed it at the end of the stop grace period). Mark it, then take back its unpublished
  // packages with a finish-only run. This needs no Claude and runs even when the timetable is off.
  function recover() {
    const interrupted = [];
    for (const desk of DESKS) {
      const prev = markInterrupted(cfg.statusDir, desk, { how: 'the newsroom-runner container stopped or restarted during the run' });
      if (prev) { interrupted.push({ desk, date: prev.date }); say(`the ${desk} desk run of ${prev.date} was interrupted`); }
    }
    const { schedule } = loadSchedule(cfg.configDir);
    for (const { desk, date } of finishCandidates(cfg.dataRoot, interrupted, localDate(new Date(), schedule?.timezone ?? DEFAULT_SCHEDULE.timezone))) {
      start(desk, date, 'finish only, after an interrupted run', { finish: true });
    }
  }

  // Reads the plan's usage in the background, then ticks again. Only while no AI stage is working (it needs the stage
  // user's turn); a run reads the usage itself after each of its stages.
  function readMeter(key) {
    if (meter.busy || stopping) return;
    meter.busy = true; meter.stale = false;
    const done = (failed) => {
      meter.busy = false; meter.asked = key; meter.at = Date.now();
      if (failed && !meter.failed) say(`weekly allowance: the plan's usage could not be read (${failed}); without a reading of the last ${USAGE_MAX_AGE_HOURS} hours the timetable works as if there were no allowance`);
      if (!failed && meter.failed) say('weekly allowance: the plan\'s usage can be read again');
      meter.failed = !!failed;
      try { tick(); } catch (e) { say(`tick failed: ${e.message}`); }
    };
    Promise.resolve().then(() => withStageLock(cfg.dataRoot, () => readUsage({ dataRoot: cfg.dataRoot, ids: parseIds(process.env), exec: runProcess, env: baseEnv(), timeoutMs: 5 * 60000 }), { maxWaitMs: 0 }))
      .then(() => done(null), (e) => done(e.message));
  }

  // The weekly allowance for this tick: { on, wait } (a reading is under way: start nothing by the timetable yet) or
  // decide()'s answer, with the day's plan saved and logged once.
  function allowance(schedule, now, date, since) {
    if (!allowanceOn(cfg, schedule)) return { on: false };
    const plans = loadPlans(cfg.dataRoot);
    const week = weekOf(now.getTime(), { weekStart: schedule.weekly_allowance.week_start, timeZone: schedule.timezone });
    const key = date === week.next ? `${date}~` : date;
    if (meter.stale || meter.asked !== key || now.getTime() - meter.at > USAGE_EVERY_MS) readMeter(key);
    if (meter.busy && meter.asked !== key) return { on: true, wait: true, plans };
    const claimed = claimedToday(p, date);
    const working = new Set([...running.keys()].filter((d) => !finishing.has(d)));
    const reading = loadReading(cfg.dataRoot);
    // Runs whose whole use is in the reading (also those from before a restart of this process).
    const settled = new Set(reading && reading.failed === 0 ? [...claimed].filter((x) => !running.has(x) && reading.at > (endedAt.get(x) ?? bootAt)) : []);
    const d = decide({
      now: now.getTime(), config: schedule.weekly_allowance, timeZone: schedule.timezone,
      desks: schedule.desks.filter((x) => x.enabled).sort((a, b) => a.minute - b.minute), reading, claims: allClaims(p),
      running: working, settled, canStart: canStartToday({ schedule, now, claimed, enabledAt: since ? new Date(since) : null }), plan: plans[key] ?? null, maxDesks: schedule.max_starts_per_day,
    });
    if (d.open) return { on: true, ...d, plans };
    if (since) {
      const before = plans[key]?.blocked ?? {};
      if (d.isNew) {
        say(`weekly allowance: ${millions(d.used)} of ${millions(d.plan.units)} used this week; today's share is about ${millions(d.plan.share)}; planned today: ${d.plan.planned.join(', ') || 'no desk'}`);
        for (const x of d.plan.held) say(`the ${x} desk is ${HELD} (its turn comes on a later day; last turn ${d.plan.last_turn?.[x] ?? 'not known'})`);
      }
      if (d.remade.length > 0) say(`weekly allowance: ${d.remade.join(' and ')} ended without doing anything, so today's plan was made again: ${d.plan.planned.join(', ')}`);
      for (const [x, why] of Object.entries(d.plan.blocked)) if (why === 'allowance' && before[x] !== 'allowance') say(`the ${x} desk is ${HELD} (planned today, but this week's allowance is used up)`);
      if (d.isNew || d.remade.length > 0 || JSON.stringify(before) !== JSON.stringify(d.plan.blocked)) d.plans = savePlan(cfg.dataRoot, plans, d.plan);
    }
    const limit = d.limit ? new Date(d.limit.reset).toISOString() : null;
    if (limit && limit !== lastLimit) say(`Claude's weekly limit is reached ("${d.limit.text}"): the desks wait until ${limit}${d.probe ? `; only the ${d.probe} desk still starts, once a day, to see whether the limit still holds` : ''}`);
    if (!limit && lastLimit) say('Claude\'s weekly limit no longer holds: the desks start again by the timetable');
    lastLimit = limit;
    return { on: true, plans, ...d };
  }

  function tick() {
    const now = new Date();
    const since = enabledSince(p);
    const { schedule, errors, source, allowanceErrors } = loadSchedule(cfg.configDir);
    const allowanceProblem = allowanceErrors?.length ? `weekly allowance setting (${source}): ${allowanceErrors.join('; ')}` : null;
    if (allowanceProblem && allowanceProblem !== lastAllowance) say(allowanceProblem);
    lastAllowance = allowanceProblem;
    const problem = errors?.length ? `timetable problem (${source}): ${errors.join('; ')}` : null;
    if (problem && problem !== lastProblem) say(problem);
    lastProblem = problem;
    const tz = schedule?.timezone ?? DEFAULT_SCHEDULE.timezone;
    const date = localDate(now, tz);
    const paid = paidAccessProblems(process.env, cfg.secretsDir);
    const credentialProblem = paid.length ? `nothing is started: ${paid.join('; ')}` : null;
    if (credentialProblem && credentialProblem !== lastCredential) say(credentialProblem);
    lastCredential = credentialProblem;
    if (!stopping && !credentialProblem && !recovered) {
      // After a restart (or once the pay-per-use access was removed): interrupted runs first.
      recovered = true;
      try { recover(); } catch (e) { say(`recovery of interrupted runs failed: ${e.message}`); }
    }
    let share = { on: false };
    if (!stopping && !credentialProblem && schedule && !problem) {
      // Anything unexpected here must never silence the newsroom: the timetable then works without the allowance.
      try { share = allowance(schedule, now, date, since); lastFault = null; } catch (e) { if (e.message !== lastFault) say(`weekly allowance: not applied (${e.message})`); lastFault = e.message; }
    }
    if (!stopping && !credentialProblem) {
      // Runs asked for by hand come first and run even when the timetable is switched off.
      try {
        for (const f of fs.readdirSync(p.requests)) {
          const desk = f.replace(/\.request$/, '');
          if (!DESKS.includes(desk)) { fs.rmSync(path.join(p.requests, f), { force: true }); continue; }
          if (running.has(desk) || running.size >= (schedule?.max_parallel ?? 1)) continue;
          if (share.wait) continue; // a moment: the usage is being read
          fs.rmSync(path.join(p.requests, f), { force: true });
          claim(p, date, desk, 'by hand');
          start(desk, date, 'asked for by hand');
        }
      } catch { /* no requests */ }
      if (since && schedule && !problem && !share.wait) {
        const claimed = claimedToday(p, date);
        for (const desk of due({ schedule, now, claimed, running: new Set(running.keys()), startsToday: claimed.size, enabledAt: new Date(since), allowed: share.allowed ?? null })) {
          if (claim(p, date, desk, 'timetable')) start(desk, date, `timetable ${schedule.desks.find((d) => d.desk === desk).at} ${tz}`);
        }
      }
      pruneClaims(p);
    }
    writeJsonAtomic(p.heartbeat, {
      heartbeat_at: now.toISOString(), heartbeat_epoch: Math.floor(now / 1000),
      enabled: !!since, enabled_since: since, enabled_since_epoch: since ? Math.floor(Date.parse(since) / 1000) : null,
      timezone: tz, timetable: source, timetable_problem: problem, credential_problem: credentialProblem,
      desks_scheduled: (share.on ? expectedDesks({ schedule, now, plans: share.plans ?? {} }) : (schedule?.desks ?? []).filter((d) => d.enabled)).map((d) => ({ desk: d.desk, at: d.at })),
      running: [...running.keys()],
      ...(share.on ? { weekly_allowance: { problem: allowanceProblem, applied: !!share.plan, used: share.used ?? null, units: schedule.weekly_allowance.units, planned: share.plan?.planned ?? null, held: share.plan?.held ?? null, limit_reached_until: share.limit ? new Date(share.limit.reset).toISOString() : null } } : {}),
    });
  }

  for (const sig of ['SIGTERM', 'SIGINT']) {
    process.on(sig, () => {
      if (stopping) return;
      stopping = true;
      say(`stopping: ${running.size} run(s) still going are asked to withdraw their unpublished stories and finish`);
      for (const c of running.values()) c.kill('SIGTERM');
      const wait = setInterval(() => { if (running.size === 0) { clearInterval(wait); process.exit(0); } }, 1000);
    });
  }
  say(`started; timetable ${enabledSince(p) ? 'ON' : 'OFF (switch on with: newsroom-ctl on)'}`);
  tick();
  setInterval(() => { try { tick(); } catch (e) { say(`tick failed: ${e.message}`); } }, TICK_MS);
}

// ---------------------------------------------------------------------------------------------------------------
// Owner commands

function readJson(file) { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; } }

const millions = (n) => `${(n / 1e6).toFixed(1)}M`;

// The weekly allowance as the owner commands show it, from the files the clock keeps (nothing is read again here).
export function allowanceView(cfg, now = Date.now()) {
  const { schedule, errors, allowanceErrors } = loadSchedule(cfg.configDir);
  // Nothing starts by a timetable that has a problem, and with a wrong time zone nothing can be worked out here.
  if (errors?.length) return { on: false, lines: [], errors: allowanceErrors ?? [] };
  if (!allowanceOn(cfg, schedule)) return { on: false, lines: [`Weekly allowance: OFF${schedule?.weekly_allowance?.enabled ? ' (the AI provider is not Claude)' : ''}`], errors: allowanceErrors ?? [] };
  const config = schedule.weekly_allowance; const tz = schedule.timezone;
  const opts = { weekStart: config.week_start, timeZone: tz };
  const week = weekOf(now, opts);
  const when = (ms) => `${new Intl.DateTimeFormat('en-GB', { timeZone: tz, weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(ms)} ${tz}`;
  const out = { on: true, lines: [], errors: allowanceErrors ?? [], plan: null, limit: null };
  const reading = loadReading(cfg.dataRoot);
  if (!reading || now - reading.at > USAGE_MAX_AGE_HOURS * 3600000) {
    out.lines.push(`Weekly allowance: ON, but the plan's usage ${reading ? 'was last read too long ago' : 'has not been read'}: the timetable works as if there were no allowance`);
    return out;
  }
  const date = localDay(now, tz);
  const used = weekUsage(reading, week, tz);
  out.plan = loadPlans(cfg.dataRoot)[date === week.next ? `${date}~` : date] ?? null;
  out.limit = activeLimit(reading, now, opts);
  out.lines.push(`Weekly allowance: ${millions(used.total)} of ${millions(config.units)} used (${Math.round((100 * used.total) / config.units)}%), our own estimate; read ${new Date(reading.at).toISOString()}`);
  out.lines.push(`  today: ${millions(used.byDay[date] ?? 0)}${out.plan ? ` of a share of about ${millions(out.plan.share)}` : ' (no plan for today yet)'}`);
  if (out.plan) {
    const blocked = Object.keys(out.plan.blocked);
    out.lines.push(`  planned today: ${out.plan.planned.join(', ') || 'no desk'}`);
    if (out.plan.held.length) out.lines.push(`  ${HELD}: ${out.plan.held.join(', ')} (their turn comes on a later day)`);
    for (const d of blocked) out.lines.push(`  ${d}: ${out.plan.blocked[d] === 'limit' ? 'waits: Claude\'s weekly limit is reached' : `${HELD} (this week's allowance is used up)`}`);
  }
  out.lines.push(`  Claude's weekly limit: ${out.limit ? `REACHED, the desks wait until ${when(out.limit.reset)} (one desk a day still tries)` : 'not reached'}; the week's next reset: ${when(week.end)}`);
  return out;
}

export function statusText(cfg) {
  const p = paths(cfg.dataRoot, cfg.statusDir);
  const lines = [];
  const since = enabledSince(p);
  lines.push(`Timetable: ${since ? `ON since ${since}` : 'OFF'}`);
  const hb = readJson(p.heartbeat);
  lines.push(hb ? `Clock last ticked: ${hb.heartbeat_at}${hb.running?.length ? `; running now: ${hb.running.join(', ')}` : '; nothing running'}` : 'Clock: no heartbeat yet');
  const { schedule, errors, source } = loadSchedule(cfg.configDir);
  if (errors?.length) lines.push(`Timetable problem (${source}): ${errors.join('; ')}`);
  for (const pr of paidAccessProblems(process.env, cfg.secretsDir ?? null)) lines.push(`NOTHING STARTS: ${pr}`);
  const share = schedule ? allowanceView(cfg) : { on: false, lines: [], errors: [] };
  for (const e of share.errors) lines.push(`Weekly allowance setting: ${e}`);
  lines.push(...share.lines);
  for (const d of schedule?.desks ?? []) lines.push(`  ${d.desk.padEnd(15)} ${d.at} ${schedule.timezone}  ${d.enabled ? 'on' : 'off'}${d.enabled && share.plan?.held.includes(d.desk) ? ` (${HELD} today)` : ''}`);
  for (const desk of DESKS) {
    const s = readJson(path.join(cfg.statusDir, `desk-${desk}.json`));
    if (!s) continue;
    lines.push(`Last ${desk} run: ${s.date} ${s.result}${s.summary ? ` (${s.summary})` : ''}${s.ended_at ? `, ended ${s.ended_at}` : ''}`);
    for (const pr of s.problems ?? []) lines.push(`    problem: ${pr}`);
  }
  return lines.join('\n');
}

export function health(cfg, now = Date.now()) {
  const hb = readJson(paths(cfg.dataRoot, cfg.statusDir).heartbeat);
  return !!hb && now / 1000 - hb.heartbeat_epoch < HEALTHY_SECONDS;
}

async function main() {
  const [cmd, arg] = process.argv.slice(2);
  const base = runArgs([]);
  const cfg = { dataRoot: base.dataRoot, configDir: base.configDir, statusDir: base.statusDir, secretsDir: base.secretsDir };
  const p = paths(cfg.dataRoot, cfg.statusDir);
  if (cmd === 'daemon') { await daemon(cfg); return null; }
  if (cmd === 'on') {
    fs.mkdirSync(p.state, { recursive: true, mode: 0o700 });
    if (!enabledSince(p)) fs.writeFileSync(p.enabled, new Date().toISOString() + '\n', { mode: 0o600 });
    process.stdout.write('Timetable switched ON. Make sure the PC task is switched off (SERVER-RUNNER.md).\n'
      + 'A desk whose time has already passed today waits until tomorrow; to run one today anyway: newsroom-ctl run <desk>\n'
      + `${statusText(cfg)}\n`);
    return 0;
  }
  if (cmd === 'off') {
    fs.rmSync(p.enabled, { force: true });
    process.stdout.write('Timetable switched OFF. A run that is going now finishes normally.\n');
    return 0;
  }
  if (cmd === 'status') { process.stdout.write(statusText(cfg) + '\n'); return 0; }
  if (cmd === 'run') {
    if (!DESKS.includes(arg)) { process.stderr.write(`usage: newsroom-ctl run <${DESKS.join('|')}>\n`); return 2; }
    const share = allowanceView(cfg);
    fs.mkdirSync(p.requests, { recursive: true, mode: 0o700 });
    fs.writeFileSync(path.join(p.requests, `${arg}.request`), new Date().toISOString() + '\n', { mode: 0o600 });
    process.stdout.write(`A run of the ${arg} desk was asked for; it starts within a minute. Follow it with: newsroom-ctl status\n`);
    if (!enabledSince(p)) process.stdout.write('Note: the timetable is OFF; this one run happens anyway.\n');
    if (share.limit) process.stdout.write(`Note: Claude's weekly limit is reached (${share.limit.text}); while that holds, the run stops within minutes. If it can work, the other desks go on by themselves too.\n`);
    if (share.on) process.stdout.write(`Note: ${share.plan?.held.includes(arg) ? `the ${arg} desk is ${HELD} today; this run happens anyway and` : 'this run'} counts against this week's allowance.\n`);
    return 0;
  }
  if (cmd === 'health') return health(cfg) ? 0 : 1;
  process.stderr.write('usage: newsroom-ctl <on|off|status|run <desk>|health>\n');
  return 2;
}

if (process.argv[1] && /scheduler\.mjs$/.test(process.argv[1])) {
  main().then((code) => { if (code !== null) process.exit(code); }, (e) => { process.stderr.write(`scheduler error: ${e?.message}\n`); process.exit(1); });
}
