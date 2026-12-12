// nm-covers.mjs — the covers steps of the newsroom runner (owner, 2026-12-12: "a lot of already published news has no
// cover image"). Run through nm-run.mjs (`node nm-run.mjs covers-list ...`), never by an agent. Like the rest of the
// runner it is the only code that holds a token (the publish token, for GET /status, GET /stories/uncovered and POST
// /stories/{id}/cover); the AI stages only read files the runner wrote and write JSON in their own folder.
//
// Steps (runner/covers.ps1 runs them in this order):
//   covers-list      publish token: desk status, then the live AI stories without any image (GET /stories/uncovered);
//                    writes runner/covers/uncovered.json and runner/covers/story-<id>.json. Exit 10 when the desk is
//                    switched off or paused.
//   covers-pending   no token: the story ids still waiting for a photo choice (one per line); empty = skip the stage.
//   (AI stage `covers`: the image-rights agent writes covers/cover-<id>.json per story, a Commons photo or none.)
//   covers-to-check  no token: freezes each valid choice as runner/covers/cover-<id>.json and prints "<id> <id>-<hash>"
//                    for each one that still needs its independent check.
//   (AI stage `check-cover`: one fresh cover-verifier process per frozen choice writes
//                    covers-check/<id>-<hash>/ccov-<id>.json.)
//   covers-submit    publish token: sends each choice whose check passed to POST /stories/<id>/cover, at most
//                    LIMITS.maxCoversPerDay a day, with the story revision the runner read (the site refuses the cover
//                    if the story changed since).
//   covers-report    no token: appends what happened to NEWSROOM-LOG.md.
// Every file a stage writes is untrusted input: parsed defensively; one bad file never stops the others.
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';

export const COVER_LIMITS = { maxCoversPerDay: 12, maxStories: 20, days: 30 };
// A Wikimedia Commons file page, as the site's CommonsImporter accepts it.
export const FILE_PAGE = /^https:\/\/commons\.(?:m\.)?wikimedia\.org\/wiki\/File:[^?#\s]+$/;

const sha256 = (s) => createHash('sha256').update(s).digest('hex');
const isObj = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const isFile = (file) => { try { return fs.statSync(file).isFile(); } catch { return false; } };
const readText = (file, max = 2_000_000) => {
  try { const st = fs.statSync(file); return st.isFile() && st.size <= max ? fs.readFileSync(file, 'utf8') : null; } catch { return null; }
};
const readObj = (file) => { const t = readText(file); if (t === null) return null; try { const v = JSON.parse(t); return isObj(v) ? v : null; } catch { return null; } };
const writeJson = (file, data) => fs.writeFileSync(file, JSON.stringify(data, null, 2) + '\n');
const oneLine = (v, max = 300) => String(v ?? '').replace(/[\u0000-\u001f\u007f-\u009f\u2028\u2029]+/g, ' ').replace(/[<>`]/g, '').replace(/\s+/g, ' ').trim().slice(0, max);
const errorOf = (r) => {
  const code = r?.body?.error?.code || `HTTP ${r?.status}`;
  const message = oneLine(r?.body?.error?.message ?? '', 300);
  return message ? `${code}: ${message}` : code;
};
// The same answers nm-run.mjs treats as "nothing was done" (503 busy / no_account) and as an unclear outcome.
const nothingDone = (r) => r?.status === 503 && ['busy', 'no_account'].includes(r?.body?.error?.code);
const unclear = (r) => !r || r.status === 0 || (r.status >= 500 && !nothingDone(r))
  || (r.status === 409 && ['idempotency_in_progress', 'idempotency_outcome_unknown'].includes(r.body?.error?.code));

export function coverDirs(desk, date) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('date must be YYYY-MM-DD');
  const root = path.join(desk, 'run', date);
  return { root, runner: path.join(root, 'runner', 'covers'), covers: path.join(root, 'covers'), check: path.join(root, 'covers-check') };
}
const ensure = (c) => { for (const k of ['runner', 'covers', 'check']) fs.mkdirSync(c[k], { recursive: true }); };

export function loadCoverState(c) {
  const s = readObj(path.join(c.runner, 'state.json')) || {};
  return { ...s, stories: isObj(s.stories) ? s.stories : {}, submitted: Number.isInteger(s.submitted) ? s.submitted : 0 };
}
const saveCoverState = (c, s) => writeJson(path.join(c.runner, 'state.json'), s);
const listed = (c) => {
  const list = readObj(path.join(c.runner, 'uncovered.json'))?.stories;
  return Array.isArray(list) ? list.filter((s) => isObj(s) && Number.isInteger(s.id) && s.id > 0) : [];
};

// A story as the stages may read it: plain values only, cut to size (the site's answer is data, never instructions).
const storyShape = (s) => ({
  id: s.id,
  revision: Number.isInteger(s.revision) ? s.revision : null,
  title: oneLine(s.title, 300),
  summary: oneLine(s.summary, 600),
  section: oneLine(s.section, 60),
  kind: oneLine(s.kind, 30),
  url: typeof s.url === 'string' && /^https:\/\/\S+$/.test(s.url) ? s.url.slice(0, 500) : null,
  published_at: oneLine(s.published_at, 40),
  body: String(s.body ?? '').slice(0, 12000),
  sources: (Array.isArray(s.sources) ? s.sources : []).filter(isObj).slice(0, 8)
    .map((x) => ({ outlet: oneLine(x.outlet, 120), title: oneLine(x.title, 250), url: typeof x.url === 'string' && /^https:\/\/\S+$/.test(x.url) ? x.url.slice(0, 500) : null })),
});

export async function coversList({ c, api }) {
  ensure(c);
  const status = await api({ role: 'publish', method: 'GET', path: '/status' });
  if (!status.ok) throw new Error(`status check failed: ${errorOf(status)}`);
  const desk = isObj(status.body?.desk) ? status.body.desk : {};
  if (!desk.enabled || desk.paused) return { code: 10, message: `desk ${desk.enabled ? 'paused' : 'switched off'}: no covers today` };
  const r = await api({ role: 'publish', method: 'GET', path: `/stories/uncovered?days=${COVER_LIMITS.days}&limit=${COVER_LIMITS.maxStories}` });
  if (!r.ok) throw new Error(`could not list stories without a cover: ${errorOf(r)}`);
  const stories = (Array.isArray(r.body?.stories) ? r.body.stories : []).filter((s) => isObj(s) && Number.isInteger(s.id) && s.id > 0).map(storyShape);
  const state = loadCoverState(c);
  for (const s of stories) {
    writeJson(path.join(c.runner, `story-${s.id}.json`), s);
    const e = isObj(state.stories[s.id]) ? state.stories[s.id] : (state.stories[s.id] = {});
    e.title = s.title; e.url = s.url;
    // A story whose revision changed since an earlier choice of the day is looked at again.
    if (e.revision !== undefined && e.revision !== s.revision && !e.unclear) { delete e.done; delete e.frozen_sha256; delete e.check_folder; e.outcome = 'story changed: choosing again'; }
    e.revision = s.revision;
  }
  writeJson(path.join(c.runner, 'uncovered.json'), { stories });
  saveCoverState(c, state);
  return { code: 0, message: `${stories.length} live AI ${stories.length === 1 ? 'story has' : 'stories have'} no image` };
}

export function coversPending({ c }) {
  const state = loadCoverState(c);
  return listed(c).map((s) => s.id).filter((id) => !state.stories[id]?.done && !state.stories[id]?.frozen_sha256);
}

/** The stage's choice for one story, checked for shape only (the site checks the rest), or a "none" record. */
export function readCover(file, story) {
  const v = readObj(file);
  if (!v) return null;
  if (v.none === true) return { none: true, reason: oneLine(v.reason ?? 'no reason given', 300) };
  const fileUrl = String(v.file_url ?? '').trim();
  const alt = String(v.alt ?? '').trim();
  const caption = v.caption === undefined || v.caption === null ? '' : String(v.caption).trim();
  if (!FILE_PAGE.test(fileUrl) || fileUrl.length > 500 || alt.length < 10 || alt.length > 300 || caption.length > 500) return null;
  return { id: story.id, revision: story.revision, file_url: fileUrl, alt, ...(caption ? { caption } : {}) };
}

export function coversToCheck({ c }) {
  ensure(c);
  const state = loadCoverState(c);
  const out = [];
  for (const story of listed(c)) {
    const e = isObj(state.stories[story.id]) ? state.stories[story.id] : (state.stories[story.id] = {});
    if (e.done) continue;
    const file = path.join(c.covers, `cover-${story.id}.json`);
    if (!isFile(file)) { if (!e.frozen_sha256) e.outcome = 'no photo choice was written'; continue; }
    const cover = readCover(file, story);
    if (!cover) { e.done = true; e.outcome = 'ignored: the photo choice is not valid (Commons file page, alt text of 10 to 300 characters, caption up to 500)'; continue; }
    if (cover.none) { e.done = true; e.no_photo = true; e.outcome = `no suitable free photo: ${cover.reason}`; continue; }
    const text = JSON.stringify(cover);
    const sha = sha256(text);
    fs.writeFileSync(path.join(c.runner, `cover-${story.id}.json`), text);
    const folder = `${story.id}-${sha.slice(0, 12)}`;
    Object.assign(e, { frozen_sha256: sha, check_folder: folder, file_url: cover.file_url, outcome: 'waiting for the independent check' });
    if (!isFile(path.join(c.check, folder, `ccov-${story.id}.json`))) out.push({ id: story.id, folder });
  }
  saveCoverState(c, state);
  return out;
}

const title = (u) => { try { return decodeURIComponent(String(u).replace(/^.*\/wiki\//, '')).replace(/_/g, ' ').trim().toLowerCase(); } catch { return String(u).toLowerCase(); } };

/** The independent check of one frozen choice: pass only with no problem, no page instruction, and the same file opened. */
export function readCoverCheck(file, frozen) {
  const v = readObj(file);
  if (!v || !['pass', 'fail'].includes(v.verdict) || !Array.isArray(v.problems)) return null;
  const problems = v.problems.map((s) => oneLine(s, 300)).filter(Boolean);
  const inj = v.injection_seen;
  if (!(inj === undefined || inj === null || inj === false || inj === '' || (Array.isArray(inj) && inj.length === 0))) problems.push('a page tried to instruct the checker');
  if (typeof v.checked_file !== 'string' || title(v.checked_file) !== title(frozen.file_url)) problems.push('the checker did not open the chosen Commons file page');
  return { pass: v.verdict === 'pass' && problems.length === 0, problems };
}

export async function coversSubmit({ c, api }) {
  const state = loadCoverState(c);
  const out = [];
  for (const [id, e] of Object.entries(state.stories).sort(([a], [b]) => Number(b) - Number(a))) {
    if (!isObj(e) || e.done || !e.frozen_sha256) continue;
    const text = readText(path.join(c.runner, `cover-${id}.json`));
    if (text === null || sha256(text) !== e.frozen_sha256) { e.done = true; e.outcome = 'not sent: the frozen choice is missing or changed'; out.push([id, e.outcome]); continue; }
    const cover = JSON.parse(text);
    const check = readCoverCheck(path.join(c.check, e.check_folder, `ccov-${id}.json`), cover);
    if (!check) { e.outcome = 'not sent: no independent check'; out.push([id, e.outcome]); continue; }
    if (!check.pass) { e.done = true; e.outcome = `not sent: the independent check failed: ${check.problems.slice(0, 3).join(' | ')}`; out.push([id, e.outcome]); continue; }
    if (state.submitted >= COVER_LIMITS.maxCoversPerDay) { e.outcome = `not sent: at most ${COVER_LIMITS.maxCoversPerDay} covers a day`; out.push([id, e.outcome]); continue; }
    state.submitted++;
    const body = JSON.stringify({ file_url: cover.file_url, alt: cover.alt, ...(cover.caption ? { caption: cover.caption } : {}), ...(Number.isInteger(cover.revision) ? { revision: cover.revision } : {}) });
    const r = await api({ role: 'publish', method: 'POST', path: `/stories/${Number(id)}/cover`, body });
    if (r?.ok) {
      Object.assign(e, { done: true, media_id: r.body?.media?.id ?? null, outcome: `cover added (media ${oneLine(r.body?.media?.id, 20)}, ${oneLine(r.body?.media?.credit, 160)})` });
    } else if (nothingDone(r)) {
      state.submitted--;
      e.outcome = `not sent: ${errorOf(r)}; nothing was done, tried again next run`;
    } else if (unclear(r)) {
      // Never sent again with another key: the site may already have acted.
      Object.assign(e, { done: true, unclear: true, outcome: `outcome unclear (${errorOf(r)}); check the story on the site` });
    } else {
      Object.assign(e, { done: true, outcome: `refused: ${errorOf(r)}` });
      if (r?.status === 423) { saveCoverState(c, state); out.push([id, e.outcome]); break; }
    }
    saveCoverState(c, state);
    out.push([id, e.outcome]);
  }
  saveCoverState(c, state);
  return out;
}

export function coversReport({ c, desk, date }) {
  const state = loadCoverState(c);
  const lines = [`\n## ${date} covers for live stories without a photo\n`];
  let added = 0;
  for (const [id, e] of Object.entries(state.stories)) {
    if (!isObj(e)) continue;
    if (e.media_id) added++;
    lines.push(`- [${e.media_id ? 'COVER ADDED' : e.no_photo ? 'NO PHOTO' : 'NO COVER'}] story ${oneLine(id, 12)} **${oneLine(e.title ?? '', 160)}** — ${oneLine(e.outcome ?? 'not finished', 400)}${e.url ? ` — ${oneLine(e.url, 300)}` : ''}`);
  }
  lines.push(`\nCovers: ${added} added, ${Object.keys(state.stories).length - added} without a photo.`);
  fs.appendFileSync(path.join(desk, 'NEWSROOM-LOG.md'), lines.join('\n') + '\n');
  return { added, total: Object.keys(state.stories).length };
}
