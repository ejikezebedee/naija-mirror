// usage-scan.mjs - reads how much of the owner's Claude plan the newsroom used, from Claude Code's own session records
// (<data>/stage-home/.claude/projects/**/*.jsonl). For the weekly allowance (allowance.mjs, docs/newsroom/SERVER-RUNNER.md).
//
//   node usage-scan.mjs <stage home> <data root> <since, epoch seconds>
//
// Runs as the AI stage user: its home is closed to everybody else (mode 700), also to the container's root, which has no
// right to pass over file permissions. So it holds the stage user's turn while it runs (withStageLock) and gets no key.
// It prints one JSON line with counts only, never any text of a session except the CLI's own "You've hit your ... limit".
//
// Cheap on purpose: what a file held is kept in <stage home>/.newsroom-usage-cache.json by size and time of change, so an
// unchanged file is only looked up, not read again; files last changed before <since> are not read at all.
import fs from 'node:fs';
import path from 'node:path';
import readline from 'node:readline';

export const BUCKET_SECONDS = 300;
export const CACHE_FILE = '.newsroom-usage-cache.json';
const CACHE_VERSION = 1;
const MAX_LIMITS = 500;
const DESK_NAMES = ['main', 'africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo', 'oceania', 'science', 'accountability'];

const count = (v) => (Number.isFinite(v) && v > 0 ? v : 0);
// Our own estimate of what a message costs of the plan (Anthropic does not publish its meter): cached input counts a
// tenth, output five times.
export function unitsOf(usage) {
  if (!usage || typeof usage !== 'object') return 0;
  return count(usage.input_tokens) + count(usage.cache_creation_input_tokens) + 0.1 * count(usage.cache_read_input_tokens) + 5 * count(usage.output_tokens);
}

// Claude Code names a session folder after the working folder, with everything but letters and digits turned into "-".
export const folderName = (dir) => String(dir).replace(/[^A-Za-z0-9]/g, '-');
export function deskFolders(dataRoot) {
  return new Map(DESK_NAMES.map((d) => [folderName(path.join(dataRoot, 'desks', ...(d === 'main' ? ['main'] : ['beats', d]))), d]));
}

const messageText = (m) => (typeof m?.content === 'string' ? m.content : (Array.isArray(m?.content) ? m.content : []).map((c) => (typeof c?.text === 'string' ? c.text : '')).join(' '));

// One line of a session record: { row: [message id, second, units] }, { limit: [second, text] } or null. A line that is
// not (yet) whole JSON is skipped: the last line of a file being written is often half there. Only the CLI's own error
// messages count as a limit, never a story or a page that quotes one.
export function readLine(line) {
  if (!line.includes('"assistant"') || !(line.includes('"usage"') || line.includes('"isApiErrorMessage"'))) return null;
  let d;
  try { d = JSON.parse(line); } catch { return null; }
  if (d?.type !== 'assistant' || !d.message || typeof d.message !== 'object') return null;
  const ms = Date.parse(d.timestamp);
  if (Number.isNaN(ms)) return null;
  const at = Math.floor(ms / 1000);
  if (d.isApiErrorMessage === true) {
    const text = messageText(d.message).replace(/[\u0000-\u001f\u007f]+/g, ' ').trim().slice(0, 200);
    return (d.error === undefined || d.error === 'rate_limit') && /\blimit\b/i.test(text) ? { limit: [at, text] } : null;
  }
  const units = unitsOf(d.message.usage);
  return units > 0 && typeof d.message.id === 'string' ? { row: [d.message.id, at, units] } : null;
}

async function readFile(file) {
  const rows = new Map(); const limits = [];
  const lines = readline.createInterface({ input: fs.createReadStream(file, { encoding: 'utf8' }), crlfDelay: Infinity });
  for await (const line of lines) {
    const got = readLine(line);
    if (got?.limit) limits.push(got.limit);
    else if (got?.row) keep(rows, got.row);
  }
  return { rows: [...rows.values()], limits };
}

// The same message is written on several lines (one per part of the answer): counted once, at its first time, with the
// largest figure seen.
function keep(rows, [id, at, units]) {
  const old = rows.get(id);
  if (old) { old[1] = Math.min(old[1], at); old[2] = Math.max(old[2], units); } else rows.set(id, [id, at, units]);
}

// A file's cache entry is used only when it is whole: a damaged one is read again, it must not spoil every later reading.
const number = (v) => Number.isFinite(v) && v >= 0;
const whole = (f) => Array.isArray(f.rows) && f.rows.every((r) => Array.isArray(r) && typeof r[0] === 'string' && number(r[1]) && number(r[2]))
  && Array.isArray(f.limits) && f.limits.every((l) => Array.isArray(l) && number(l[0]) && typeof l[1] === 'string');

function listFiles(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const f = path.join(dir, e.name);
    if (e.isDirectory()) { try { listFiles(f, out); } catch (err) { if (err.code !== 'ENOENT') throw err; } } else if (e.isFile() && e.name.endsWith('.jsonl')) out.push(f);
  }
  return out;
}

export async function scan({ stageHome, dataRoot, since, cacheFile = path.join(stageHome, CACHE_FILE) }) {
  const projects = path.join(stageHome, '.claude', 'projects');
  fs.readdirSync(stageHome); // a home that is missing or closed is an error; one without sessions is simply 0
  let files = [];
  try { files = listFiles(projects); } catch (e) { if (e.code !== 'ENOENT') throw e; }
  let old = {};
  try { const c = JSON.parse(fs.readFileSync(cacheFile, 'utf8')); if (c?.version === CACHE_VERSION && c.files) old = c.files; } catch { /* first time */ }
  const save = (all) => {
    try {
      const tmp = `${cacheFile}.${process.pid}.tmp`;
      fs.writeFileSync(tmp, JSON.stringify({ version: CACHE_VERSION, files: all }), { mode: 0o600 });
      fs.renameSync(tmp, cacheFile);
    } catch { /* slower next time, not wrong */ }
  };
  const cache = {}; let read = 0; let failed = 0; let looked = 0;
  for (const file of files) {
    const key = path.relative(projects, file).split(path.sep).join('/');
    try {
      const st = fs.statSync(file);
      if (st.mtimeMs / 1000 < since) continue;
      looked++;
      const known = old[key];
      if (known && known.size === st.size && known.mtime === st.mtimeMs && whole(known)) { cache[key] = known; continue; }
      const got = await readFile(file);
      read++;
      cache[key] = { size: st.size, mtime: st.mtimeMs, rows: got.rows, limits: got.limits };
      if (read % 200 === 0) save({ ...old, ...cache }); // a long first reading that is cut off goes on from here
    } catch (e) { if (e.code !== 'ENOENT') failed++; }
  }
  if (failed > 0 && failed === looked) throw new Error(`none of the ${failed} session records could be read`);
  if (read > 0 || Object.keys(old).length !== Object.keys(cache).length) save(cache);
  // Counted once over all files too (a continued session repeats earlier messages in its new file).
  const desks = deskFolders(dataRoot);
  const seen = new Map(); const limits = [];
  for (const [key, f] of Object.entries(cache)) {
    const desk = desks.get(key.split('/')[0]) ?? 'other';
    for (const [id, at, units] of f.rows) {
      const m = seen.get(id);
      if (m) { m.at = Math.min(m.at, at); m.units = Math.max(m.units, units); } else seen.set(id, { desk, at, units });
    }
    for (const [at, text] of f.limits) if (at >= since) limits.push({ desk, at, text });
  }
  const sums = {};
  for (const { desk, at, units } of seen.values()) {
    if (at < since) continue;
    const t = Math.floor(at / BUCKET_SECONDS) * BUCKET_SECONDS;
    (sums[desk] ??= new Map()).set(t, (sums[desk].get(t) ?? 0) + units);
  }
  const usage = Object.fromEntries(Object.entries(sums).map(([d, m]) => [d, [...m].sort((a, b) => a[0] - b[0]).map(([t, u]) => [t, Math.round(u)])]));
  limits.sort((a, b) => a.at - b.at);
  return { v: 1, since, usage, limits: limits.slice(-MAX_LIMITS), files: looked, read, failed };
}

if (process.argv[1] && /usage-scan\.mjs$/.test(process.argv[1])) {
  const [stageHome, dataRoot, since] = process.argv.slice(2);
  scan({ stageHome, dataRoot, since: Number(since) }).then(
    (r) => { process.stdout.write(JSON.stringify(r) + '\n'); },
    (e) => { process.stderr.write(`usage could not be read: ${e.code ?? ''} ${e.message}\n`); process.exitCode = 1; },
  );
}
