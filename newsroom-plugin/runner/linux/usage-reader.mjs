// usage-reader.mjs - runs usage-scan.mjs as the AI stage user and keeps the result for the weekly allowance in root's own
// state folder. Used by scheduler.mjs (when no AI stage is working) and by newsroom-run.mjs (after each AI stage). The
// caller holds the stage user's turn (withStageLock): nothing else may run as that user meanwhile.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { HISTORY_DAYS } from './allowance.mjs';

export const USAGE_SCAN = path.join(path.dirname(fileURLToPath(import.meta.url)), 'usage-scan.mjs');
// Set by the scheduler for the runs it starts while the weekly allowance is on: the run then reads the usage after
// each AI stage. Without it a run is exactly as before.
export const USAGE_METER_ENV = 'NM_USAGE_METER';

export const usageFile = (dataRoot) => path.join(dataRoot, 'state', 'usage.json');
export const limitsSeenFile = (dataRoot) => path.join(dataRoot, 'state', 'limits-seen.json');
export const planFile = (dataRoot) => path.join(dataRoot, 'state', 'allowance-plan.json');

function save(file, data) {
  fs.mkdirSync(path.dirname(file), { recursive: true, mode: 0o700 });
  const tmp = `${file}.${process.pid}.tmp`;
  fs.writeFileSync(tmp, JSON.stringify(data) + '\n', { mode: 0o600 });
  fs.renameSync(tmp, file);
}
function load(file) { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; } }

// The scan's answer is data from another user: only numbers and short plain texts are taken from it.
function checked(r) {
  const n = (v) => Number.isFinite(v) && v >= 0;
  if (r?.v !== 1 || !n(r.since) || typeof r.usage !== 'object' || !r.usage || !Array.isArray(r.limits)) return null;
  const usage = {};
  for (const [desk, rows] of Object.entries(r.usage)) {
    if (!/^[a-z-]{1,30}$/.test(desk) || !Array.isArray(rows) || !rows.every((x) => Array.isArray(x) && n(x[0]) && n(x[1]))) return null;
    usage[desk] = rows.map(([t, u]) => [t, u]);
  }
  const limits = r.limits.filter((l) => n(l?.at) && typeof l.text === 'string' && /^[a-z-]{1,30}$/.test(l.desk))
    .map((l) => ({ desk: l.desk, at: l.at, text: l.text.replace(/[\u0000-\u001f\u007f]+/g, ' ').slice(0, 200) }));
  return { since: r.since, usage, limits, failed: n(r.failed) ? r.failed : 0 };
}

// The AI steps that the runner itself saw end on a limit, as [first second, last second]. The session records belong to the
// AI stage user, who reads web pages all day: a limit message in them holds the desks back only when it falls inside such
// a step, so a made-up one cannot silence the newsroom. Kept in root's state folder, written from Claude Code's own output
// (stage-output.mjs testPlanLimit, never the model's text).
const LIMIT_SEEN_SLACK = 60;
const MAX_LIMITS_SEEN = 200;
function limitsSeen(dataRoot) {
  const all = load(limitsSeenFile(dataRoot));
  return Array.isArray(all) ? all.filter((s) => Array.isArray(s) && Number.isFinite(s[0]) && Number.isFinite(s[1])) : [];
}
export function noteLimit(dataRoot, from, to = Date.now()) {
  save(limitsSeenFile(dataRoot), [...limitsSeen(dataRoot), [Math.floor(from / 1000), Math.ceil(to / 1000)]].slice(-MAX_LIMITS_SEEN));
}

// Reads the usage and saves it. Throws when it cannot be read.
export async function readUsage({ dataRoot, ids = null, exec, node = process.execPath, env, now = Date.now(), timeoutMs = 60000, signal }) {
  const since = Math.floor(now / 86400000 - HISTORY_DAYS) * 86400;
  const r = await exec(node, [USAGE_SCAN, path.join(dataRoot, 'stage-home'), dataRoot, String(since)],
    { env, cwd: dataRoot, ...(ids ? { uid: ids.stageUid, gid: ids.gid } : {}), umask: 0o077, timeoutMs, signal, kind: 'probe', step: 'usage' });
  let got = null;
  try { got = checked(JSON.parse(String(r.out).split('\n').find((l) => l.startsWith('{"v":')))); } catch { /* not an answer */ }
  if (r.code !== 0 || !got) throw new Error(String(r.out || `exit ${r.code}`).replace(/[\u0000-\u001f\u007f]+/g, ' ').trim().slice(0, 200));
  const seen = limitsSeen(dataRoot);
  got.limits = got.limits.filter((l) => seen.some(([a, b]) => l.at >= a - LIMIT_SEEN_SLACK && l.at <= b + LIMIT_SEEN_SLACK));
  const reading = { at: now, ...got };
  save(usageFile(dataRoot), reading);
  return reading;
}

export function loadReading(dataRoot) {
  const r = load(usageFile(dataRoot));
  const ok = checked({ v: 1, ...r });
  return ok && Number.isFinite(r.at) ? { at: r.at, ...ok } : null;
}

// The day plans of the last week, by key (allowance.mjs decide): today's survives a restart; yesterday's tells the health
// watch which desks were meant to run.
export function loadPlans(dataRoot) {
  const p = load(planFile(dataRoot));
  return p && typeof p === 'object' && !Array.isArray(p)
    ? Object.fromEntries(Object.entries(p).filter(([k, v]) => v?.key === k && Array.isArray(v.planned) && Array.isArray(v.held) && v.costs && v.blocked)) : {};
}
export function savePlan(dataRoot, plans, plan) {
  const all = { ...plans, [plan.key]: plan };
  const out = Object.fromEntries(Object.keys(all).sort().slice(-8).map((k) => [k, all[k]]));
  save(planFile(dataRoot), out);
  return out;
}
