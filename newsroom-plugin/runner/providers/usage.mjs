// usage.mjs - what the AI stages used (tokens and, for a provider that bills, money), and the caps on it per run and
// per day (owner's list of 2026-12-14: "per-run and per-day cost and token caps"). See docs/newsroom/AI-PROVIDERS.md.
//
// Every stage prints one JSON result (`claude -p --output-format json`, or the runner's own agent loop for the other
// providers, which prints the same shape). Its `usage` and `total_cost_usd` are added up here: for the run in memory,
// for the day in a small file of root's own (state/usage/<date>.json), shared by every desk. The AI stages of all desks
// take turns (newsroom-run.mjs withStageLock), so two desks never add to it at the same moment.
//
// Claude Code with the owner's subscription is not billed per token, so its `total_cost_usd` is only the price the
// same use would have had; it is recorded but never counted as money spent unless the owner sets a money cap.
import fs from 'node:fs';
import path from 'node:path';
import { splitStageOutput } from '../linux/stage-output.mjs';

const NOFOLLOW = fs.constants.O_NOFOLLOW ?? 0;
const num = (v) => (typeof v === 'number' && Number.isFinite(v) && v >= 0 ? v : 0);

// The tokens and money one stage's output reports, or zeros when it reports none (a crash, a stopped stage). A stage
// that says its counts are incomplete (usage_incomplete) is not "reported": its counts are only a lower bound.
export function usageFromOutput(output) {
  const { result } = splitStageOutput(output);
  const u = result?.usage ?? {};
  const input = num(u.input_tokens) + num(u.cache_creation_input_tokens) + num(u.cache_read_input_tokens);
  const out = num(u.output_tokens);
  return { input, output: out, tokens: input + out, usd: num(result?.total_cost_usd), reported: !!result?.usage && !result?.usage_incomplete, estimated: !!result?.usage_estimated };
}

export const emptyUsage = () => ({ input: 0, output: 0, tokens: 0, usd: 0, stages: 0 });
export function addUsage(total, u) {
  return { input: total.input + u.input, output: total.output + u.output, tokens: total.tokens + u.tokens, usd: total.usd + u.usd, stages: (total.stages ?? 0) + 1 };
}

export const ledgerFile = (dataRoot, date) => path.join(dataRoot, 'state', 'usage', `${date}.json`);

// The day's total so far (all desks). A file that is missing or unreadable counts as nothing used, except that a file
// that exists but cannot be read safely is reported (the caller stops: an unknown total is not under the cap).
export function readDay(dataRoot, date) {
  const file = ledgerFile(dataRoot, date);
  // The folders first, up to the data folder: below a plain file, Linux answers ENOTDIR and Windows ENOENT, so without
  // this a usage "folder" (or state folder) that is not one would read as an empty day on Windows only (found by the
  // Linux CI run of PR 77; review round 3). The first folder that exists must be a folder.
  const top = path.resolve(dataRoot);
  for (let d = path.dirname(file); ; d = path.dirname(d)) {
    let st = null;
    try { st = fs.lstatSync(d); } catch (e) {
      // ENOENT (Windows) or ENOTDIR (Linux): this folder is missing or below a plain file; look further up.
      if (e.code !== 'ENOENT' && e.code !== 'ENOTDIR') return { usage: null, problem: `the day's usage record ${file} cannot be read (${e.code ?? e.message})` };
    }
    if (st) {
      if (!st.isDirectory()) return { usage: null, problem: `the day's usage record cannot be read (${d} is not a folder)` };
      break;
    }
    if (path.resolve(d) === top || path.dirname(d) === d) break;
  }
  let fd;
  try {
    const st = fs.lstatSync(file);
    if (!st.isFile() || st.size > 256 * 1024) return { usage: null, problem: `${file} is not a plain file of the runner's` };
    fd = fs.openSync(file, fs.constants.O_RDONLY | NOFOLLOW);
    const data = JSON.parse(fs.readFileSync(fd, 'utf8'));
    return { usage: { ...emptyUsage(), ...data.total }, data, problem: null };
  } catch (e) {
    if (e.code === 'ENOENT') return { usage: emptyUsage(), data: null, problem: null };
    return { usage: null, problem: `the day's usage record ${file} cannot be read (${e.code ?? e.message})` };
  } finally { if (fd !== undefined) fs.closeSync(fd); }
}

// Adds one stage's use to the day's record: written to a new file and renamed into place (never through a link).
export function recordDay(dataRoot, date, desk, provider, u) {
  const file = ledgerFile(dataRoot, date);
  const dir = path.dirname(file);
  try { fs.lstatSync(dir); } catch { fs.mkdirSync(dir, { recursive: true, mode: 0o700 }); }
  if (!fs.lstatSync(dir).isDirectory()) throw new Error(`${dir} is not a folder`);
  const { usage, data: old, problem } = readDay(dataRoot, date);
  if (problem) throw new Error(problem);
  const data = { date, total: emptyUsage(), by_desk: {}, by_provider: {}, ...(old && typeof old === 'object' ? old : {}) };
  data.total = addUsage(usage, u);
  data.by_desk[desk] = addUsage({ ...emptyUsage(), ...data.by_desk[desk] }, u);
  data.by_provider[provider] = addUsage({ ...emptyUsage(), ...data.by_provider[provider] }, u);
  const tmp = `${file}.${process.pid}.tmp`;
  try { fs.unlinkSync(tmp); } catch { /* none */ }
  const fd = fs.openSync(tmp, fs.constants.O_WRONLY | fs.constants.O_CREAT | fs.constants.O_EXCL | NOFOLLOW, 0o600);
  try { fs.writeSync(fd, JSON.stringify(data, null, 2) + '\n'); } finally { fs.closeSync(fd); }
  fs.renameSync(tmp, file);
  return data.total;
}

// The first cap that is reached, as a sentence for the owner, or null. Money is counted only when the owner set a money
// cap (a subscription's notional price is not spending).
export function capReached(caps, run, day) {
  if (!caps) return null;
  const fmt = (n) => Math.round(n).toLocaleString('en-GB');
  if (caps.run_tokens && run.tokens >= caps.run_tokens) return `the run's token cap is reached (${fmt(run.tokens)} of ${fmt(caps.run_tokens)} tokens)`;
  if (caps.day_tokens && day.tokens >= caps.day_tokens) return `the day's token cap is reached (${fmt(day.tokens)} of ${fmt(caps.day_tokens)} tokens, all desks)`;
  if (caps.run_usd && run.usd >= caps.run_usd) return `the run's money cap is reached ($${run.usd.toFixed(2)} of $${caps.run_usd.toFixed(2)})`;
  if (caps.day_usd && day.usd >= caps.day_usd) return `the day's money cap is reached ($${day.usd.toFixed(2)} of $${caps.day_usd.toFixed(2)}, all desks)`;
  return null;
}

// What one more stage may still use before a cap is reached (null = no cap of that kind). The runner's own agent loop
// stops inside a stage when it reaches this; Claude Code cannot be stopped inside a stage this way, so for it the caps
// are checked between stages.
export function remaining(caps, run, day) {
  const left = (cap, used) => (cap ? Math.max(0, cap - used) : null);
  const min = (a, b) => (a === null ? b : b === null ? a : Math.min(a, b));
  return {
    tokens: min(left(caps?.run_tokens, run.tokens), left(caps?.day_tokens, day.tokens)),
    usd: min(left(caps?.run_usd, run.usd), left(caps?.day_usd, day.usd)),
  };
}

export const hasCaps = (caps) => !!caps && Object.values(caps).some((v) => v !== null && v !== undefined);
