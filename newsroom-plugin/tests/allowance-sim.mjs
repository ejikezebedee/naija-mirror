// Plays weeks of the newsroom with the real decisions (allowance.mjs decide, scheduler.mjs due) and made-up runs: each
// run spends its measured median (or a varied amount) evenly over three hours. SIMULATION: no Claude, no server, no real
// clock. Used by allowance.test.mjs; run by hand it prints the day-by-day tables:
//   node newsroom-plugin/tests/allowance-sim.mjs
import { validateAllowance, decide, MEASURED_COST, weekOf, localDay, addDays } from '../runner/linux/allowance.mjs';
import { DEFAULT_SCHEDULE, validateSchedule, due, canStartToday } from '../runner/linux/scheduler.mjs';

export const TZ = 'Africa/Lagos';
export const lagos = (s) => Date.parse(`${s}:00+01:00`);
const M = 1e6;
const STEP = 15 * 60000;
const RUN_MS = 3 * 3600000;
// Rough stories per run (measured until 2026-12-21; the middle of each range).
export const STORIES = { main: 18, nigeria: 6.5, americas: 7, africa: 5.5, 'europe-mideast': 5, oceania: 5, accountability: 5, asia: 4, science: 4, igbo: 3 };

export const allDesks = validateSchedule({ ...DEFAULT_SCHEDULE, max_starts_per_day: 10, desks: DEFAULT_SCHEDULE.desks.map((d) => ({ ...d, enabled: true })) }).schedule;

// history: [{ desk, at: 'YYYY-MM-DDTHH:MM' (Lagos), units }] of runs before the start; cost(desk, now) = what a run really
// uses (0 = it fails at once); limits(now) = limit messages seen by then; cutBy(desk, now) = the limit message on which a
// run that started then ends, or null.
export function simulate({ start, days, history = [], cost = (d) => MEASURED_COST[d], allowance, schedule = allDesks, limits = () => [], cutBy = () => null, restart = false }) {
  const config = validateAllowance(allowance).config;
  const from = lagos(start);
  const reading = { since: Math.floor(from / 1000) - 21 * 86400, usage: {}, limits: [] };
  const own = [];
  const claims = {}; const running = new Map(); const log = [];
  const spend = (desk, ms, units) => (reading.usage[desk] ??= []).push([Math.floor(ms / 300000) * 300, units]);
  for (const h of history) { const at = lagos(h.at); (claims[h.desk] ??= []).push({ date: h.at.slice(0, 10), at }); spend(h.desk, at + 600000, h.units ?? MEASURED_COST[h.desk]); }
  let plans = {};
  const perDay = {}; const planned = {};
  for (let now = from; now < from + days * 86400000; now += STEP) {
    for (const [desk, r] of running) {
      const takes = r.units > 0 ? RUN_MS : STEP;
      if (r.units > 0) spend(desk, now, (r.units * STEP) / RUN_MS);
      if (now - r.at < takes) continue;
      running.delete(desk);
      if (r.cut) own.push({ desk, at: Math.floor(now / 1000) + 299, text: r.cut });
    }
    const date = localDay(now, TZ);
    perDay[date] ??= [];
    const claimed = new Set(Object.entries(claims).filter(([, l]) => l.some((c) => c.date === date)).map(([d]) => d));
    reading.limits = [...limits(now), ...own];
    const d = decide({ now, config, timeZone: TZ, desks: schedule.desks.filter((x) => x.enabled).sort((a, b) => a.minute - b.minute), reading: { ...reading, at: now }, claims,
      running: new Set(running.keys()), canStart: canStartToday({ schedule, now: new Date(now), claimed }), settled: new Set([...claimed].filter((x) => !running.has(x))), plan: Object.values(plans).at(-1) ?? null, maxDesks: schedule.max_starts_per_day });
    if (d.isNew || d.remade.length > 0) { log.push({ now, plan: d.plan }); (planned[date] = d.plan); }
    plans = { [d.plan.key]: restart ? JSON.parse(JSON.stringify(d.plan)) : d.plan };
    for (const desk of due({ schedule, now: new Date(now), claimed, running: new Set(running.keys()), startsToday: claimed.size, allowed: d.allowed })) {
      (claims[desk] ??= []).push({ date, at: now });
      running.set(desk, { at: now, units: cost(desk, now), cut: cutBy(desk, now) });
      perDay[date].push(desk);
    }
  }
  // Every run's whole use, by the week it was started in.
  const weeks = {};
  for (const [desk, rows] of Object.entries(reading.usage)) for (const [t, u] of rows) { const w = weekOf(t * 1000, { timeZone: TZ }).first; weeks[w] = (weeks[w] ?? 0) + u; }
  return { perDay, planned, weeks, log, reading, claims };
}

export const mondayAll = ['main', 'nigeria', 'igbo', 'africa', 'europe-mideast', 'oceania', 'asia', 'science'];
// The real situation: 32.3M used on Monday 21 December by the eight desks that ran; the other two last ran on the 17th.
export function realHistory() {
  const listed = mondayAll.reduce((a, d) => a + MEASURED_COST[d], 0);
  const at = Object.fromEntries(DEFAULT_SCHEDULE.desks.map((d) => [d.desk, d.at]));
  return [
    ...['americas', 'accountability'].map((desk) => ({ desk, at: `2026-12-17T${at[desk]}` })),
    ...mondayAll.map((desk) => ({ desk, at: `2026-12-21T${at[desk]}`, units: MEASURED_COST[desk] * (32.3 * M / listed) })),
  ];
}

export function table(sim, from, days) {
  const lines = ['| Day | Units (M) | Week so far (M) | Desks | Stories, about |', '|---|---|---|---|---|'];
  let total = 0;
  for (const [desk, rows] of Object.entries(sim.reading.usage)) for (const [t, u] of rows) { const d = localDay(t * 1000, TZ); if (d < from && d >= weekOf(lagos(`${from}T12:00`), { timeZone: TZ }).first && desk) total += u; }
  for (let i = 0; i < days; i++) {
    const date = addDays(from, i);
    const desks = sim.perDay[date] ?? [];
    const units = desks.reduce((a, d) => a + MEASURED_COST[d], 0);
    if (weekOf(lagos(`${date}T12:00`), { timeZone: TZ }).first === date) total = 0;
    total += units;
    const day = new Date(`${date}T00:00:00Z`).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' });
    lines.push(`| ${day} | ${(units / M).toFixed(1)} | ${(total / M).toFixed(1)} | ${desks.join(', ')} | ${Math.round(desks.reduce((a, d) => a + STORIES[d], 0))} |`);
  }
  return lines.join('\n');
}

if (process.argv[1] && /allowance-sim\.mjs$/.test(process.argv[1])) {
  const a = simulate({ start: '2026-12-28T00:00', days: 28 });
  const b = simulate({ start: '2026-12-22T00:00', days: 34, history: realHistory() });
  process.stdout.write(`(a) from a fresh Monday, four weeks\n${table(a, '2026-12-28', 28)}\n\n(b) from the real situation, Tuesday 22 December to Sunday 27 December (32.3M used on Monday)\n${table(b, '2026-12-22', 6)}\n\nweeks (a): ${JSON.stringify(a.weeks)}\nweeks (b): ${JSON.stringify(b.weeks)}\n`);
}
