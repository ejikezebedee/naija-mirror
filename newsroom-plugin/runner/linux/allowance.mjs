// allowance.mjs - the weekly allowance: spreads the owner's Claude plan evenly over the week, so the newsroom never goes
// silent for days (owner's decision of 2026-12-21, after the plan's weekly limit ran out on Thursday 18 December and no
// desk could work until Monday). Everything here is pure: no files, no clock, no child processes (usage-scan.mjs reads
// the usage, scheduler.mjs keeps the state and starts the desks).
//
// The policy (docs/newsroom/SERVER-RUNNER.md, "Weekly allowance"):
//  * The desks in `always` (nigeria) run every day; what they need until the end of the week is kept aside. Our own
//    estimate never holds them back, only Claude's own limit does: the site must not go silent because of a guess.
//  * The other desks, main included, take turns: the one that has waited longest is first.
//  * A day's share is what is left of the week divided by the days left, today included. Desks are added while they fit
//    the share. The first in line runs even when it does not fit (the main desk alone costs about a day's share): it
//    borrows from the later days, never from what is kept aside.
//  * A day's plan stays as it is that day; a planned turn-taker is held back only when the week's allowance is really gone.
//    When a planned desk ended without doing anything, the plan is made again so that others get what was set aside for it.
//  * When Claude says the weekly limit is reached, the desks wait until the reset it names. Only one always-desk still
//    starts, once a day: it fails within seconds while the limit holds (the health watch then mails about it every day),
//    and when it can work the limit is over, whatever the message said.
//  * When the usage cannot be read, the timetable works as it did before (nothing is held back).

// 0.9 of what the runner used in the week that ran out: about 105 million units from Monday 14 December 2026 to the
// limit on Thursday 18 December, 06:58 UTC (12.7 + 15.4 + 16.0 + 46.1 + 15.3 by UTC day). The rest is left for the
// owner's own Claude use, which counts against the same limit. A unit is our own estimate (usage-scan.mjs unitsOf).
export const DEFAULT_ALLOWANCE = Object.freeze({ enabled: true, units: 95_000_000, always: Object.freeze(['nigeria']), week_start: 'monday 02:00' });

// Median units of one run of each desk, measured on the server until 2026-12-21. Used until a desk has runs of its own to
// go by (typicalCost).
export const MEASURED_COST = Object.freeze({
  main: 12_800_000, americas: 5_600_000, asia: 4_300_000, 'europe-mideast': 3_600_000, igbo: 3_400_000,
  africa: 3_200_000, oceania: 3_100_000, nigeria: 2_900_000, accountability: 2_700_000, science: 1_700_000,
});
export const HISTORY_DAYS = 21;       // how far back the usage is read: for each desk's last run and its usual cost
export const USAGE_MAX_AGE_HOURS = 24; // an older reading is no reading
const RECENT_RUNS = 5;
const LIMIT_OVER_UNITS = 100_000;     // so much work after a limit message shows that the limit no longer holds
const LIMIT_GRACE_SECONDS = 900;      // answers already under way when the message came do not show that
const ROUNDING = 1.1;                 // a desk that passes the day's share by less than a tenth still fits
const DAY_MS = 86400000;
const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
const sum = (list) => list.reduce((a, b) => a + b, 0);

// ---------------------------------------------------------------------------------------------------------------
// Settings: the optional block "weekly_allowance" of schedule.json. A setting that is wrong is named in `errors` and its
// default is used; the timetable goes on.

export function parseWeekStart(text) {
  const m = /^\s*([a-z]+)\s+([01]?\d|2[0-3]):([0-5]\d)\s*$/i.exec(String(text ?? ''));
  const weekday = m ? WEEKDAYS.indexOf(m[1].toLowerCase()) : -1;
  return weekday < 0 ? null : { weekday, minute: Number(m[2]) * 60 + Number(m[3]) };
}

export function validateAllowance(raw, desks = Object.keys(MEASURED_COST)) {
  const config = { ...DEFAULT_ALLOWANCE, always: [...DEFAULT_ALLOWANCE.always] };
  const errors = [];
  if (raw === undefined) return { config, errors };
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return { config, errors: ['weekly_allowance must be a block { ... }; the defaults are used'] };
  const wrong = (key, must) => errors.push(`weekly_allowance.${key} must be ${must}; the default is used (${JSON.stringify(DEFAULT_ALLOWANCE[key])})`);
  for (const k of Object.keys(raw)) if (!(k in DEFAULT_ALLOWANCE) && k !== 'note') errors.push(`weekly_allowance.${k} is not a known setting; it is ignored`);
  if (raw.enabled !== undefined) { if (typeof raw.enabled === 'boolean') config.enabled = raw.enabled; else wrong('enabled', 'true or false'); }
  if (raw.units !== undefined) { if (Number.isFinite(raw.units) && raw.units >= 1e6 && raw.units <= 1e10) config.units = raw.units; else wrong('units', 'a number from 1000000 to 10000000000'); }
  if (raw.always !== undefined) {
    if (Array.isArray(raw.always) && raw.always.every((d) => desks.includes(d))) config.always = [...new Set(raw.always)]; else wrong('always', `a list of desks (${desks.join(', ')})`);
  }
  if (raw.week_start !== undefined) { if (parseWeekStart(raw.week_start)) config.week_start = raw.week_start; else wrong('week_start', 'a weekday and a time, like "monday 02:00"'); }
  return { config, errors };
}

// ---------------------------------------------------------------------------------------------------------------
// Time

const formats = new Map();
function local(ms, timeZone) {
  let f = formats.get(timeZone);
  if (!f) {
    f = new Intl.DateTimeFormat('en-GB', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
    formats.set(timeZone, f);
  }
  const p = Object.fromEntries(f.formatToParts(new Date(ms)).map((x) => [x.type, Number(x.value)]));
  return { date: new Date(Date.UTC(p.year, p.month - 1, p.day)).toISOString().slice(0, 10), minute: p.hour * 60 + p.minute, wall: Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second) };
}
// Asked for thousands of times per tick, so remembered per quarter of an hour (no time zone changes its day within one).
const days = new Map();
export function localDay(ms, timeZone) {
  const key = `${timeZone} ${Math.floor(ms / 900000)}`;
  let d = days.get(key);
  if (!d) {
    if (days.size > 20000) days.clear();
    days.set(key, d = local(ms, timeZone).date);
  }
  return d;
}
export const addDays = (date, n) => new Date(Date.parse(`${date}T00:00:00Z`) + n * DAY_MS).toISOString().slice(0, 10);
const dayDiff = (from, to) => Math.round((Date.parse(to) - Date.parse(from)) / DAY_MS);

// The moment (ms) a clock in timeZone shows this date and minute of the day.
export function zonedTime(date, minute, timeZone) {
  const wall = Date.parse(`${date}T00:00:00Z`) + minute * 60000;
  let ms = wall;
  for (let i = 0; i < 2; i++) ms -= local(ms, timeZone).wall - wall;
  return ms;
}

// The subscription week that holds `now` (ms).
export function weekOf(now, { weekStart = DEFAULT_ALLOWANCE.week_start, timeZone = 'Africa/Lagos' } = {}) {
  const { weekday, minute } = parseWeekStart(weekStart) ?? parseWeekStart(DEFAULT_ALLOWANCE.week_start);
  const today = localDay(now, timeZone);
  const back = (new Date(`${today}T00:00:00Z`).getUTCDay() - weekday + 7) % 7;
  let first = addDays(today, -back);
  if (zonedTime(first, minute, timeZone) > now) first = addDays(first, -7);
  return { start: zonedTime(first, minute, timeZone), end: zonedTime(addDays(first, 7), minute, timeZone), first, next: addDays(first, 7), minute };
}

// ---------------------------------------------------------------------------------------------------------------
// The weekly-limit message

// The CLI's own words: "You've hit your weekly limit · resets Dec 21, 2am (Africa/Lagos)", or, in the last day before
// the reset, "... resets 2am (Africa/Lagos)". Returns null when the text is not about a weekly limit; `reset` is null
// when the stated time cannot be understood.
export function parseLimitMessage(text, at, { timeZone = 'Africa/Lagos' } = {}) {
  const t = String(text ?? '');
  if (!/\bhit your (?:[\w-]+ )?weekly (?:[\w-]+ )?limit\b/i.test(t)) return null;
  const m = /\bresets?\s+(?:at\s+|on\s+)?(?:([a-z]{3})[a-z]*\.?\s+(\d{1,2}),?\s+(?:at\s+)?)?(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?(?:\s*\(([^)]+)\))?/i.exec(t);
  if (!m) return { reset: null };
  const [, month, day, hour, min, half, zone] = m;
  if (Number(hour) < 1 || Number(hour) > 12 || Number(min ?? 0) > 59) return { reset: null };
  let tz = zone ?? timeZone;
  try { new Intl.DateTimeFormat('en-GB', { timeZone: tz }); } catch { tz = timeZone; }
  const minute = (Number(hour) % 12 + (half.toLowerCase() === 'p' ? 12 : 0)) * 60 + Number(min ?? 0);
  const today = localDay(at, tz);
  let reset;
  if (month) {
    const mm = MONTHS.indexOf(month.toLowerCase());
    if (mm < 0 || Number(day) < 1 || Number(day) > 31) return { reset: null };
    // No year in the text: the one that puts the reset nearest to the message (a message in December, a reset in January).
    const year = Number(today.slice(0, 4));
    reset = [year - 1, year, year + 1].map((y) => zonedTime(new Date(Date.UTC(y, mm, Number(day))).toISOString().slice(0, 10), minute, tz))
      .sort((a, b) => Math.abs(a - at) - Math.abs(b - at))[0];
  } else {
    // The next time the clock shows it. A message written in the first minutes after that time still means the reset
    // that just passed (a request that was going at that moment), not one a day later.
    reset = zonedTime(today, minute, tz);
    if (at - reset > 10 * 60000) reset = zonedTime(addDays(today, 1), minute, tz);
  }
  return { reset: reset - at > 8 * DAY_MS || at - reset > DAY_MS ? null : reset };
}

// The last moment (seconds) from which on the desks did real work, or -Infinity. usage: a reading's.
function lastWork(usage) {
  let units = 0;
  for (const [t, u] of Object.values(usage ?? {}).flat().sort((a, b) => b[0] - a[0])) if ((units += u) >= LIMIT_OVER_UNITS) return t;
  return -Infinity;
}

// The weekly limit that holds now: { at, reset, text } or null. Messages whose reset has passed (last week's) do not
// count, nor those after which the desks did real work (the limit was lifted early, or the token is another plan's).
export function activeLimit({ limits, usage }, now, opts = {}) {
  let found = null;
  let work = null;
  for (const l of limits ?? []) {
    const at = l.at * 1000;
    const parsed = parseLimitMessage(l.text, at, opts);
    if (!parsed) continue;
    const reset = parsed.reset ?? weekOf(at, opts).end;
    if (reset <= now || at > now + DAY_MS || (found && reset < found.reset)) continue;
    if (l.at + LIMIT_GRACE_SECONDS < (work ??= lastWork(usage))) continue;
    found = { at, reset, text: l.text };
  }
  return found;
}

// ---------------------------------------------------------------------------------------------------------------
// The meter. A reading (usage-scan.mjs) is { usage: { desk: [[second, units], ...] }, limits: [{ desk, at, text }], since }.

export function weekUsage(reading, week, timeZone) {
  const out = { total: 0, byDay: {}, byDesk: {} };
  for (const [desk, rows] of Object.entries(reading.usage)) {
    for (const [t, units] of rows) {
      if (t * 1000 < week.start || t * 1000 >= week.end) continue;
      const day = localDay(t * 1000, timeZone);
      out.total += units;
      out.byDay[day] = (out.byDay[day] ?? 0) + units;
      (out.byDesk[desk] ??= {})[day] = (out.byDesk[desk][day] ?? 0) + units;
    }
  }
  return out;
}

// Under this a run did nothing worth counting (sign-in refused, limit already reached, stopped at once).
const realRun = (desk) => 0.1 * (MEASURED_COST[desk] ?? 1_000_000);

// A desk's runs, oldest first: { start (ms), date, units, real, limited }. claims: [{ date, at (ms) }], the desk's starts written
// down by the scheduler; usage belongs to the last start before it, also after midnight. Usage before the first known
// start is taken day by day. A run is real when it used something and did not end on a limit (no work after the message);
// limited: 'weekly' or 'other' (the plan's 5-hour session limit) when it did, else null.
export function deskRuns(desk, reading, claims, timeZone) {
  const starts = [...claims].sort((a, b) => a.at - b.at);
  const runs = new Map(starts.map((c) => [c.at, { start: c.at, date: c.date, units: 0, rows: [] }]));
  const runAt = (ms) => {
    const c = starts.findLast((s) => s.at < ms);
    if (c) return runs.get(c.at);
    const date = localDay(ms, timeZone);
    if (!runs.has(date)) runs.set(date, { start: ms, date, units: 0, rows: [] });
    return runs.get(date);
  };
  for (const [t, units] of reading.usage[desk] ?? []) {
    const r = runAt((t + 300) * 1000); // the end of the reading's five minutes
    r.units += units; r.rows.push([t, units]);
  }
  for (const l of reading.limits) if (l.desk === desk) { const r = runAt(l.at * 1000); if (l.at >= (r.limitAt ?? 0)) { r.limitAt = l.at; r.limitText = l.text; } }
  return [...runs.values()].sort((a, b) => a.start - b.start).map(({ start, date, units, rows, limitAt, limitText }) => {
    const endedOnLimit = limitAt !== undefined && sum(rows.filter(([t]) => t > limitAt).map(([, u]) => u)) < realRun(desk);
    return { start, date, units, real: units >= realRun(desk) && !endedOnLimit, limited: endedOnLimit ? (parseLimitMessage(limitText, limitAt * 1000, { timeZone }) ? 'weekly' : 'other') : null };
  });
}

// The run with which a desk last had its turn, or null. A real run is a turn, and so is one that spent at least half of
// the desk's usual cost before a limit ended it. A run that did less keeps the desk's place for one more try; the second
// in a row counts as its turn, or a desk that cannot finish would be first in line for ever and the others would starve.
// A run that the weekly limit ended is never the desk's own failure: its place is kept.
export function lastTurn(runs, cost) {
  let turn = null; let missed = 0;
  for (const r of runs) {
    if (r.real || r.units >= cost / 2 || (r.limited !== 'weekly' && ++missed === 2)) { turn = r; missed = 0; }
  }
  return turn;
}

const median = (list) => { const s = [...list].sort((a, b) => a - b); const m = Math.floor(s.length / 2); return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2; };
// What a run of this desk usually costs: the median of its last real runs; with fewer than three, the measured figure
// counts as one more, so one unusual day does not set it.
export function typicalCost(desk, runs) {
  const recent = runs.filter((r) => r.real).slice(-RECENT_RUNS).map((r) => r.units);
  const measured = MEASURED_COST[desk] ?? median(Object.values(MEASURED_COST));
  return median(recent.length < 3 ? [...recent, measured] : recent);
}

// ---------------------------------------------------------------------------------------------------------------
// The day's plan

// What one later day needs at least: its always-desks, or without any the cheapest desk, so that no day is empty.
function neededPerDay({ always, enabled, costs }) {
  const daily = enabled.filter((d) => always.includes(d));
  if (daily.length > 0) return sum(daily.map((d) => costs[d]));
  return enabled.length > 0 ? Math.min(...enabled.map((d) => costs[d])) : 0;
}

// enabled: the desks switched on. candidates: those that can still start today, in timetable order. started: Map desk ->
// units, for the desks already started today. kept: desks planned earlier today, which stay planned. usedBefore: units of
// this week gone before today. lastRun: desk -> { at (ms), date } of its last turn (missing = never). Returns { share,
// keep, planned, held }: the day's share, what is kept aside for the later days, and the desks.
export function planDay({ date, week, units, always, enabled, candidates, started = new Map(), kept = [], usedBefore, costs, lastRun, maxDesks = Infinity }) {
  const daysLeft = Math.max(1, dayDiff(date, week.next));
  const left = units - usedBefore;
  const share = Math.max(0, left) / daysLeft;
  const keep = neededPerDay({ always, enabled, costs }) * (daysLeft - 1);
  const planned = [...started.keys()];
  let today = sum([...started.values()]);
  const add = (desk) => { planned.push(desk); today += costs[desk]; };
  for (const d of candidates) if (always.includes(d) && planned.length < maxDesks) add(d);
  for (const d of candidates) if (kept.includes(d) && !planned.includes(d) && planned.length < maxDesks) add(d);
  // The desks that take turns, longest waiting first; the timetable's order among equals.
  const line = candidates.filter((d) => !planned.includes(d) && !always.includes(d))
    .sort((a, b) => (lastRun[a]?.at ?? 0) - (lastRun[b]?.at ?? 0) || candidates.indexOf(a) - candidates.indexOf(b));
  let turnTaken = planned.some((d) => !always.includes(d) && (!started.has(d) || started.get(d) >= realRun(d)));
  let passedOver = false;
  for (const desk of line) {
    const after = today + costs[desk];
    // Behind a desk that has to wait, only one that did not run yesterday may take what is left of the day's share: a
    // small desk must not run every day while a big one waits.
    const rested = !lastRun[desk] || lastRun[desk].date < addDays(date, -1);
    const fits = after <= share * ROUNDING && (!passedOver || rested);
    if (planned.length < maxDesks && after <= left - keep && (fits || !turnTaken)) { add(desk); turnTaken = true; } else passedOver = true;
  }
  return { share, keep, planned, held: candidates.filter((d) => !planned.includes(d)) };
}

// Whether the week's allowance is gone for a planned desk that is about to start. Small overruns of other desks do not
// matter: a desk is held back only when less than half of what it needs is left. An always-desk is never held back: the
// allowance is only our estimate, and Claude itself says when its limit is reached.
function gone({ desk, plan, always, used, runningStill, waiting }) {
  if (always.includes(desk)) return false;
  const left = plan.units - used - runningStill;
  const others = sum(waiting.filter((d) => always.includes(d)).map((d) => plan.costs[d]));
  return left - plan.keep - others < plan.costs[desk] / 2;
}

// One look at everything, for the scheduler's tick.
//   config        the checked weekly_allowance block
//   desks         the desks switched on, in timetable order: [{ desk, minute (of the day) }]
//   reading       the last usage reading ({ at (ms), since, usage, limits }) or null
//   claims        desk -> [{ date, at (ms) }]: every start written down; running: Set of desks working now
//   settled       Set of desks whose last run had ended before the reading was taken: its use is known
//   canStart      desks that can still start today (switched on, not started, not too late)
//   plan          today's saved plan or null
// Returns { open: true, why } when nothing may be held back (usage unreadable), else { open: false, allowed: Set of
// desks that may start by the timetable, plan, isNew (first plan of the day), remade (desks that did nothing, for which
// the plan was made again now), probe (the desk that tries during a weekly limit), limit, week, used, usedToday }.
export function decide({ now, config, timeZone, desks, reading, claims = {}, running = new Set(), settled = new Set(), canStart, plan = null, maxDesks = Infinity }) {
  if (!reading || now - reading.at > USAGE_MAX_AGE_HOURS * 3600000) return { open: true, why: reading ? 'the last usage reading is too old' : 'the usage could not be read' };
  const enabled = desks.map((d) => d.desk);
  const opts = { weekStart: config.week_start, timeZone };
  const week = weekOf(now, opts);
  const date = localDay(now, timeZone);
  const used = weekUsage(reading, week, timeZone);
  const limit = activeLimit(reading, now, opts);
  // On the day of the reset, the hours before it still belong to the old week: they get a plan of their own ("~").
  const beforeReset = date === week.next;
  const key = beforeReset ? `${date}~` : date;
  const settings = JSON.stringify([config.units, config.always, config.week_start, enabled]);
  const runs = Object.fromEntries(enabled.map((d) => [d, deskRuns(d, reading, claims[d] ?? [], timeZone)]));
  const claimOf = (d) => (claims[d] ?? []).reduce((a, c) => (!a || c.at > a.at ? c : a), null);
  // What a desk working now will probably still use.
  const stillToUse = (d, cost) => (running.has(d) ? Math.max(0, cost - (runs[d]?.at(-1)?.start === claimOf(d)?.at ? runs[d].at(-1).units : 0)) : 0);

  // Desks started today whose run ended without doing anything (its folders refused, the website down, a crash). Not a
  // run that a limit stopped: the next desk would meet the same limit.
  const idle = enabled.filter((d) => {
    const c = claimOf(d);
    const r = c?.date === date && settled.has(d) && !running.has(d) ? runs[d].find((x) => x.start === c.at) : null;
    return r && r.units < realRun(d) && !r.limited;
  });
  const isNew = plan?.key !== key || plan.settings !== settings;
  const remade = isNew ? [] : idle.filter((d) => plan.planned.includes(d) && !(plan.idle ?? []).includes(d));
  if (isNew || remade.length > 0) {
    const costs = {}; const lastRun = {}; const started = new Map(); let mine = 0; let earlier = 0;
    for (const d of enabled) {
      // Usual costs come from whole, finished runs: not the one going now, nor one cut off by the start of the reading.
      costs[d] = typicalCost(d, runs[d].filter((r) => r.date > localDay(reading.since * 1000, timeZone) && !(running.has(d) && r === runs[d].at(-1))));
      const c = claimOf(d);
      const r = running.has(d) && c ? { start: c.at, date: c.date } : lastTurn(runs[d], costs[d]);
      if (r) lastRun[d] = { at: r.start, date: r.date };
      if (c?.date === date) {
        const soFar = runs[d].find((x) => x.start === c.at)?.units ?? 0;
        started.set(d, soFar + stillToUse(d, costs[d]));
        mine += soFar;
      } else earlier += stillToUse(d, costs[d]);
    }
    const usedBefore = Math.max(0, used.total - mine) + earlier;
    const candidates = canStart.filter((d) => !started.has(d) && (!beforeReset || desks.find((x) => x.desk === d).minute < week.minute));
    plan = { key, date, settings, made_at: new Date(now).toISOString(), units: config.units, used_before: Math.round(usedBefore), costs, idle, blocked: {},
      ...planDay({ date, week, units: config.units, always: config.always, enabled, candidates, started, kept: isNew ? [] : plan.planned, usedBefore, costs, lastRun, maxDesks }) };
    plan.last_turn = Object.fromEntries(plan.held.map((d) => [d, lastRun[d]?.date ?? null]));
  }
  // Planned desks that have not started: held back only by the weekly limit or an allowance that is really gone. During a
  // weekly limit the day's first always-desk (without any: the first planned desk) may still start, once like every day.
  const waiting = plan.planned.filter((d) => canStart.includes(d));
  const runningStill = sum([...running].map((d) => stillToUse(d, plan.costs[d] ?? 0)));
  const blocked = { ...plan.blocked };
  // One that ended today without even reaching Claude (its folders refused, a crash) tested nothing: the next one tries.
  const canTry = plan.planned.filter((d) => !idle.includes(d));
  const probe = limit ? canTry.find((d) => config.always.includes(d)) ?? canTry[0] ?? null : null;
  for (const d of waiting) {
    if (limit && d !== probe) blocked[d] = 'limit';
    else if (limit) delete blocked[d];
    else if (gone({ desk: d, plan, always: config.always, used: used.total, runningStill, waiting: waiting.filter((x) => x !== d) })) blocked[d] = 'allowance';
    else delete blocked[d];
  }
  return { open: false, allowed: new Set(waiting.filter((d) => !blocked[d])), plan: { ...plan, blocked }, isNew, remade, probe, limit, week, used: used.total, usedToday: used.byDay[date] ?? 0 };
}
