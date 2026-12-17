#!/usr/bin/env node
// nm-run.mjs — the newsroom runner's fixed program (v2). It is the ONLY code that holds API tokens and talks to the
// site. Agents never run it: they only read web pages and write JSON files in their stage folder; this program
// moves those files through the API with deterministic rules (review findings #0, #4, #21, #22, #26, #36 and round 2).
//
//   node nm-run.mjs <command> --desk <folder> --date YYYY-MM-DD
//   commands: preflight | prepare | submit | to-verify | publish | post-verify-prepare | post-verify-pending |
//             prepare-revised | submit-revised | to-verify-revised | corrections-to-check | corrections | withdraw | report |
//             movements-desk (prints "movements" when the owner's Movements desk is on in the saved status; no token)
//             search-flags | search-review (the search editor's fixed checks around the search-edit stage, before the
//             first prepare; no token; see nm-search.mjs)
//             covers-list | covers-pending | covers-to-check | covers-propose | covers-verify | covers-submit |
//             covers-report (covers for live stories without a photo, run by runner/covers.ps1; see nm-covers.mjs)
//
// Run folder run/<date>/:
//   runner/              written only by this program (state, API answers, frozen copies); agents may read parts of it
//   work/                research and revise stages write here (pkg-<id>.json, img-<id>.json, dropped-<id>.json, candidates.json)
//   checks/              this program writes the server's check report per package, for the revise stage
//   submitted/           frozen copy of each submitted package (pkg-<id>.json) and its cover photo facts (img-<id>.json)
//   verify/<id>/         ONE verification process per package writes ver-<id>.json here, and nowhere else
//   verify-r2/<id>/      the same for the second package of a story revised after a verifier's refusal (post-verify
//                        round): always a fresh folder, so the first verdict can never be read as the second
//   runner/superseded/<id>/round-1/   the first package's frozen copy (and any stale verify-r2 file), moved aside by the
//                        runner before the post-verify round
//   corrections/         the corrections stage writes corr-<story id>.json here
//   corrections-check/<story id>-<hash>/   one independent check process per frozen correction writes cchk-<story id>.json
//   runner/earlier/run-<n>/   on a second run of the same day, the earlier run's work, checks, submitted, verify and
//                        prepared folders, moved aside at preflight (review R2-54)
// Every file an AI stage writes is untrusted input: it is parsed defensively, and one bad file never stops the day.
// Exit codes: 0 done, 10 desk off or paused (stop the run), 2 bad use, 1 unexpected error.
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { call as apiCall } from './nm-api.mjs';
import { heldHosts } from './nm-coverage.mjs';
import { searchFlags, searchReview, searchReportLines } from './nm-search.mjs';
import { coverDirs, coversList, coversPending, coversToCheck, coversPropose, coversVerify, coversSubmit, coversReport } from './nm-covers.mjs';

export const ID = /^[a-z0-9][a-z0-9-]{0,39}$/;
export const CORRECTION_TYPES = ['correction', 'clarification', 'update'];
export const LIMITS = {
  maxCorrectionsPerDay: 5,
  // No runner limit on retractions (PR79-1, PR79-R2-4): the site files at most its daily number of retraction notes and
  // past it still takes the story down, without the note, and pauses the desk.
  extraCandidates: 5,            // packages checked per run: today's remaining room + this
  maxImagesPerRun: 200,          // Commons imports per run date, whatever the research stage wrote (owner, 2026-12-13: remove every blockage)
  maxGapWaitSeconds: 900,        // a minimum-gap wait always accepted ...
  maxTotalGapWaitSeconds: 16 * 3600, // ... and longer ones up to the owner's gap, within this budget per publish step
  beatMaxStories: 10,            // beat desks: stories one beat run may submit, at most (see beatShare())
  beatExtraCandidates: 3,        // beat desks: packages checked per beat run: the beat's share + this
};
// Beat desks (task NB, owner's request of 2026-12-12): newsroom.ps1 -Beat <beat> passes --beat <beat> to every step.
export const BEATS = ['africa', 'asia', 'americas', 'europe-mideast', 'nigeria', 'igbo', 'oceania', 'science', 'accountability'];
// How many stories one beat run may submit: half of what the site can still publish today (rounded up), never more
// than LIMITS.beatMaxStories. So one beat never takes the whole day from the other desks while 2 or more are left.
// Fixed per run at preflight (state.beat_share), so stories published during the run do not shrink it again.
export function beatShare(remaining) {
  const r = Math.max(0, Math.floor(Number(remaining) || 0));
  return Math.min(LIMITS.beatMaxStories, Math.ceil(r / 2));
}
export const NEUTRALITY_KEYS = ['claims_attributed', 'sides_represented', 'no_loaded_language', 'facts_separate_from_analysis'];
const SUBDIRS = ['runner', 'work', 'checks', 'submitted', 'verify', 'verify-r2', 'corrections', 'corrections-check'];
// The verdict folder of each verification round: the first package of a story is verified in verify/<id>/, the package
// written after a verifier's refusal (post-verify round, at most once per story per run) in verify-r2/<id>/.
const roundOf = (e) => (isObj(e) && e.verify_dir === 'verify-r2' ? 'verify-r2' : 'verify');
// A story whose first package the verifier refused and that the runner reset for the post-verify revision round.
const isRevised = (e) => isObj(e) && isObj(e.post_verify) && roundOf(e) === 'verify-r2';
// The earlier package of this story (history) that was submitted with exactly this body, if any.
const refusedBefore = (e, body) => (Array.isArray(e?.history) ? e.history.find((h) => isObj(h) && h.submitted_sha256 && h.submitted_sha256 === sha256(body)) : null) ?? null;
// The keys the server's PackageRules keeps; everything else is dropped before the check, the submission and the
// frozen copy, so the verifier reads exactly what the server stores (review R2-50).
const PACKAGE_KEYS = ['headline', 'summary', 'body', 'section', 'kind', 'event_date', 'slug', 'sources', 'claims', 'quotes', 'neutrality'];
// global-coverage: a package's optional `countries` (slugs of config/coverage.php) reaches the site (PackageRules).
PACKAGE_KEYS.push('countries');
// global-coverage (review of 2026-12-11): `movement: true` marks a story about a separatist movement (server movement rules).
PACKAGE_KEYS.push('movement');
// igbo-desk (owner's request of 2026-12-12): `also_in` lists Igbo pages that also show the story (server PackageRules).
PACKAGE_KEYS.push('also_in');
// Movements desk (owner decisions of 2026-12-12): a source of type movement_statement names its `movement`; a claim
// that rests on a movement's own statement names it in `attributed_to` (server PackageRules / EditorialGates G1, G3).
// Traceable sources (owner, 2026-12-13): a movement_statement may carry an optional `public_url`, a copy of the same
// words on another website that readers may follow; the server checks it and never refuses a story for it.
const ITEM_KEYS = {
  sources: ['id', 'url', 'outlet', 'title', 'published_at', 'excerpt', 'type', 'movement', 'public_url'],
  claims: ['id', 'text', 'consequential', 'source_ids', 'attributed_to'],
  quotes: ['text', 'source_id', 'speaker'],
};

export const sha256 = (s) => createHash('sha256').update(s).digest('hex');
const isObj = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const pick = (o, keys) => Object.fromEntries(keys.filter((k) => Object.prototype.hasOwnProperty.call(o, k)).map((k) => [k, o[k]]));

export function dirs(desk, date) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('date must be YYYY-MM-DD');
  const root = path.join(desk, 'run', date);
  return Object.fromEntries([['root', root], ...SUBDIRS.map((d) => [d, path.join(root, d)])]);
}

const isFile = (file) => { try { return fs.statSync(file).isFile(); } catch { return false; } };
const readText = (file, max = 5_000_000) => {
  try { const st = fs.statSync(file); return st.isFile() && st.size <= max ? fs.readFileSync(file, 'utf8') : null; } catch { return null; }
};
const readJson = (file, fallback = null) => {
  const text = readText(file);
  if (text === null) return fallback;
  try { return JSON.parse(text); } catch { return fallback; }
};
const readObj = (file) => { const v = readJson(file); return isObj(v) ? v : null; };
const writeJson = (file, data) => fs.writeFileSync(file, JSON.stringify(data, null, 2) + '\n');
const listFiles = (dir) => { try { return fs.readdirSync(dir).filter((f) => isFile(path.join(dir, f))); } catch { return []; } };

// One line of plain text for the owner's log: no line breaks or control characters, no HTML or code markup (R2-53).
export const oneLine = (v, max = 300) => String(v ?? '')
  .replace(/[\u0000-\u001f\u007f-\u009f\u2028\u2029]+/g, ' ')
  .replace(/[<>`]/g, '')
  .replace(/\s+/g, ' ')
  .trim()
  .slice(0, max);

export function loadState(d) {
  const s = readObj(path.join(d.runner, 'state.json')) || {};
  return { ...s, packages: isObj(s.packages) ? s.packages : {}, corrections: isObj(s.corrections) ? s.corrections : {}, stopped: s.stopped ?? null };
}
export function saveState(d, state) { writeJson(path.join(d.runner, 'state.json'), state); }
const entryFor = (state, id) => (state.packages[id] = isObj(state.packages[id]) ? state.packages[id] : {});

// Package ids come from file names pkg-<id>.json; anything else in work/ is ignored. candidates.json (then the
// movements desk's movement-candidates.json) only sets the order, and any shape of it is tolerated (review R2-51).
export function packageIds(d) {
  if (!fs.existsSync(d.work)) return [];
  const order = [];
  for (const file of ['candidates.json', 'movement-candidates.json']) {
    const list = readJson(path.join(d.work, file), []);
    if (Array.isArray(list)) order.push(...list.map((c) => (isObj(c) ? String(c.id ?? '') : '')));
  }
  const files = new Set(listFiles(d.work));
  // A story the reporter dropped (dropped-<id>.json) is never submitted, even if its package file is still there.
  const ids = [...files].map((f) => /^pkg-(.+)\.json$/.exec(f)?.[1]).filter((id) => id && ID.test(id) && !files.has(`dropped-${id}.json`));
  return ids.sort((a, b) => {
    const ia = order.indexOf(a); const ib = order.indexOf(b);
    return (ia < 0 ? 1e9 : ia) - (ib < 0 ? 1e9 : ib) || a.localeCompare(b);
  });
}

export function serverShape(pkg) {
  const out = pick(pkg, PACKAGE_KEYS);
  for (const [k, keys] of Object.entries(ITEM_KEYS)) if (Array.isArray(out[k])) out[k] = out[k].map((x) => (isObj(x) ? pick(x, keys) : x));
  if (isObj(out.neutrality)) out.neutrality = pick(out.neutrality, NEUTRALITY_KEYS);
  return out;
}

// Sections where the site needs the full neutrality checklist (config newsroom_api.gates.neutrality_sections and
// EditorialGates::needsNeutrality, which also counts a section's sub-sections): politics, accountability and the Igbo
// politics and courts pages, plus the politics sub-sections the site has (2026-12-17: Nigerian politics stories are now
// filed in nigeria, elections, governance and public-policy). The opinion section stays on the list (review R2-72;
// the site does not ask for it there, so the runner is the only check), and any story of kind opinion is handled below.
export const NEUTRALITY_SECTIONS = Object.freeze([
  'politics', 'accountability', 'opinion', 'igbo-politics', 'igbo-courts',
  'nigeria', 'elections', 'governance', 'public-policy', 'african-politics', 'european-politics',
  'international-politics', 'geopolitics', 'investigations', 'fact-check',
]);

// The neutrality points the verifier must confirm itself (review R2-72): all four in NEUTRALITY_SECTIONS (also for a
// story listed on igbo-politics or igbo-courts through `also_in`), for opinion and for movement stories, whatever the
// package itself claims. In any other section every point the package claims is true must be confirmed too.
export const neutralityToConfirm = (pkg) => {
  if (!isObj(pkg)) return [];
  const section = String(pkg.section ?? '').toLowerCase();
  // global-coverage: every movement story needs the full checklist on the site, whatever its section.
  if (pkg.movement === true || section === 'autonomist-movements') return NEUTRALITY_KEYS;
  if (NEUTRALITY_SECTIONS.includes(section) || String(pkg.kind ?? '').toLowerCase() === 'opinion') return NEUTRALITY_KEYS;
  if (Array.isArray(pkg.also_in) && pkg.also_in.some((x) => NEUTRALITY_SECTIONS.includes(String(x ?? '').toLowerCase()))) return NEUTRALITY_KEYS;
  return isObj(pkg.neutrality) ? NEUTRALITY_KEYS.filter((k) => pkg.neutrality[k] === true) : [];
};

const errorOf = (r) => r?.body?.error?.code || r?.body?.package?.reason || r?.body?.message || `HTTP ${r?.status}`;
// The code and, when the site gave one, its message: for the log and for the revise stage (a refused photo).
const errorWithMessage = (r) => {
  const message = oneLine(r?.body?.error?.message ?? '', 300);
  return message ? `${errorOf(r)}: ${message}` : errorOf(r);
};
const unknownOutcome = (r) => r?.status === 409 && r?.body?.error?.code === 'idempotency_outcome_unknown';
// Two 503 answers the site gives before it does anything (hand-off HO-8): `busy` (another publication holds the
// publishing lock; the controller frees the Idempotency-Key) and `no_account` (the newsroom's system account is missing
// or switched off; refused at sign-in, before any key is claimed). nm-api has already retried them with the same key.
// Their outcome is clear: nothing was done, so they are not an "unknown outcome" and not a refusal either.
export const nothingDone = (r) => r?.status === 503 && ['busy', 'no_account'].includes(r?.body?.error?.code);
const nothingDoneText = (r) => (r?.body?.error?.code === 'busy'
  ? 'the site was busy with another publication (503 busy, still busy after the retries); nothing was done'
  : `the site's newsroom account is missing or switched off (503 no_account); nothing was done`);
// An answer that does not say whether the site acted (review R2-29): still running after every wait, no answer at all
// (network), or a server error other than the two above. Like an unknown outcome, the item is never sent again with a
// different key.
const unclearOutcome = (r) => !r || r.status === 0 || (r.status >= 500 && !nothingDone(r)) || (r.status === 409 && r.body?.error?.code === 'idempotency_in_progress');
const stopForNoAccount = (state, r) => {
  if (r?.body?.error?.code === 'no_account' && !state.stopped) state.stopped = `no_account (${oneLine(r.body?.error?.message ?? 'the newsroom system account is missing', 300)})`;
};

// The run's own duplicates (review R2-76): the server refuses a package that looks like an open package (similar
// headline, or shared source addresses), and that refusal counts toward the desk's automatic pause. Every package of a
// run is checked before any is submitted, so two candidates about the same event both pass their check, and the second
// would be refused at submission. The runner compares them first, with the server's rules (EditorialGates::duplicates,
// similarTitles, normaliseUrl), approximated here: the server stays the authority.
const TRACKING_PARAMETERS = ['fbclid', 'gclid', 'mc_cid', 'mc_eid', 'ref', 'ref_src', 'amp'];
const titleWords = (t) => new Set(String(t ?? '').normalize('NFKC').replace(/[­᠎​-‏‪-‮⁠-⁤﻿]/g, '')
  .toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(Boolean));
export function similarTitles(a, b, threshold = 0.6) {
  const wa = titleWords(a); const wb = titleWords(b);
  if (wa.size === 0 || wb.size === 0) return false;
  const shared = [...wa].filter((w) => wb.has(w)).length;
  return shared / new Set([...wa, ...wb]).size >= threshold;
}
export function normaliseUrl(raw) {
  let u;
  try { u = new URL(String(raw ?? '').trim()); } catch { return String(raw ?? '').trim().toLowerCase(); }
  const params = [...u.searchParams].filter(([k, v]) => {
    const key = k.toLowerCase();
    return !key.startsWith('utm_') && !TRACKING_PARAMETERS.includes(key) && !(key === 'outputtype' && v.toLowerCase() === 'amp');
  }).sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));
  const query = params.length ? `?${new URLSearchParams(params)}` : '';
  return `${u.protocol.replace(/:$/, '').toLowerCase()}://${u.hostname.toLowerCase().replace(/^www\./, '')}${u.pathname.replace(/\/+$/, '')}${query}`;
}
const sourceUrls = (pkg) => [...new Set((Array.isArray(pkg?.sources) ? pkg.sources : [])
  .map((s) => (isObj(s) && typeof s.url === 'string' && s.url.trim() ? normaliseUrl(s.url) : null)).filter(Boolean))];
export function sameStory(pkg, other) {
  if (!isObj(pkg) || !isObj(other)) return false;
  if (similarTitles(pkg.headline, other.headline)) return true;
  const urls = sourceUrls(pkg);
  if (urls.length === 0) return false;
  const theirs = new Set(sourceUrls(other));
  return urls.filter((u) => theirs.has(u)).length >= Math.min(2, urls.length);
}
// Outlet-quality review (tools/coverage/README.md): the sources of a package on an outlet the registry has on hold
// (status "hold"). Such an outlet is never a source for automatic publishing, so submit() does not send the story.
// Matched by website (the outlet's host or a subdomain of it) and by outlet name. Outlets marked "caution" are not
// matched here: they are lead sources, credited and corroborated, and never a reason to hold a story back.
const foldName = (n) => String(n ?? '').normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '');
export function heldSources(pkg, held = heldHosts()) {
  const found = [];
  for (const s of Array.isArray(pkg?.sources) ? pkg.sources : []) {
    if (!isObj(s)) continue;
    let h = null;
    try { h = new URL(String(s.url ?? '').trim()).hostname.toLowerCase().replace(/^www\./, '').replace(/\.$/, ''); } catch { h = null; }
    const m = held.find((x) => (h && (h === x.host || h.endsWith(`.${x.host}`))) || (foldName(s.outlet) !== '' && foldName(s.outlet) === foldName(x.name)));
    if (m) found.push(`${m.name} (${m.place})`);
  }
  return [...new Set(found)];
}
const deskStatus = (d) => readObj(path.join(d.runner, 'status.json'))?.desk ?? {};
// A beat run's share (Infinity on the main desk) and the stories of this run that use it: published, sent to review, or
// held by the site as packages still waiting.
const beatLimit = (d, state) => (d.beat ? (Number.isInteger(state.beat_share) ? state.beat_share : beatShare(deskStatus(d).remaining_today)) : Infinity);
const beatUsed = (state) => Object.values(state.packages).filter((e) => isObj(e)
  && (e.outcome === 'published' || e.outcome === 'waiting for human review' || ((e.package_id || e.submit_unknown) && !e.final))).length;

// Movements desk (owner decisions of 2026-12-12): whether the run's movements desk step runs. Only when the status the
// preflight saved says the owner's Movements desk switch is on and movement stories are open (the server still refuses
// every movement story when they are not). Reads files only; no token, no network.
export function movementsDeskOn(d) {
  const sections = readObj(path.join(d.runner, 'status.json'))?.sections;
  return isObj(sections) && sections.movements_desk === true && sections.movements_open === true;
}
const isMovementPackage = (pkg) => isObj(pkg) && pkg.movement === true;
// The movement daily limit left today (desk.movements_remaining_today), or Infinity when the server does not say.
const movementsLeft = (d) => {
  const left = deskStatus(d).movements_remaining_today;
  return left !== null && left !== undefined && Number.isFinite(Number(left)) ? Math.max(0, Number(left)) : Infinity;
};
// Review round 2, findings 8 to 10: room is kept for movement stories only while the owner's Movements desk switch is
// on and a separate movement daily limit (above 0) is set; with 0 ("no separate cap") movement and general stories
// take turns in candidate order, so movement stories never go ahead of general news.
const keepsMovementRoom = (d) => movementsDeskOn(d) && Number(deskStatus(d).movement_daily_limit) > 0 && Number.isFinite(movementsLeft(d));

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
  const desk = isObj(status.body?.desk) ? status.body.desk : {};
  if (!desk.enabled || desk.paused) {
    return { code: 10, message: `desk ${desk.enabled ? 'paused' : 'switched off'}${desk.paused_reason ? ': ' + desk.paused_reason : ''}` };
  }
  // A new run on a desk that is on again: an earlier run's stop no longer applies (review R2-54).
  const state = loadState(d);
  if (state.stopped) { state.previous_stop = state.stopped; state.stopped = null; }
  state.gap_waited_seconds = 0; // the minimum-gap waiting budget is per run (all publish steps of the run together)
  archiveEarlierRun(d, state);
  if (d.beat) { state.beat = d.beat; state.beat_share = beatShare(desk.remaining_today); }
  saveState(d, state);
  const beatNote = d.beat ? `; beat ${d.beat}: at most ${state.beat_share} of them in this run` : '';
  return { code: 0, message: `desk on; ${desk.remaining_today} of ${desk.daily_limit} stories left today${beatNote}` };
}

// Folders whose files are named by package id. On a second run of the same day the research stage uses the same ids
// again (c1, c2, ...) for new stories, so the earlier run's files and state entries are moved aside first, to
// runner/earlier/run-<n>/ and state.earlier (review R2-54). Otherwise a new pkg-c1.json would be taken for the
// earlier, already submitted c1 and silently skipped, and an earlier verdict or drop could be applied to a new story.
// The correction files and limits, the photo count and the run date's folder stay as they are.
const PER_PACKAGE = ['work', 'checks', 'submitted', 'verify', 'verify-r2'];
function archiveEarlierRun(d, state) {
  const prepared = path.join(d.runner, 'prepared');
  const superseded = path.join(d.runner, 'superseded');
  // The search editor's flags, frozen copies and results (nm-search.mjs) are per package id too.
  const search = path.join(d.runner, 'search');
  const used = (dir) => { try { return fs.readdirSync(dir).length > 0; } catch { return false; } };
  const run = Number.isInteger(state.run_number) && state.run_number > 0 ? state.run_number : 1;
  if (Object.keys(state.packages).length === 0 && !PER_PACKAGE.some((s) => used(d[s])) && !used(prepared) && !used(superseded) && !used(search)) {
    state.run_number = run;
    return;
  }
  let target = path.join(d.runner, 'earlier', `run-${run}`);
  if (fs.existsSync(target)) target += `-${Date.now()}`;
  fs.mkdirSync(target, { recursive: true });
  for (const [name, dir] of [...PER_PACKAGE.map((s) => [s, d[s]]), ['prepared', prepared], ['superseded', superseded], ['search', search]]) {
    if (!fs.existsSync(dir)) continue;
    try { fs.renameSync(dir, path.join(target, name)); } catch {
      // A folder held open (for example by an Explorer window) cannot be renamed: copy it, then empty it.
      fs.cpSync(dir, path.join(target, name), { recursive: true });
      for (const f of fs.readdirSync(dir)) fs.rmSync(path.join(dir, f), { recursive: true, force: true });
    }
  }
  for (const s of PER_PACKAGE) fs.mkdirSync(d[s], { recursive: true });
  const earlier = Array.isArray(state.earlier) ? state.earlier : [];
  for (const [id, e] of Object.entries(state.packages)) if (isObj(e)) earlier.push({ ...e, id, run });
  state.earlier = earlier;
  state.packages = {};
  state.run_number = run + 1;
}

// Attach the cover photo (if any) and run the server's own check (POST /packages/check) on packages that have not been
// submitted yet: at most today's room + 5 of them, in candidate order (review R2-75). A package whose files are
// unchanged since its check passed is not checked or imported again (review R2-30). The runner keeps its own copy of
// what it checked: runner/prepared/pkg-<id>.json (+ img-<id>.json, the photo facts). A photo is attached only when
// POST /media answers that the site approved it (hand-off HO-9, R2-44); otherwise the story goes without a cover and
// the log and checks/check-<id>.json say why.
export async function prepare({ d, api, revisedOnly = false }) {
  const state = loadState(d);
  const preparedDir = path.join(d.runner, 'prepared');
  fs.mkdirSync(preparedDir, { recursive: true });
  const roomCap = Math.max(0, Number(deskStatus(d).remaining_today) || 0) + LIMITS.extraCandidates;
  // A beat run checks at most its share + 3 packages (review of task NB: the prompt's limit alone was not enforced).
  const cap = d.beat ? Math.min(roomCap, beatLimit(d, state) + LIMITS.beatExtraCandidates) : roomCap;
  const capWhy = cap < roomCap ? `this beat's share of ${beatLimit(d, state)} + ${LIMITS.beatExtraCandidates}` : `today's room + ${LIMITS.extraCandidates}`;
  state.media_imports = Number.isInteger(state.media_imports) ? state.media_imports : 0;
  const out = [];
  let n = 0; let general = 0;
  // In the post-verify round (revisedOnly) only the stories revised after a verifier's refusal are prepared again.
  const ids = packageIds(d).filter((x) => !revisedOnly || isRevised(state.packages[x]))
    .filter((x) => !(isObj(state.packages[x]) && (state.packages[x].package_id || state.packages[x].submit_unknown)));
  // Movements desk (review round 1, finding 11): up to the movement daily limit, the check cap is kept for movement
  // packages, which come last in the order, so they are checked even on a busy day; only while keepsMovementRoom().
  const movementWork = new Set(ids.filter((x) => isMovementPackage(readObj(path.join(d.work, `pkg-${x}.json`)))));
  const reserve = keepsMovementRoom(d) ? Math.min(movementWork.size, movementsLeft(d), cap) : 0;
  for (const id of ids) {
    const entry = entryFor(state, id);
    const writeCheck = () => writeJson(path.join(d.checks, `check-${id}.json`), { id, ...entry.check, image: entry.image ?? null });
    const over = n >= cap || (!movementWork.has(id) && general >= cap - reserve);
    if (!over) { n++; if (!movementWork.has(id)) general++; }
    if (over) {
      entry.check = { ok: false, reasons: [`not checked: at most ${cap} packages are checked per run (${capWhy})`] };
      writeCheck(); out.push([id, 'not checked: over the per-run limit']); continue;
    }
    const raw = readText(path.join(d.work, `pkg-${id}.json`));
    const imgRaw = readText(path.join(d.work, `img-${id}.json`)) ?? '';
    const workSha = sha256(`${raw}\n--img--\n${imgRaw}`);
    if (entry.check?.ok && entry.work_sha256 === workSha && isFile(path.join(preparedDir, `pkg-${id}.json`))) {
      out.push([id, 'unchanged since its check passed']); continue;
    }
    let parsed = null;
    try { parsed = raw === null ? null : JSON.parse(raw); } catch { parsed = null; }
    if (parsed === null) {
      entry.check = { ok: false, reasons: ['the package file is not valid JSON'] };
      entry.work_sha256 = workSha;
      writeCheck(); out.push([id, 'invalid JSON']); continue;
    }
    const pkg = serverShape(isObj(parsed) ? parsed : {});

    const img = (() => { try { return imgRaw ? JSON.parse(imgRaw) : null; } catch { return null; } })();
    const imageFile = path.join(preparedDir, `img-${id}.json`);
    if (isObj(img) && !img.none && typeof img.file_url === 'string') {
      const facts = { file_url: img.file_url, alt: String(img.alt ?? ''), ...(img.caption ? { caption: String(img.caption) } : {}) };
      const mediaBody = JSON.stringify(facts);
      if (entry.image?.ok && entry.image.request_sha256 === sha256(mediaBody)) {
        pkg.image_media_id = entry.image.media_id; // same photo as before: no second import
      } else if (state.media_imports >= LIMITS.maxImagesPerRun) {
        entry.image = { ok: false, reason: `photo limit of ${LIMITS.maxImagesPerRun} imports per day reached` };
      } else {
        state.media_imports++;
        const media = await api({ role: 'research', method: 'POST', path: '/media', body: mediaBody });
        const m = media.body?.media;
        if (media.ok && Number.isInteger(m?.id) && m.approved === true) {
          pkg.image_media_id = m.id;
          entry.image = { ok: true, media_id: m.id, request_sha256: sha256(mediaBody) };
          // The same photo held by another story of this run with other text: the site has just given it this story's
          // text, so the other story's cover text is stale (review D, R2-37). That story loses the photo and is checked
          // again at the next prepare; if there is none, submit() sees the changed content hash and holds it back.
          for (const [otherId, other] of Object.entries(state.packages)) {
            if (otherId !== id && isObj(other) && !other.package_id && other.image?.ok && other.image.media_id === m.id
              && other.image.request_sha256 !== entry.image.request_sha256) {
              other.image = { ok: false, reason: `the same photo (media ${m.id}) was given other text for story ${id} of this run` };
              other.work_sha256 = null;
            }
          }
        } else if (media.ok && Number.isInteger(m?.id)) {
          // Imported but not approved (for example its malware scan did not come back clean): the site never shows an
          // unapproved photo, so the verifier must not judge it as the cover. The story goes without a cover (HO-9, R2-44).
          entry.image = { ok: false, media_id: m.id, reason: `the site did not approve the photo (media ${m.id}, status ${oneLine(m.status ?? 'unknown', 40)}`
            + `${m.scan_status ? ', scan ' + oneLine(m.scan_status, 40) : ''}); the story goes without a cover` };
        } else {
          entry.image = { ok: false, reason: errorWithMessage(media) };
        }
      }
      if (entry.image?.ok) writeJson(imageFile, { media_id: entry.image.media_id, ...facts });
    } else {
      delete entry.image;
    }
    if (!entry.image?.ok && fs.existsSync(imageFile)) fs.rmSync(imageFile, { force: true });

    const body = JSON.stringify(pkg);
    fs.writeFileSync(path.join(preparedDir, `pkg-${id}.json`), body);
    // A revision that is byte for byte the package the verifier refused fixes nothing, and sending it again would
    // repeat the first submission's Idempotency-Key (the site would answer with the refused package). Not checked.
    const same = refusedBefore(entry, body);
    if (same) {
      entry.check = { ok: false, reasons: [`not changed since package ${oneLine(same.package_id, 20)} was refused by the verifier; the revision round did not fix the listed problems`] };
      entry.prepared_sha256 = sha256(body);
      entry.work_sha256 = workSha;
      writeCheck(); out.push([id, 'unchanged after the verifier\'s refusal: not checked']); continue;
    }
    const check = await api({ role: 'research', method: 'POST', path: '/packages/check', body });
    entry.check = check.status === 200 || check.status === 422
      ? { ok: Boolean(check.body?.ok), reasons: Array.isArray(check.body?.reasons) ? check.body.reasons.map(String) : [], gates: check.body?.gates ?? null }
      : { ok: false, reasons: [`check failed: ${errorOf(check)}`] };
    // The hash of what the site checked (the package with the cover's alt text and caption it recorded): submit()
    // compares it with the hash the site records at submission.
    if (/^[0-9a-f]{64}$/.test(check.body?.content_hash ?? '')) entry.check.content_hash = check.body.content_hash;
    if (check.status === 422 && isObj(check.body?.errors)) entry.check.reasons.push(...Object.values(check.body.errors).flat().map(String));
    // Things the site corrected instead of refusing (a place it does not cover, left out of `countries`).
    if (Array.isArray(check.body?.warnings) && check.body.warnings.length > 0) entry.check.warnings = check.body.warnings.map((w) => oneLine(w, 300));
    if (!entry.check.ok && entry.check.reasons.length === 0) entry.check.reasons.push(`refused by the server: ${errorOf(check)}`);
    entry.prepared_sha256 = sha256(body);
    entry.work_sha256 = workSha;
    writeCheck();
    const photo = isObj(entry.image) && !entry.image.ok ? `; no cover photo: ${oneLine(entry.image.reason, 300)}` : '';
    const warned = entry.check.warnings?.length ? `; warning: ${entry.check.warnings.join('; ')}` : '';
    out.push([id, (entry.check.ok ? 'ok' : `refused: ${entry.check.reasons.slice(0, 2).join('; ')}`) + warned + photo]);
  }
  saveState(d, state);
  return out;
}

// Submit packages whose latest check passed, at most as many as the desk can still publish today. The server's
// remaining_today already counts today's publications, so only packages still pending in this run are subtracted.
// A package about the same story as one this run already submitted is not sent (review R2-76, see sameStory()). A
// package the site recorded with another content hash than the one its check gave is not verified or published: the
// cover's text changed between the check and the submission (review R2-37); it is withdrawn at the end of the run.
export async function submit({ d, api, revisedOnly = false }) {
  const state = loadState(d);
  const pending = Object.values(state.packages).filter((p) => isObj(p) && p.package_id && !p.final).length;
  let room = Number(deskStatus(d).remaining_today ?? 0) - pending;
  // A beat run submits at most its share (beatShare()); the main desk has no such limit.
  let beatRoom = beatLimit(d, state) - beatUsed(state);
  const out = [];
  const held = heldHosts();
  const prepared = (id) => readObj(path.join(d.runner, 'prepared', `pkg-${id}.json`));
  // Movement stories have their own daily cap inside the daily limit (desk.movements_remaining_today; absent on an older
  // server, then only the daily limit applies).
  let movementRoom = movementsLeft(d)
    - Object.entries(state.packages).filter(([pid, p]) => isObj(p) && p.package_id && !p.final && isMovementPackage(prepared(pid))).length;
  // Review round 1, finding 11, and round 2, finding 8: while keepsMovementRoom(), movement packages are submitted
  // first (up to their own limit), then general packages take the room left. So general room is cut only by movement
  // stories the site really stored; a movement package refused, skipped as a twin or not sent keeps no slot.
  const candidates = packageIds(d).filter((x) => !revisedOnly || isRevised(state.packages[x]));
  const order = keepsMovementRoom(d)
    ? [...candidates.filter((x) => isMovementPackage(prepared(x))), ...candidates.filter((x) => !isMovementPackage(prepared(x)))]
    : candidates;
  let movementsStored = 0;
  // This run's packages the site holds, or may hold, as open packages.
  const open = Object.entries(state.packages).filter(([, e]) => isObj(e) && (e.package_id || e.submit_unknown) && !e.withdrawn)
    .map(([id]) => [id, prepared(id)]).filter(([, p]) => p);
  for (const id of order) {
    const entry = state.packages[id];
    if (!isObj(entry) || entry.package_id || entry.submit_unknown || !entry.check?.ok) continue;
    if (room <= 0) {
      entry.outcome = movementsStored > 0 && !isMovementPackage(prepared(id))
        ? 'not submitted: daily limit reached (movement stories submitted first took the rest)' : 'not submitted: daily limit reached';
      out.push([id, entry.outcome]); continue;
    }
    if (beatRoom <= 0) {
      entry.outcome = `not submitted: this beat's share of today's stories is used (at most ${beatLimit(d, state)} in one beat run)`;
      out.push([id, entry.outcome]); continue;
    }
    const body = readText(path.join(d.runner, 'prepared', `pkg-${id}.json`));
    if (body === null || sha256(body) !== entry.prepared_sha256) { entry.outcome = 'not submitted: prepared copy changed'; out.push([id, entry.outcome]); continue; }
    if (refusedBefore(entry, body)) { entry.outcome = 'not submitted: the same package the verifier refused earlier in this run'; out.push([id, entry.outcome]); continue; }
    let parsed = null;
    try { parsed = JSON.parse(body); } catch { parsed = null; }
    const onHold = heldSources(parsed, held);
    if (onHold.length) {
      entry.outcome = `not submitted: it cites an outlet on hold in the outlet registry (${onHold.join(', ')}); an outlet on hold is never a source for automatic publishing`;
      out.push([id, entry.outcome]); continue;
    }
    if (isMovementPackage(parsed) && movementRoom <= 0) { entry.outcome = 'not submitted: movement daily limit reached'; out.push([id, entry.outcome]); continue; }
    const twin = open.find(([, other]) => sameStory(parsed, other));
    if (twin) {
      entry.outcome = `not submitted: the same story as ${twin[0]} of this run (similar headline or shared sources); the site would refuse it as a duplicate`;
      out.push([id, entry.outcome]); continue;
    }
    // Other desks (the beat desks and the main run) work at the same time, and this package's check may be many minutes
    // old (the revise stage runs in between). If another desk submitted the same story meanwhile, the site refuses this
    // submission as a duplicate and counts the refusal toward the automatic pause, a counter shared by every desk; its
    // check (a dry run) counts nothing. So the check runs once more on exactly this body, and a package the site now
    // refuses is not sent (review of task NB). Only a clear answer holds it back; if the check cannot be run, the
    // submission goes ahead as before.
    const again = await api({ role: 'research', method: 'POST', path: '/packages/check', body });
    if (again.status === 422 || (again.status === 200 && again.body?.ok !== true)) {
      const reasons = Array.isArray(again.body?.reasons) ? again.body.reasons.map((x) => oneLine(x, 300)).filter(Boolean) : [];
      entry.recheck = { ok: false, reasons };
      entry.outcome = `not submitted: the site's check, run again just before submission, now refuses it (${reasons.slice(0, 2).join('; ') || errorOf(again)})`
        + (reasons.some((x) => /duplicate/i.test(x)) ? '; another desk has probably submitted or published the same story meanwhile' : '');
      out.push([id, entry.outcome]); continue;
    }
    const imageView = readText(path.join(d.runner, 'prepared', `img-${id}.json`));
    const r = await api({ role: 'research', method: 'POST', path: '/packages', body });
    if (r.status === 201 && r.body?.package?.id && /^[0-9a-f]{64}$/.test(r.body.package.content_hash ?? '')) {
      entry.package_id = r.body.package.id;
      entry.content_hash = r.body.package.content_hash;
      open.push([id, parsed]);
      if (entry.check.content_hash && entry.check.content_hash !== entry.content_hash) {
        // No frozen copy: the verifier would judge a cover text the site did not record. Withdrawn at the end.
        entry.final = true;
        entry.outcome = 'not published: the site recorded a different package from the one its check passed (the cover photo\'s alt text or caption changed in between)';
        out.push([id, entry.outcome]); continue;
      }
      entry.submitted_sha256 = sha256(body);
      fs.writeFileSync(path.join(d.submitted, `pkg-${id}.json`), body);
      // The photo facts the verifier must judge (review R2-73), frozen with the package.
      if (imageView !== null && JSON.parse(body).image_media_id) {
        fs.writeFileSync(path.join(d.submitted, `img-${id}.json`), imageView);
        entry.submitted_image_sha256 = sha256(imageView);
      } else {
        entry.submitted_image_sha256 = null;
      }
      delete entry.outcome;
      room--;
      beatRoom--;
      if (isMovementPackage(parsed)) { movementRoom--; movementsStored++; }
      out.push([id, `submitted as package ${entry.package_id}`]);
    } else if (nothingDone(r)) {
      entry.outcome = `not submitted: ${nothingDoneText(r)}`;
      out.push([id, entry.outcome]);
    } else if (unknownOutcome(r)) {
      entry.submit_unknown = true;
      open.push([id, parsed]);
      entry.outcome = 'outcome unknown at submit: the server may have stored it; not retried in this run (idempotency_outcome_unknown)';
      out.push([id, entry.outcome]);
    } else if (unclearOutcome(r)) {
      // The site may still store it. Never sent with a new key; the withdraw step asks once more with the SAME key, so
      // a package the site did store is found and taken back (review R2-29).
      entry.submit_unknown = true;
      open.push([id, parsed]);
      entry.submit_recheck = true;
      entry.outcome = `outcome unclear at submit (${errorOf(r)}): the server may have stored it; not sent again with a new key`;
      out.push([id, entry.outcome]);
    } else {
      entry.outcome = `refused at submit: ${errorOf(r)}`;
      out.push([id, entry.outcome]);
    }
  }
  saveState(d, state);
  return out;
}

// Packages that still need their own verification process: the PowerShell runner starts one Claude process per id,
// which can write only run/<date>/verify/<id>/ (review R2-71).
// round 'verify' lists first packages, round 'verify-r2' the packages written in the post-verify round; each round's
// processes write only their own folder (verify/<id>/ or verify-r2/<id>/).
export function toVerify({ d, round = 'verify' }) {
  const state = loadState(d);
  return packageIds(d).filter((id) => {
    const e = state.packages[id];
    return isObj(e) && roundOf(e) === round && e.package_id && !e.final && !e.verified && !state.stopped && isFile(path.join(d.submitted, `pkg-${id}.json`));
  });
}

// The verifier's file, read defensively. Returns null when it is not a usable verdict (missing, not an object, a list
// missing): that is "no valid verification", never sent. Otherwise the verdict is 'fail' unless the verifier wrote
// 'pass' AND every list is empty AND no page tried to instruct it AND (politics, accountability, opinion, or any package
// that claims a neutrality point) it confirmed each of those neutrality points itself AND (with a cover photo) it confirmed the photo (reviews R2-20, R2-72, R2-73). Every
// problem is sent to the server as an unsupported statement, so the refusal is recorded with its reason.
export function readVerdict(file, { pkg = null, image = null } = {}) {
  const v = readObj(file);
  if (!v || !['pass', 'fail'].includes(v.verdict) || !Array.isArray(v.unsupported_statements)) return null;
  const lists = { fabricated_or_unreachable: 'fabricated or unreachable source', date_problems: 'date problem', copy_problems: 'copying problem' };
  if (Object.keys(lists).some((k) => !Array.isArray(v[k]))) return null;
  const problems = v.unsupported_statements.map((s) => oneLine(s, 1000)).filter(Boolean);
  for (const [k, label] of Object.entries(lists)) for (const x of v[k]) problems.push(`${label}: ${oneLine(isObj(x) ? JSON.stringify(x) : x, 900) || '(unnamed)'}`);
  const inj = v.injection_seen;
  if (!(inj === undefined || inj === null || inj === false || inj === '' || (Array.isArray(inj) && inj.length === 0))) {
    problems.push(`a page tried to instruct the verifier: ${oneLine(Array.isArray(inj) ? inj.join(' ') : isObj(inj) ? JSON.stringify(inj) : inj, 500)}`);
  }
  const toConfirm = neutralityToConfirm(pkg);
  if (toConfirm.length) {
    if (!isObj(v.neutrality)) return null;
    const unconfirmed = toConfirm.filter((k) => v.neutrality[k] !== true);
    if (unconfirmed.length) problems.push(`the verifier did not confirm the neutrality checklist: ${unconfirmed.join(', ')}`);
  }
  if (image) {
    if (typeof v.image_ok !== 'boolean') return null;
    if (!v.image_ok) problems.push(`the verifier did not confirm the cover photo${v.image_notes ? ': ' + oneLine(v.image_notes, 500) : ''}`);
  }
  const list = [...new Set(problems)].slice(0, 50);
  return { verdict: list.length ? 'fail' : v.verdict, unsupported_statements: list, neutrality_notes: String(v.neutrality_notes ?? '').slice(0, 2000) };
}

// Record the independent verification (verify token) and publish (publish token), one package at a time.
export async function publish({ d, api, sleep = (s) => new Promise((r) => setTimeout(r, s * 1000)) }) {
  const state = loadState(d);
  const minGap = Math.max(0, Number(deskStatus(d).min_gap_seconds) || 0);
  const perWaitCap = Math.max(LIMITS.maxGapWaitSeconds, minGap + 60); // never longer than the owner's own gap
  // The waiting budget covers every publish step of the run (the post-verify round publishes a second time).
  let waited = Math.max(0, Number(state.gap_waited_seconds) || 0);
  const out = [];
  for (const id of packageIds(d)) {
    const entry = state.packages[id];
    if (!isObj(entry) || !entry.package_id || entry.final) continue;
    if (state.stopped) { entry.outcome = `not published: ${state.stopped}`; out.push([id, entry.outcome]); continue; }
    const frozenText = readText(path.join(d.submitted, `pkg-${id}.json`));
    const imageText = entry.submitted_image_sha256 ? readText(path.join(d.submitted, `img-${id}.json`)) : null;
    if (frozenText === null || sha256(frozenText) !== entry.submitted_sha256
      || (entry.submitted_image_sha256 && (imageText === null || sha256(imageText) !== entry.submitted_image_sha256))) {
      entry.final = true; entry.outcome = 'not published: the submitted copy was changed after submission';
      out.push([id, entry.outcome]); continue;
    }
    if (!entry.verified) {
      let pkg = null; let image = null;
      try { pkg = JSON.parse(frozenText); } catch { pkg = null; }
      try { image = imageText ? JSON.parse(imageText) : null; } catch { image = null; }
      // Only this round's own folder: the first package's verdict (verify/<id>/) is never read for a revised package.
      const verdict = readVerdict(path.join(d[roundOf(entry)], id, `ver-${id}.json`), { pkg, image });
      if (!verdict) { entry.outcome = 'not published: no valid verification'; out.push([id, entry.outcome]); continue; }
      const v = await api({ role: 'verify', method: 'POST', path: `/packages/${entry.package_id}/verification`,
        body: JSON.stringify({ ...verdict, content_hash: entry.content_hash }) });
      if (nothingDone(v)) {
        entry.final = true; entry.outcome = `not published: ${nothingDoneText(v)} at verification`;
        stopForNoAccount(state, v);
        out.push([id, entry.outcome]); saveState(d, state); continue;
      }
      if (unknownOutcome(v) || unclearOutcome(v)) {
        entry.final = true; entry.outcome = `outcome unknown at verification: not retried in this run (${errorOf(v)})`;
        out.push([id, entry.outcome]); saveState(d, state); continue;
      }
      if (v.status !== 200) {
        entry.final = true;
        entry.server_refused = v.status === 422;
        // The verdict's problems, for the post-verify revision round (the site's message names only the gate).
        if (v.status === 422 && v.body?.error?.code === 'verification_failed') entry.verifier_problems = verdict.unsupported_statements.slice(0, 50);
        entry.outcome = `refused at verification: ${errorOf(v)}${verdict.unsupported_statements.length ? ' — ' + verdict.unsupported_statements.slice(0, 3).join(' | ') : ''}`;
        out.push([id, entry.outcome]); saveState(d, state); continue;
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
      if (p.status === 429 && code === 'min_gap') {
        const wait = p.retryAfter ?? 120;
        if (wait <= perWaitCap && waited + wait <= LIMITS.maxTotalGapWaitSeconds) {
          waited += wait + 2; state.gap_waited_seconds = waited; saveState(d, state);
          await sleep(wait + 2); continue;
        }
      }
      if (nothingDone(p)) {
        // Still busy after nm-api's retries (or no system account): certainly not published, and not a refusal. Like
        // any other unfinished package it is withdrawn at the end of the run, so tomorrow's research may pick it again
        // (hand-off HO-8).
        entry.final = true; entry.server_busy = p.body?.error?.code === 'busy';
        entry.outcome = `not published: ${nothingDoneText(p)} at publication`;
        stopForNoAccount(state, p);
        break;
      }
      if (unknownOutcome(p) || unclearOutcome(p)) {
        // The story may be live: the withdraw step then gets "not_withdrawable" and says so (review R2-29).
        entry.final = true; entry.publish_unknown = true;
        entry.outcome = `outcome unknown at publish: not retried in this run (${errorOf(p)})`;
        break;
      }
      if (p.status === 429 && code === 'movement_daily_limit') {
        // Only movement stories are held: the rest of the run's stories may still be published. Final for the run
        // (review round 1, finding 12): it cannot publish before midnight, so it takes no general room later; the
        // withdraw step takes it back at the end.
        entry.final = true;
        entry.outcome = `held: movement daily limit reached (${oneLine(p.body?.error?.message ?? '', 200)})`;
        break;
      }
      if (p.status === 423 || p.status === 429) {
        state.stopped = `${code || 'held'} (${oneLine(p.body?.error?.message ?? 'publishing is held', 300)})`;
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

// The post-verify revision round (at most once per story per run). After the publish step, a story whose package the
// site refused at verification (422 verification_failed, with the verdict's problems recorded by publish()) gets one
// more chance: the verdict's problems become the reasons in checks/check-<id>.json (each prefixed "verifier: "), and the
// story's state is reset so prepare and submit treat it as a fresh package. The earlier package id, hashes and problems
// are kept in `history`; the earlier verdict is never reused: the new package is verified by a new process that writes
// verify-r2/<id>/, a folder the runner empties first, and publish() reads only that folder for it. A story that already
// had its round (`post_verify`) never gets another. Nothing is done (and no API call made) when no story needs it; the
// round is skipped when publishing stopped in this run, the desk is off or paused, or there is no room left today.
export async function postVerifyPrepare({ d, api }) {
  const state = loadState(d);
  const out = [];
  const due = packageIds(d).filter((id) => {
    const e = state.packages[id];
    return isObj(e) && e.package_id && e.server_refused && !e.post_verify && !isObj(e.post_verify_skipped)
      && Array.isArray(e.verifier_problems) && e.verifier_problems.some((p) => oneLine(p, 1000));
  });
  if (due.length === 0) return out;
  const skip = (why) => {
    for (const id of due) { state.packages[id].post_verify_skipped = { reason: why }; out.push([id, `no revision round: ${why}`]); }
    saveState(d, state);
    return out;
  };
  if (state.stopped) return skip(`publishing stopped in this run (${oneLine(state.stopped, 200)})`);
  // The desk as it is now (this run may have published stories since preflight): the room and the gap come from here.
  const status = await api({ role: 'research', method: 'GET', path: '/status' });
  const desk = status?.ok && isObj(status.body?.desk) ? status.body.desk : null;
  if (!desk) return skip(`the desk status could not be read (${errorOf(status)})`);
  writeJson(path.join(d.runner, 'status.json'), status.body);
  if (!desk.enabled || desk.paused) return skip(`the desk is ${desk.enabled ? 'paused' : 'switched off'}`);
  // Still waiting to be published in this run; a package without a valid verdict is withdrawn at the end, so it takes
  // no place today.
  const pending = Object.values(state.packages).filter((p) => isObj(p) && p.package_id && !p.final
    && p.outcome !== 'not published: no valid verification').length;
  const room = Math.max(0, Number(desk.remaining_today) || 0) - pending;
  if (room <= 0) return skip('no room left today');
  const beatRoom = beatLimit(d, state) - beatUsed(state);
  if (beatRoom <= 0) return skip(`this beat's share of today's stories is used (at most ${beatLimit(d, state)} in one beat run)`);
  // As prepare(): today's room + 5; on a beat desk never more than the beat's share + 3.
  const cap = Math.min(room + LIMITS.extraCandidates, d.beat ? beatLimit(d, state) + LIMITS.beatExtraCandidates : Infinity);
  const round = [];
  for (const id of due) {
    const e = state.packages[id];
    if (round.length >= cap) { e.post_verify_skipped = { reason: `at most ${cap} revisions (${cap < room + LIMITS.extraCandidates ? `this beat's share of ${beatLimit(d, state)} + ${LIMITS.beatExtraCandidates}` : `today's room + ${LIMITS.extraCandidates}`})` }; out.push([id, `no revision round: ${e.post_verify_skipped.reason}`]); continue; }
    const aside = path.join(d.runner, 'superseded', id, 'round-1');
    // A verdict folder for the new package that already exists (a crash, a hand-made file) is moved aside, or removed;
    // if neither works the story gets no round, so a stale file can never be read as the new verdict.
    const staleVerdicts = path.join(d['verify-r2'], id);
    if (fs.existsSync(staleVerdicts) && !moveAside(staleVerdicts, path.join(aside, 'stale-verify-r2'))) {
      e.post_verify_skipped = { reason: 'an old verdict folder could not be cleared' }; out.push([id, `no revision round: ${e.post_verify_skipped.reason}`]); continue;
    }
    for (const f of [`pkg-${id}.json`, `img-${id}.json`]) if (fs.existsSync(path.join(d.submitted, f))) moveAside(path.join(d.submitted, f), path.join(aside, f));
    const verdictText = readText(path.join(d.verify, id, `ver-${id}.json`));
    const problems = e.verifier_problems.map((p) => oneLine(p, 1000)).filter(Boolean).slice(0, 50);
    const history = Array.isArray(e.history) ? e.history.filter(isObj) : [];
    history.push({
      round: history.length + 1, package_id: e.package_id, content_hash: e.content_hash ?? null,
      submitted_sha256: e.submitted_sha256 ?? null, submitted_image_sha256: e.submitted_image_sha256 ?? null,
      verdict_file: `verify/${id}/ver-${id}.json`, verdict_sha256: verdictText === null ? null : sha256(verdictText),
      verifier_problems: problems, outcome: e.outcome ?? null,
    });
    for (const k of ['package_id', 'content_hash', 'submitted_sha256', 'submitted_image_sha256', 'prepared_sha256', 'final', 'verified',
      'server_refused', 'verifier_problems', 'outcome', 'submit_unknown', 'submit_recheck', 'withdrawn', 'withdraw_final',
      'withdraw_note', 'publish_unknown', 'server_busy', 'url', 'article_id']) delete e[k];
    const previous = history[history.length - 1].package_id;
    e.history = history;
    e.work_sha256 = null; // checked again even if the reporter changed nothing (prepare then sees the unchanged body)
    e.check = { ok: false, reasons: problems.map((p) => `verifier: ${p}`) };
    e.verify_dir = 'verify-r2';
    e.post_verify = { used: true, previous_package_id: previous, problems: problems.length };
    writeJson(path.join(d.checks, `check-${id}.json`), { id, ok: false, stage: 'verification', previous_package_id: previous, reasons: e.check.reasons, image: e.image ?? null });
    round.push(id);
    out.push([id, `revision round prepared: package ${previous} was refused by the verifier (${problems.length} problem(s))`]);
  }
  // The revise stage handles exactly these stories in its post-verify mode.
  writeJson(path.join(d.checks, 'post-verify-round.json'), { ids: round });
  saveState(d, state);
  return out;
}

// Stories of the post-verify round still waiting for their second package (none: newsroom.ps1 skips the round).
export function postVerifyPending({ d }) {
  const state = loadState(d);
  return packageIds(d).filter((id) => { const e = state.packages[id]; return isRevised(e) && !e.package_id && !e.submit_unknown; });
}

// Move a file or folder to `target` (rename, or copy then delete when it is held open). Returns false only when the
// source is still there afterwards.
function moveAside(source, target) {
  fs.mkdirSync(path.dirname(target), { recursive: true });
  const dest = fs.existsSync(target) ? `${target}-${Date.now()}` : target;
  try { fs.renameSync(source, dest); } catch {
    try { fs.cpSync(source, dest, { recursive: true }); } catch { /* the copy is evidence only */ }
    try { fs.rmSync(source, { recursive: true, force: true }); } catch { /* checked below */ }
  }
  return !fs.existsSync(source);
}

// At the end of every run: take back each package of this run that was not published (or sent to review), so it no
// longer counts as an open duplicate and tomorrow's research may pick the story again (contract change 5, R2-27).
// The reason is fixed per run date, so a repeated call uses the same Idempotency-Key. Packages of an earlier run of the
// same day whose withdrawal failed then are tried again. A submission whose answer was unclear is first asked once more
// with the same body, so the same Idempotency-Key: if the site stored it, its answer names the package (review R2-29).
export async function withdraw({ d, api, date }) {
  const state = loadState(d);
  const out = [];
  const earlier = Array.isArray(state.earlier) ? state.earlier.filter(isObj) : [];
  const items = [...Object.entries(state.packages).map(([id, e]) => [id, e, true]),
    ...earlier.map((e) => [`${oneLine(e.id, 40)} (earlier run ${e.run})`, e, false])];
  for (const [id, e, current] of items) {
    if (!isObj(e)) continue;
    if (current && e.submit_recheck && !e.package_id) {
      e.submit_recheck = false;
      const body = readText(path.join(d.runner, 'prepared', `pkg-${id}.json`));
      const r = body !== null && sha256(body) === e.prepared_sha256
        ? await api({ role: 'research', method: 'POST', path: '/packages', body }) : null;
      if (r?.status === 201 && Number.isInteger(r.body?.package?.id)) {
        e.package_id = r.body.package.id; e.final = true;
        e.outcome = `${e.outcome ?? 'outcome unclear at submit'}; the site did store it as package ${e.package_id}`;
      } else {
        e.withdraw_note = r === null ? 'the site may hold this story as an open package; it could not be asked again (the checked copy changed)'
          : r.status >= 400 && r.status < 500 && !unknownOutcome(r) && !unclearOutcome(r) ? `the site did not store it (${errorOf(r)})`
            : `the site may hold this story as an open package (asked again: ${errorOf(r)}); check Admin → Newsroom desk`;
        out.push([id, e.withdraw_note]); saveState(d, state); continue;
      }
    }
    if (!e.package_id || e.withdrawn || e.withdraw_final || e.server_refused) continue;
    if (e.outcome === 'published' || e.outcome === 'waiting for human review') continue;
    const r = await api({ role: 'research', method: 'POST', path: `/packages/${e.package_id}/withdraw`,
      body: JSON.stringify({ reason: `Not published by the end of the automated newsroom run of ${date}.` }) });
    if (r.status === 200) {
      e.withdrawn = true; e.final = true;
      if (!current) e.withdrawn_in_run = state.run_number ?? 1;
      out.push([id, `withdrawn (${oneLine(e.outcome ?? 'not finished', 200)})`]);
    } else if (r.status === 409 && r.body?.error?.code === 'not_withdrawable') {
      e.final = true; e.withdraw_final = true;
      e.withdraw_note = `the site says it cannot be withdrawn: ${oneLine(r.body?.error?.message ?? 'not_withdrawable', 300)}`
        + (e.publish_unknown ? ' (it was probably published; check the story in Admin)' : '');
      out.push([id, e.withdraw_note]);
    } else {
      if (unknownOutcome(r)) e.withdraw_final = true;
      e.withdraw_note = `withdrawal failed: ${errorOf(r)}`;
      out.push([id, e.withdraw_note]);
    }
    saveState(d, state);
  }
  saveState(d, state);
  return out;
}

export function readCorrection(file, allowedIds) {
  const id = Number(/corr-(\d+)\.json$/.exec(file)?.[1]);
  const c = readObj(file);
  if (!Number.isInteger(id) || !allowedIds.has(id) || !c) return null;
  const note = String(c.note ?? '').trim();
  const sources = Array.isArray(c.sources) ? [...new Set(c.sources.map(String).filter((u) => /^https:\/\/\S+$/.test(u) && u.length <= 2048))].slice(0, 8) : [];
  if (note.length < 20 || note.length > 1000 || sources.length === 0) return null;
  if (c.action === 'retraction') return { id, action: 'retraction', note, sources };
  if (CORRECTION_TYPES.includes(c.action)) return { id, action: c.action, note, sources };
  return null;
}

// The AI stories of the run's list: story id => the revision the list saw (null when the site did not say).
const allowedStories = (d) => {
  const listed = readObj(path.join(d.runner, 'recent-ai-stories.json'));
  const stories = Array.isArray(listed?.stories) ? listed.stories : [];
  return new Map(stories.filter((s) => isObj(s) && s.ai_generated).map((s) => [Number(s.id), Number.isInteger(s.revision) && s.revision > 0 ? s.revision : null]));
};

// Freeze each new proposal from the corrections stage (runner/corrections/corr-<id>.json) and list the ones that need
// their own independent check process (review R2-22). The check folder name carries a hash of the frozen text, so a
// check never covers text that changed after it.
export function correctionsToCheck({ d }) {
  const state = loadState(d);
  const allowed = allowedStories(d);
  const frozenDir = path.join(d.runner, 'corrections');
  fs.mkdirSync(frozenDir, { recursive: true });
  const out = [];
  // PR 79 round 3, PR79-R2-3: a story with a correction of unknown outcome on an earlier run date (it may already be on
  // the story) gets no new proposal, so a second public note can never go out under a new Idempotency-Key.
  const unknownBefore = unknownCorrectionsBefore(d);
  for (const f of listFiles(d.corrections).filter((x) => /^corr-\d+\.json$/.test(x)).sort()) {
    const prev = isObj(state.corrections[f]) ? state.corrections[f] : null;
    if (prev?.done) continue;
    // PR79-R2-1 and PR79-R2-3: a proposal already sent whose answer leaves it open with the same request (a retraction
    // whose note was "busy", or any outcome unknown) keeps its frozen copy and its check, so a later run sends the very
    // same body (the same Idempotency-Key) instead of a re-worded one that needs a new check.
    if (prev?.frozen_sha256 && (prev.unknown || (prev.sent && prev.action === 'retraction'))) continue;
    const c = readCorrection(path.join(d.corrections, f), allowed);
    if (!c) { state.corrections[f] = { done: true, outcome: 'ignored: invalid or not an AI story from the last 7 days' }; continue; }
    const earlier = unknownBefore.get(c.id);
    if (earlier) {
      state.corrections[f] = { story_id: c.id, action: c.action, done: true, outcome: `not proposed again: a correction to this story from ${earlier} has an unknown outcome (it may already be on the story); check the story by hand` };
      continue;
    }
    // PR 79 review, PR79-2: the frozen proposal names the story revision of this run's list, so it is part of what the
    // check covers (its folder name) and the site refuses the correction (409) if the story changed after it. Not for a
    // retraction (PR79-R2-1): unpublish sends no revision, and the take-down itself raises it.
    const revision = allowed.get(c.id);
    if (revision && c.action !== 'retraction') c.revision = revision;
    const text = JSON.stringify(c);
    const sha = sha256(text);
    fs.writeFileSync(path.join(frozenDir, f), text);
    const folder = `${c.id}-${sha.slice(0, 12)}`;
    state.corrections[f] = { story_id: c.id, action: c.action, frozen_sha256: sha, check_folder: folder, outcome: 'waiting for the independent check' };
    // Same text already checked (an earlier run of the day): no second check process.
    if (!isFile(path.join(d['corrections-check'], folder, `cchk-${c.id}.json`))) out.push({ story_id: c.id, folder });
  }
  saveState(d, state);
  return out;
}

// The independent check of one frozen correction: usable only if it is an object with a pass/fail verdict, a problems
// list and the list of sources it opened. It passes only when the verdict is pass, nothing is listed, no page tried to
// instruct it, and it opened every source the proposal cites.
export function readCorrectionCheck(file, frozen) {
  const v = readObj(file);
  if (!v || !['pass', 'fail'].includes(v.verdict) || !Array.isArray(v.problems) || !Array.isArray(v.checked_sources)) return null;
  const problems = v.problems.map((s) => oneLine(s, 300)).filter(Boolean);
  const inj = v.injection_seen;
  if (!(inj === undefined || inj === null || inj === false || inj === '' || (Array.isArray(inj) && inj.length === 0))) problems.push('a page tried to instruct the checker');
  const opened = new Set(v.checked_sources.map(String));
  const missed = frozen.sources.filter((u) => !opened.has(u));
  if (missed.length) problems.push(`the checker did not open: ${missed.map((u) => oneLine(u, 200)).join(', ')}`);
  return { pass: v.verdict === 'pass' && problems.length === 0, problems };
}

// A proposal left open ("not now") keeps state for its run date only (run/<date>/runner/state.json); the next day's
// log lists each one still open then as dropped (PR 79 review, PR79-3; see droppedCorrections), and the corrections
// stage proposes it again if it is still needed.
const OPEN = 'not filed yet:';
const OPEN_TAIL = '; dropped, with a line in the next day\'s log, if the day ends first';
const UNKNOWN = 'outcome unknown';
const UNKNOWN_TAIL = '; it may already be on the story, so only the same request is sent again (never a new proposal)';

// The earlier run dates of this desk, newest first, within the corrections stage's 7-day window (and a day's margin).
function earlierRunDates(desk, date) {
  const oldest = new Date(new Date(`${date}T00:00:00Z`).getTime() - 8 * 86400000).toISOString().slice(0, 10);
  try { return fs.readdirSync(path.join(desk, 'run')).filter((x) => /^\d{4}-\d{2}-\d{2}$/.test(x) && x < date && x >= oldest).sort().reverse(); } catch { return []; }
}

// PR79-R2-3: story id => the earliest run date whose state holds a correction to it with an unknown outcome.
function unknownCorrectionsBefore(d) {
  const desk = path.dirname(path.dirname(d.root));
  const out = new Map();
  for (const date of earlierRunDates(desk, path.basename(d.root))) {
    const s = readObj(path.join(desk, 'run', date, 'runner', 'state.json'));
    for (const c of Object.values(isObj(s?.corrections) ? s.corrections : {})) {
      if (isObj(c) && c.unknown === true && Number.isInteger(Number(c.story_id))) out.set(Number(c.story_id), date);
    }
  }
  return out;
}

// File the corrections and retractions whose independent check passed, within the limits for the whole run date
// (review R2-78): what earlier runs of the same day filed counts.
export async function corrections({ d, api }) {
  const state = loadState(d);
  const entries = Object.entries(state.corrections).filter(([, c]) => isObj(c));
  let filed = entries.filter(([, c]) => c.filed && c.action !== 'retraction').length;
  const out = [];
  // Set once the site answers that the desk is switched off or paused: no further correction is tried in this run.
  let deskStop = null;
  for (const [f, e] of entries.sort(([a], [b]) => a.localeCompare(b))) {
    if (e.done || !e.frozen_sha256) continue;
    const text = readText(path.join(d.runner, 'corrections', f));
    if (text === null || sha256(text) !== e.frozen_sha256) { e.outcome = 'not filed: the frozen copy is missing or changed'; out.push([f, e.outcome]); continue; }
    const c = JSON.parse(text);
    const check = readCorrectionCheck(path.join(d['corrections-check'], e.check_folder, `cchk-${c.id}.json`), c);
    if (!check) { e.outcome = 'not filed: no independent check'; out.push([f, e.outcome]); continue; }
    if (!check.pass) { e.done = true; e.outcome = `not filed: the independent check failed — ${check.problems.slice(0, 3).join(' | ')}`; out.push([f, e.outcome]); continue; }
    let r;
    if (c.action === 'retraction') {
      // PR 79 review, PR79-1: no count of the runner's own stops a retraction. Taking the story down is the safe
      // direction; the site files at most its daily number of retraction notes, and past it takes the story down,
      // skips only the note and pauses the desk (retraction_filed: false).
      r = await api({ role: 'publish', method: 'POST', path: `/stories/${c.id}/unpublish`, body: JSON.stringify({ reason: c.note, retraction: true }) });
    } else {
      if (deskStop) { if (!e.unknown) e.outcome = `${OPEN} not tried in this run (the site answered ${deskStop})${OPEN_TAIL}`; out.push([f, `${c.action} on story ${c.id}: ${e.outcome}`]); continue; }
      if (filed >= LIMITS.maxCorrectionsPerDay && !e.unknown) { e.outcome = `not filed: at most ${LIMITS.maxCorrectionsPerDay} corrections a day`; out.push([f, e.outcome]); continue; }
      // PR79-2: the revision the check covers; the site answers 409 conflict if the story changed since.
      r = await api({ role: 'publish', method: 'POST', path: `/stories/${c.id}/corrections`, body: JSON.stringify({ type: c.action, note: c.note, ...(Number.isInteger(c.revision) ? { revision: c.revision } : {}) }) });
      if (r.ok) filed++;
    }
    // Security audit 2026-12, NM-SEC-01: the site refuses corrections while the desk is switched off or paused (423) and
    // keeps its own daily limits (429). Those say "not now", not "never": the proposal stays open for a later run of the
    // same day. A switched-off or paused desk refuses every later correction too, so no more are tried in this run.
    const code = r?.body?.error?.code ?? '';
    e.sent = true;
    // PR 79 round 3, PR79-R2-3: an answer that does not say whether the site acted (a server error other than busy or
    // no_account, no answer, or the site's own "outcome unknown" for this key). The note may already be public, so the
    // entry stays open and is only ever sent again with this same body (the same Idempotency-Key).
    if (unclearOutcome(r) || unknownOutcome(r)) {
      e.unknown = true;
      e.filed = false;
      e.outcome = `${UNKNOWN} (${code || `HTTP ${r?.status ?? 'no answer'}`})${UNKNOWN_TAIL}`;
      saveState(d, state);
      out.push([f, `${c.action} on story ${c.id}: ${e.outcome}`]);
      continue;
    }
    const deskOff = r.status === 423 && ['desk_disabled', 'desk_paused'].includes(code);
    // PR79-2: the story changed after the check. The next run freezes the proposal with the new revision, so it needs
    // a new check before it can be filed. PR79-5: "busy" (and an answer that says nothing was done) is "not now" too.
    const notNow = deskOff || (r.status === 429 && /_daily_limit$/.test(code)) || (r.status === 409 && code === 'conflict') || nothingDone(r);
    if (notNow) {
      e.filed = false;
      e.outcome = code === 'conflict'
        ? `${OPEN} the story changed after the check, so a later run checks it again${OPEN_TAIL}`
        : `${OPEN} ${code || errorOf(r)}, tried again by a later run today${OPEN_TAIL}`;
      saveState(d, state);
      out.push([f, `${c.action} on story ${c.id}: ${e.outcome}`]);
      if (deskOff) deskStop = code;
      continue;
    }
    e.filed = Boolean(r.ok);
    if (r.ok) e.unknown = false;
    e.done = r.ok || (r.status >= 400 && r.status < 500);
    e.outcome = r.ok ? 'filed' : `refused: ${errorOf(r)}`;
    // The story was taken down, but the site could not add the retraction note (and paused the desk instead).
    if (r.ok && r?.body?.retraction_filed === false) e.outcome = 'taken down, but the site did not add the retraction note; the desk is paused';
    saveState(d, state);
    out.push([f, `${c.action} on story ${c.id}: ${e.outcome}`]);
  }
  saveState(d, state);
  return out;
}

// Pages that tried to instruct a stage, from any JSON file the stages wrote (one level of sub-folders deep). Folders
// named *.json, unreadable or huge files are skipped (review R2-74).
function injectionNotes(d) {
  const seen = new Set();
  const scan = (dir, depth) => {
    let names = [];
    try { names = fs.readdirSync(dir); } catch { return; }
    for (const name of names) {
      const full = path.join(dir, name);
      let st;
      try { st = fs.statSync(full); } catch { continue; }
      if (st.isDirectory() && depth > 0) { scan(full, depth - 1); continue; }
      if (!st.isFile() || !name.endsWith('.json') || st.size > 2_000_000) continue;
      const text = readText(full, 2_000_000);
      if (text === null) continue;
      for (const m of text.matchAll(/"injection_seen"\s*:\s*"(https?:\/\/[^"\s]{1,300})"/g)) seen.add(oneLine(m[1], 300));
    }
  };
  for (const dir of [d.work, d.verify, d['verify-r2'], d.corrections, d['corrections-check']]) scan(dir, 1);
  return [...seen];
}

// PR 79 review, PR79-3: the latest run date before `date` and its correction proposals that were still open (checked
// or waiting, never filed or refused for good) when that day ended. Reads files only.
export function droppedCorrections(desk, date) {
  let dates = [];
  try { dates = fs.readdirSync(path.join(desk, 'run')).filter((x) => /^\d{4}-\d{2}-\d{2}$/.test(x) && x < date).sort(); } catch { return { date: null, rows: [] }; }
  const prev = dates.at(-1);
  if (!prev) return { date: null, rows: [] };
  const s = readObj(path.join(desk, 'run', prev, 'runner', 'state.json'));
  const corr = isObj(s?.corrections) ? s.corrections : {};
  return { date: prev, rows: Object.entries(corr).filter(([, c]) => isObj(c) && !c.done && c.frozen_sha256).sort(([a], [b]) => a.localeCompare(b)) };
}

export function report({ d, desk, date }) {
  const state = loadState(d);
  const lines = [`\n## ${date} (automated newsroom v2)\n`];
  const counts = { published: 0, other: 0 };
  const ids = [...new Set([...packageIds(d), ...Object.keys(state.packages).filter((id) => ID.test(id))])];
  const dropped = new Set(listFiles(d.work).map((f) => /^dropped-(.+)\.json$/.exec(f)?.[1]).filter(Boolean));
  for (const id of ids) {
    try {
      const e = isObj(state.packages[id]) ? state.packages[id] : {};
      const pkg = readObj(path.join(d.runner, 'prepared', `pkg-${id}.json`)) || readObj(path.join(d.work, `pkg-${id}.json`)) || {};
      const headline = oneLine(pkg.headline ?? id, 160) || id;
      let tag; let detail;
      if (e.outcome === 'published') { tag = 'PUBLISHED'; detail = e.url ?? ''; counts.published++; }
      else if (e.withdrawn) { tag = 'WITHDRAWN'; detail = `${e.outcome ?? 'not finished'}; taken back so the story can be researched again`; counts.other++; }
      else if (e.outcome) {
        tag = e.outcome.startsWith('held') ? 'HELD' : 'NOT PUBLISHED';
        detail = oneLine(e.outcome, 380) + (e.withdraw_note ? `; ${oneLine(e.withdraw_note, 160)}` : '') + (isObj(e.post_verify_skipped) ? `; no revision round: ${oneLine(e.post_verify_skipped.reason, 200)}` : '');
        counts.other++;
      }
      else if (isRevised(e) && dropped.has(id)) { tag = 'NOT PUBLISHED'; detail = 'dropped in the revision round after the verifier refused it'; counts.other++; }
      else if (e.check && !e.check.ok) { tag = 'REFUSED BY CHECK'; detail = oneLine((Array.isArray(e.check.reasons) ? e.check.reasons : []).slice(0, 3).join('; '), 380); counts.other++; }
      else { tag = 'PENDING'; detail = 'not finished in this run'; counts.other++; }
      // The earlier package of a story revised after a verifier's refusal (post-verify round). Each part above is capped
      // on its own, so this note is never cut off the line by a long outcome.
      for (const h of (Array.isArray(e.history) ? e.history : []).filter(isObj)) {
        const listed = (Array.isArray(h.verifier_problems) ? h.verifier_problems : []).slice(0, 2).map((p) => oneLine(p, 150)).join(' | ');
        detail += `; revised once after the verifier refused package ${oneLine(h.package_id, 20)}${listed ? ` (${listed})` : ''}`;
      }
      const sources = (Array.isArray(pkg.sources) ? pkg.sources : []).map((s) => (isObj(s) ? oneLine(s.outlet, 80) : '')).filter(Boolean).join(', ');
      const photo = isObj(e.image) ? (e.image.ok ? 'photo attached' : `no photo (${oneLine(e.image.reason, 120)})`) : 'no photo';
      lines.push(`- [${tag}] **${headline}** — ${oneLine(pkg.section ?? '?', 40)} — ${oneLine(detail, 1000)} — ${photo} — sources: ${sources}`);
    } catch (err) {
      lines.push(`- [UNREADABLE] ${id}: ${oneLine(err?.message, 200)}`);
    }
  }
  for (const e of Array.isArray(state.earlier) ? state.earlier : []) {
    if (!isObj(e)) continue;
    if (e.withdrawn_in_run === (state.run_number ?? 1)) lines.push(`- [WITHDRAWN] ${oneLine(e.id, 40)} (from earlier run ${oneLine(e.run, 10)} today, package ${oneLine(e.package_id, 20)}) — taken back in this run`);
    else if (e.package_id && !e.withdrawn && !e.withdraw_final && !e.server_refused && e.withdraw_note) lines.push(`- [NOT WITHDRAWN] ${oneLine(e.id, 40)} (from earlier run ${oneLine(e.run, 10)} today) — ${oneLine(e.withdraw_note, 400)}`);
  }
  for (const f of listFiles(d.work).filter((x) => /^dropped-.+\.json$/.test(x))) {
    const dr = readObj(path.join(d.work, f)) || {};
    lines.push(`- [DROPPED] ${oneLine(dr.working_title ?? f, 160)} — ${oneLine(dr.reason ?? '', 300)}`);
  }
  for (const [f, c] of Object.entries(state.corrections)) if (isObj(c)) lines.push(`- [CORRECTIONS] ${oneLine(f, 60)}: ${oneLine(c.action ?? '', 20)} ${oneLine(c.outcome, 400)}`);
  // PR 79 review, PR79-3: proposals still open when the latest earlier run date ended are dropped; said once, here.
  const prev = droppedCorrections(desk, date);
  const reported = Array.isArray(state.dropped_reported) ? state.dropped_reported : [];
  if (prev.date && !reported.includes(prev.date)) {
    for (const [f, c] of prev.rows) {
      const what = `${oneLine(f, 60)} (${oneLine(c.action ?? '?', 20)} on story ${oneLine(c.story_id ?? '?', 20)}) from ${prev.date}`;
      // PR79-R2-3: an unknown outcome may already be public; it is never proposed again under a new key.
      if (c.unknown === true) lines.push(`- [CORRECTION OUTCOME UNKNOWN] ${what}: the site may already have filed it (last answer: ${oneLine(c.outcome, 300)}); it is not proposed again for this story; check the story by hand`);
      else lines.push(`- [CORRECTION DROPPED] ${what}: never filed (last outcome: ${oneLine(c.outcome, 300)}); the corrections stage proposes it again if it is still needed`);
    }
    state.dropped_reported = [...reported, prev.date];
    saveState(d, state);
  }
  for (const u of injectionNotes(d)) lines.push(`- [INJECTION SEEN] ${u}`);
  try { lines.push(...searchReportLines(d)); } catch (err) { lines.push(`- Search editor: its record could not be read (${oneLine(err?.message, 200)})`); }
  if (state.stopped) lines.push(`- Publishing stopped early: ${oneLine(state.stopped, 400)}`);
  lines.push(`\nSummary: ${counts.published} published, ${counts.other} not published.`);
  fs.appendFileSync(path.join(desk, 'NEWSROOM-LOG.md'), lines.join('\n') + '\n');
  return counts;
}

function parseArgs(argv) {
  const [command, ...rest] = argv;
  const opts = {};
  for (let i = 0; i < rest.length; i += 2) opts[rest[i].replace(/^--/, '')] = rest[i + 1];
  return { command, desk: opts.desk, date: opts.date, beat: opts.beat };
}

const COMMANDS = ['preflight', 'prepare', 'submit', 'to-verify', 'publish', 'post-verify-prepare', 'post-verify-pending', 'prepare-revised',
  'submit-revised', 'to-verify-revised', 'corrections-to-check', 'corrections', 'withdraw', 'report', 'movements-desk',
  'search-flags', 'search-review',
  'covers-list', 'covers-pending', 'covers-to-check', 'covers-propose', 'covers-verify', 'covers-submit', 'covers-report'];

async function main() {
  const { command, desk, date, beat } = parseArgs(process.argv.slice(2));
  if (!desk || !date || !COMMANDS.includes(command) || (beat !== undefined && !BEATS.includes(beat))) {
    process.stderr.write(`usage: node nm-run.mjs <${COMMANDS.join('|')}> --desk <folder> --date YYYY-MM-DD [--beat <${BEATS.join('|')}>]\n`);
    return 2;
  }
  const d = dirs(path.resolve(desk), date);
  if (beat) d.beat = beat;
  const api = (o) => apiCall(o);
  const print = (rows) => rows.forEach(([a, b]) => process.stdout.write(`${a}: ${b}\n`));
  // Covers for live stories without a photo (runner/covers.ps1, nm-covers.mjs): their own folders and state.
  if (command.startsWith('covers-')) {
    const c = coverDirs(path.resolve(desk), date);
    if (command === 'covers-list') { const r = await coversList({ c, api }); process.stdout.write(r.message + '\n'); return r.code; }
    if (command === 'covers-pending') coversPending({ c }).forEach((id) => process.stdout.write(`${id}\n`));
    if (command === 'covers-to-check') coversToCheck({ c }).forEach((x) => process.stdout.write(`${x.id} ${x.folder}\n`));
    if (command === 'covers-propose') print(await coversPropose({ c, api }));
    if (command === 'covers-verify') print(await coversVerify({ c, api }));
    if (command === 'covers-submit') print(await coversSubmit({ c, api }));
    if (command === 'covers-report') { const r = coversReport({ c, desk: path.resolve(desk), date }); process.stdout.write(`${r.added} covers added of ${r.total}\n`); }
    return 0;
  }
  // The search editor (nm-search.mjs), before the server's first check: the ids with something to rewrite, one per
  // line; then the review of what the search-edit stage rewrote. Packages already checked by the server are left alone.
  if (command === 'search-flags') {
    const state = loadState(d);
    const sent = (id) => isObj(state.packages[id]) && Boolean(state.packages[id].check || state.packages[id].package_id || state.packages[id].submit_unknown);
    searchFlags({ d, ids: packageIds(d), skip: sent }).forEach((id) => process.stdout.write(`${id}\n`));
    return 0;
  }
  if (command === 'search-review') { print(searchReview({ d })); return 0; }
  if (command === 'preflight') { const r = await preflight({ d, api, now: new Date() }); process.stdout.write(r.message + '\n'); return r.code; }
  if (command === 'prepare') print(await prepare({ d, api }));
  if (command === 'submit') print(await submit({ d, api }));
  // Lists for the PowerShell runner, one item per line: "<id>" and "<story id> <check folder>".
  if (command === 'to-verify') toVerify({ d }).forEach((id) => process.stdout.write(`${id}\n`));
  if (command === 'publish') print(await publish({ d, api }));
  // The post-verify revision round (see postVerifyPrepare).
  if (command === 'post-verify-prepare') print(await postVerifyPrepare({ d, api }));
  if (command === 'post-verify-pending') postVerifyPending({ d }).forEach((id) => process.stdout.write(`${id}\n`));
  if (command === 'prepare-revised') print(await prepare({ d, api, revisedOnly: true }));
  if (command === 'submit-revised') print(await submit({ d, api, revisedOnly: true }));
  if (command === 'to-verify-revised') toVerify({ d, round: 'verify-r2' }).forEach((id) => process.stdout.write(`${id}\n`));
  if (command === 'corrections-to-check') correctionsToCheck({ d }).forEach((x) => process.stdout.write(`${x.story_id} ${x.folder}\n`));
  if (command === 'corrections') print(await corrections({ d, api }));
  if (command === 'withdraw') print(await withdraw({ d, api, date }));
  // A list for the PowerShell runner: "movements" when the movements desk step runs today, nothing otherwise.
  if (command === 'movements-desk') { if (movementsDeskOn(d)) process.stdout.write('movements\n'); }
  if (command === 'report') { const c = report({ d, desk: path.resolve(desk), date }); process.stdout.write(`${c.published} published, ${c.other} not published\n`); }
  return 0;
}

if (process.argv[1] && /nm-run\.mjs$/.test(process.argv[1])) {
  main().then((code) => process.exit(code), (e) => { process.stderr.write(`runner error: ${oneLine(e?.message, 500)}\n`); process.exit(1); });
}
