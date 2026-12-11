#!/usr/bin/env node
// nm-run.mjs — the newsroom runner's fixed program (v2). It is the ONLY code that holds API tokens and talks to the
// site. Agents never run it: they only read web pages and write JSON files in their stage folder; this program
// moves those files through the API with deterministic rules (review findings #0, #4, #21, #22, #26, #36).
//
//   node nm-run.mjs <preflight|prepare|submit|publish|corrections|report> --desk <folder> --date YYYY-MM-DD
//
// Run folder run/<date>/:
//   runner/       written only by this program (state, API answers, frozen copies); agents may read it
//   work/         research and revise stages write here (pkg-<id>.json, img-<id>.json, dropped-<id>.json, candidates.json)
//   checks/       this program writes the server's check report per package, for the revise stage
//   submitted/    frozen copy of each submitted package, which the verify stage reads
//   verify/       the verify stage writes ver-<id>.json here
//   corrections/  the corrections stage writes corr-<story id>.json here
// Exit codes: 0 done, 10 desk off or paused (stop the run), 2 bad use, 1 unexpected error.
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { call as apiCall } from './nm-api.mjs';

export const ID = /^[a-z0-9][a-z0-9-]{0,39}$/;
export const CORRECTION_TYPES = ['correction', 'clarification', 'update'];
export const LIMITS = { maxCorrectionsPerRun: 5, maxRetractionsPerRun: 1, maxGapWaitSeconds: 900 };
const SUBDIRS = ['runner', 'work', 'checks', 'submitted', 'verify', 'corrections'];

export const sha256 = (s) => createHash('sha256').update(s).digest('hex');

export function dirs(desk, date) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('date must be YYYY-MM-DD');
  const root = path.join(desk, 'run', date);
  return Object.fromEntries([['root', root], ...SUBDIRS.map((d) => [d, path.join(root, d)])]);
}

const readJson = (file, fallback = null) => {
  try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return fallback; }
};
const writeJson = (file, data) => fs.writeFileSync(file, JSON.stringify(data, null, 2) + '\n');

export function loadState(d) {
  return readJson(path.join(d.runner, 'state.json'), { packages: {}, corrections: {}, stopped: null });
}
export function saveState(d, state) { writeJson(path.join(d.runner, 'state.json'), state); }

// Package ids come from file names pkg-<id>.json; anything else in work/ is ignored.
export function packageIds(d) {
  if (!fs.existsSync(d.work)) return [];
  const order = (readJson(path.join(d.work, 'candidates.json'), []) || []).map((c) => String(c?.id ?? ''));
  const files = new Set(fs.readdirSync(d.work));
  // A story the reporter dropped (dropped-<id>.json) is never submitted, even if its package file is still there.
  const ids = [...files].map((f) => /^pkg-(.+)\.json$/.exec(f)?.[1]).filter((id) => id && ID.test(id) && !files.has(`dropped-${id}.json`));
  return ids.sort((a, b) => {
    const ia = order.indexOf(a); const ib = order.indexOf(b);
    return (ia < 0 ? 1e9 : ia) - (ib < 0 ? 1e9 : ib) || a.localeCompare(b);
  });
}

const errorOf = (r) => r?.body?.error?.code || r?.body?.package?.reason || r?.body?.message || `HTTP ${r?.status}`;

export async function preflight({ d, api, now }) {
  for (const sub of SUBDIRS) fs.mkdirSync(d[sub], { recursive: true });
  const status = await api({ role: 'research', method: 'GET', path: '/status' });
  if (!status.ok) throw new Error(`status check failed: ${errorOf(status)}`);
  writeJson(path.join(d.runner, 'status.json'), status.body);
  const day = (n) => new Date(now.getTime() - n * 86400000).toISOString().slice(0, 10);
  const recent = await api({ role: 'research', method: 'GET', path: `/stories?since=${day(14)}` });
  if (recent.ok) writeJson(path.join(d.runner, 'recent-stories.json'), recent.body);
  const ai = await api({ role: 'research', method: 'GET', path: `/stories?since=${day(7)}&ai=1` });
  if (ai.ok) writeJson(path.join(d.runner, 'recent-ai-stories.json'), ai.body);
  const desk = status.body?.desk || {};
  if (!desk.enabled || desk.paused) {
    return { code: 10, message: `desk ${desk.enabled ? 'paused' : 'switched off'}${desk.paused_reason ? ': ' + desk.paused_reason : ''}` };
  }
  return { code: 0, message: `desk on; ${desk.remaining_today} of ${desk.daily_limit} stories left today` };
}

// Attach the cover photo (if any) and run the server's own check (POST /packages/check) on every package that
// has not been submitted yet. The runner keeps its own copy of what it checked: runner/prepared/pkg-<id>.json.
export async function prepare({ d, api }) {
  const state = loadState(d);
  const preparedDir = path.join(d.runner, 'prepared');
  fs.mkdirSync(preparedDir, { recursive: true });
  const out = [];
  for (const id of packageIds(d)) {
    const entry = (state.packages[id] ||= {});
    if (entry.package_id) continue; // already submitted
    let pkg;
    try { pkg = JSON.parse(fs.readFileSync(path.join(d.work, `pkg-${id}.json`), 'utf8')); } catch {
      entry.check = { ok: false, reasons: ['the package file is not valid JSON'] };
      writeJson(path.join(d.checks, `check-${id}.json`), entry.check);
      out.push([id, 'invalid JSON']);
      continue;
    }
    if (!pkg || typeof pkg !== 'object' || Array.isArray(pkg)) pkg = {};
    delete pkg.image_media_id;

    const img = readJson(path.join(d.work, `img-${id}.json`));
    if (img && !img.none && typeof img.file_url === 'string') {
      const media = await api({ role: 'research', method: 'POST', path: '/media', body: JSON.stringify(
        { file_url: img.file_url, alt: String(img.alt ?? ''), ...(img.caption ? { caption: String(img.caption) } : {}) }) });
      if (media.ok && Number.isInteger(media.body?.media?.id)) {
        pkg.image_media_id = media.body.media.id;
        entry.image = { ok: true, media_id: media.body.media.id };
      } else {
        entry.image = { ok: false, reason: errorOf(media) };
      }
    }

    const body = JSON.stringify(pkg);
    fs.writeFileSync(path.join(preparedDir, `pkg-${id}.json`), body);
    const check = await api({ role: 'research', method: 'POST', path: '/packages/check', body });
    entry.check = check.status === 200 || check.status === 422
      ? { ok: Boolean(check.body?.ok), reasons: check.body?.reasons ?? [], gates: check.body?.gates ?? null }
      : { ok: false, reasons: [`check failed: ${errorOf(check)}`] };
    if (check.status === 422 && check.body?.errors) entry.check.reasons.push(...Object.values(check.body.errors).flat().map(String));
    if (!entry.check.ok && entry.check.reasons.length === 0) entry.check.reasons.push(`refused by the server: ${errorOf(check)}`);
    entry.prepared_sha256 = sha256(body);
    writeJson(path.join(d.checks, `check-${id}.json`), { id, ...entry.check, image: entry.image ?? null });
    out.push([id, entry.check.ok ? 'ok' : `refused: ${entry.check.reasons.slice(0, 2).join('; ')}`]);
  }
  saveState(d, state);
  return out;
}

// Submit packages whose latest check passed, at most as many as the desk can still publish today.
export async function submit({ d, api }) {
  const state = loadState(d);
  const status = readJson(path.join(d.runner, 'status.json'), {});
  let room = Number(status?.desk?.remaining_today ?? 0) - Object.values(state.packages).filter((p) => p.package_id).length;
  const out = [];
  for (const id of packageIds(d)) {
    const entry = state.packages[id];
    if (!entry || entry.package_id || !entry.check?.ok) continue;
    if (room <= 0) { entry.outcome = 'not submitted: daily limit reached'; out.push([id, entry.outcome]); continue; }
    const file = path.join(d.runner, 'prepared', `pkg-${id}.json`);
    const body = fs.readFileSync(file, 'utf8');
    if (sha256(body) !== entry.prepared_sha256) { entry.outcome = 'not submitted: prepared copy changed'; out.push([id, entry.outcome]); continue; }
    const r = await api({ role: 'research', method: 'POST', path: '/packages', body });
    if (r.status === 201 && r.body?.package?.id && /^[0-9a-f]{64}$/.test(r.body.package.content_hash ?? '')) {
      entry.package_id = r.body.package.id;
      entry.content_hash = r.body.package.content_hash;
      entry.submitted_sha256 = sha256(body);
      fs.writeFileSync(path.join(d.submitted, `pkg-${id}.json`), body);
      room--;
      out.push([id, `submitted as package ${entry.package_id}`]);
    } else {
      entry.outcome = `refused at submit: ${errorOf(r)}`;
      out.push([id, entry.outcome]);
    }
  }
  saveState(d, state);
  return out;
}

export function readVerdict(file) {
  const v = readJson(file);
  if (!v || !['pass', 'fail'].includes(v.verdict)) return null;
  const list = Array.isArray(v.unsupported_statements) ? v.unsupported_statements.map(String).slice(0, 50) : null;
  if (!list) return null;
  return { verdict: list.length ? 'fail' : v.verdict, unsupported_statements: list,
    neutrality_notes: String(v.neutrality_notes ?? '').slice(0, 2000) };
}

// Record the independent verification (verify token) and publish (publish token), one package at a time.
export async function publish({ d, api, sleep = (s) => new Promise((r) => setTimeout(r, s * 1000)) }) {
  const state = loadState(d);
  const out = [];
  for (const id of packageIds(d)) {
    const entry = state.packages[id];
    if (!entry?.package_id || entry.final) continue;
    if (state.stopped) { out.push([id, `not published: ${state.stopped}`]); continue; }
    const frozen = path.join(d.submitted, `pkg-${id}.json`);
    if (!fs.existsSync(frozen) || sha256(fs.readFileSync(frozen, 'utf8')) !== entry.submitted_sha256) {
      entry.final = true; entry.outcome = 'not published: the submitted copy was changed after submission';
      out.push([id, entry.outcome]); continue;
    }
    if (!entry.verified) {
      const verdict = readVerdict(path.join(d.verify, `ver-${id}.json`));
      if (!verdict) { entry.outcome = 'not published: no valid verification'; out.push([id, entry.outcome]); continue; }
      const v = await api({ role: 'verify', method: 'POST', path: `/packages/${entry.package_id}/verification`,
        body: JSON.stringify({ ...verdict, content_hash: entry.content_hash }) });
      if (v.status !== 200) {
        entry.final = true; entry.outcome = `refused at verification: ${errorOf(v)}${verdict.unsupported_statements.length ? ' — ' + verdict.unsupported_statements.slice(0, 3).join(' | ') : ''}`;
        out.push([id, entry.outcome]); continue;
      }
      entry.verified = true;
    }
    for (;;) {
      const p = await api({ role: 'publish', method: 'POST', path: `/packages/${entry.package_id}/publish`, body: '{}' });
      if (p.status === 200 || p.status === 202) {
        entry.final = true;
        entry.outcome = p.status === 200 ? 'published' : 'waiting for human review';
        entry.url = p.body?.article?.url ?? null;
        entry.article_id = p.body?.article?.id ?? null;
        break;
      }
      const code = p.body?.error?.code;
      if (p.status === 429 && code === 'min_gap' && (p.retryAfter ?? 0) <= LIMITS.maxGapWaitSeconds) { await sleep((p.retryAfter ?? 120) + 2); continue; }
      if (p.status === 423 || (p.status === 429 && code === 'daily_limit') || p.status === 429) {
        state.stopped = `${code || 'held'} (${p.body?.error?.message ?? 'publishing is held'})`;
        entry.outcome = `held: ${state.stopped}`;
        break;
      }
      entry.final = true; entry.outcome = `refused at publish: ${errorOf(p)}`;
      break;
    }
    saveState(d, state);
    out.push([id, entry.outcome + (entry.url ? ` ${entry.url}` : '')]);
  }
  saveState(d, state);
  return out;
}

export function readCorrection(file, allowedIds) {
  const id = Number(/corr-(\d+)\.json$/.exec(file)?.[1]);
  const c = readJson(file);
  if (!Number.isInteger(id) || !allowedIds.has(id) || !c) return null;
  const note = String(c.note ?? '').trim();
  const sources = Array.isArray(c.sources) ? c.sources.map(String).filter((u) => /^https:\/\//.test(u)) : [];
  if (note.length < 20 || note.length > 1000 || sources.length === 0) return null;
  if (c.action === 'retraction') return { id, action: 'retraction', note, sources };
  if (CORRECTION_TYPES.includes(c.action)) return { id, action: c.action, note, sources };
  return null;
}

// File corrections and at most one retraction for the desk's own AI stories listed by preflight.
export async function corrections({ d, api }) {
  const state = loadState(d);
  const listed = readJson(path.join(d.runner, 'recent-ai-stories.json'), { stories: [] });
  const allowed = new Set((listed.stories || []).filter((s) => s.ai_generated).map((s) => Number(s.id)));
  const files = fs.existsSync(d.corrections) ? fs.readdirSync(d.corrections).filter((f) => /^corr-\d+\.json$/.test(f)).sort() : [];
  let filed = 0; let retracted = 0;
  const out = [];
  for (const f of files) {
    const c = readCorrection(path.join(d.corrections, f), allowed);
    const key = f;
    if (state.corrections[key]?.done) continue;
    if (!c) { state.corrections[key] = { done: true, outcome: 'ignored: invalid or not an AI story from the last 7 days' }; out.push([f, state.corrections[key].outcome]); continue; }
    let r;
    if (c.action === 'retraction') {
      if (retracted >= LIMITS.maxRetractionsPerRun) { out.push([f, 'skipped: one retraction per run']); continue; }
      r = await api({ role: 'publish', method: 'POST', path: `/stories/${c.id}/unpublish`, body: JSON.stringify({ reason: c.note, retraction: true }) });
      if (r.ok) retracted++;
    } else {
      if (filed >= LIMITS.maxCorrectionsPerRun) { out.push([f, 'skipped: correction limit per run']); continue; }
      r = await api({ role: 'publish', method: 'POST', path: `/stories/${c.id}/corrections`, body: JSON.stringify({ type: c.action, note: c.note }) });
      if (r.ok) filed++;
    }
    state.corrections[key] = { done: r.ok || (r.status >= 400 && r.status < 500), story_id: c.id, action: c.action, outcome: r.ok ? 'filed' : `refused: ${errorOf(r)}` };
    out.push([f, `${c.action} on story ${c.id}: ${state.corrections[key].outcome}`]);
  }
  saveState(d, state);
  return out;
}

function injectionNotes(d) {
  const seen = new Set();
  for (const dir of [d.work, d.verify, d.corrections]) {
    if (!fs.existsSync(dir)) continue;
    for (const f of fs.readdirSync(dir).filter((x) => x.endsWith('.json'))) {
      const text = fs.readFileSync(path.join(dir, f), 'utf8');
      for (const m of text.matchAll(/"injection_seen"\s*:\s*"(https?:\/\/[^"\s]{1,300})"/g)) seen.add(m[1]);
    }
  }
  return [...seen];
}

export function report({ d, desk, date }) {
  const state = loadState(d);
  const lines = [`\n## ${date} (automated newsroom v2)\n`];
  const counts = { published: 0, other: 0 };
  for (const id of packageIds(d)) {
    const e = state.packages[id] || {};
    const pkg = readJson(path.join(d.runner, 'prepared', `pkg-${id}.json`)) || readJson(path.join(d.work, `pkg-${id}.json`)) || {};
    const headline = String(pkg.headline ?? id).replace(/\s+/g, ' ').slice(0, 160);
    let tag; let detail;
    if (e.outcome === 'published') { tag = 'PUBLISHED'; detail = e.url ?? ''; counts.published++; }
    else if (e.outcome) { tag = e.outcome.startsWith('held') ? 'HELD' : 'NOT PUBLISHED'; detail = e.outcome; counts.other++; }
    else if (e.check && !e.check.ok) { tag = 'REFUSED BY CHECK'; detail = (e.check.reasons || []).slice(0, 3).join('; '); counts.other++; }
    else { tag = 'PENDING'; detail = 'not finished in this run'; counts.other++; }
    const sources = (pkg.sources || []).map((s) => s?.outlet).filter(Boolean).join(', ');
    const photo = e.image ? (e.image.ok ? 'photo attached' : `no photo (${e.image.reason})`) : 'no photo';
    lines.push(`- [${tag}] **${headline}** — ${pkg.section ?? '?'} — ${detail} — ${photo} — sources: ${sources}`);
  }
  for (const f of fs.existsSync(d.work) ? fs.readdirSync(d.work).filter((x) => /^dropped-.+\.json$/.test(x)) : []) {
    const dr = readJson(path.join(d.work, f), {});
    lines.push(`- [DROPPED] ${String(dr.working_title ?? f).slice(0, 160)} — ${String(dr.reason ?? '').slice(0, 300)}`);
  }
  for (const [f, c] of Object.entries(state.corrections || {})) lines.push(`- [CORRECTIONS] ${f}: ${c.action ?? ''} ${c.outcome}`);
  for (const u of injectionNotes(d)) lines.push(`- [INJECTION SEEN] ${u}`);
  if (state.stopped) lines.push(`- Publishing stopped early: ${state.stopped}`);
  lines.push(`\nSummary: ${counts.published} published, ${counts.other} not published.`);
  fs.appendFileSync(path.join(desk, 'NEWSROOM-LOG.md'), lines.join('\n') + '\n');
  return counts;
}

function parseArgs(argv) {
  const [command, ...rest] = argv;
  const opts = {};
  for (let i = 0; i < rest.length; i += 2) opts[rest[i].replace(/^--/, '')] = rest[i + 1];
  return { command, desk: opts.desk, date: opts.date };
}

async function main() {
  const { command, desk, date } = parseArgs(process.argv.slice(2));
  if (!desk || !date || !['preflight', 'prepare', 'submit', 'publish', 'corrections', 'report'].includes(command)) {
    process.stderr.write('usage: node nm-run.mjs <preflight|prepare|submit|publish|corrections|report> --desk <folder> --date YYYY-MM-DD\n');
    return 2;
  }
  const d = dirs(path.resolve(desk), date);
  const api = (o) => apiCall(o);
  const print = (rows) => rows.forEach(([a, b]) => process.stdout.write(`${a}: ${b}\n`));
  if (command === 'preflight') { const r = await preflight({ d, api, now: new Date() }); process.stdout.write(r.message + '\n'); return r.code; }
  if (command === 'prepare') print(await prepare({ d, api }));
  if (command === 'submit') print(await submit({ d, api }));
  if (command === 'publish') print(await publish({ d, api }));
  if (command === 'corrections') print(await corrections({ d, api }));
  if (command === 'report') { const c = report({ d, desk: path.resolve(desk), date }); process.stdout.write(`${c.published} published, ${c.other} not published\n`); }
  return 0;
}

if (process.argv[1] && /nm-run\.mjs$/.test(process.argv[1])) {
  main().then((code) => process.exit(code), (e) => { process.stderr.write(`runner error: ${e.message}\n`); process.exit(1); });
}
