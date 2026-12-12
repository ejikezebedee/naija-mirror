// nm-covers.mjs — the covers steps of the newsroom runner (owner, 2026-12-12: "a lot of already published news has no
// cover image"). Run through nm-run.mjs (`node nm-run.mjs covers-list ...`), never by an agent. Like the rest of the
// runner it is the only code that holds a token. A cover needs the same three tokens as a package, each for its own duty
// (the server refuses anything else): research proposes the photo, verify records the independent check, publish
// attaches it. The AI stages only read files the runner wrote and write JSON in their own folder.
//
// Steps (runner/covers.ps1 runs them in this order):
//   covers-list      publish token (read only): desk status, then the live AI stories without any image (GET
//                    /stories/uncovered); writes runner/covers/uncovered.json and runner/covers/story-<id>.json. Exit 10
//                    when the desk is switched off or paused.
//   covers-pending   no token: the story ids still waiting for a photo choice (one per line), also written to
//                    runner/covers/pending.json, the only list the covers stage works from; empty = skip the stage.
//   (AI stage `covers`: the image-rights agent writes covers/cover-<id>.json per pending story, a Commons photo or none.)
//   covers-to-check  no token: freezes each valid new choice as runner/covers/cover-<id>.json (a choice already frozen
//                    is kept, with its check) and prints "<id> <id>-<hash>" for each one that still needs its check.
//   (AI stage `check-cover`: one fresh cover-verifier process per frozen choice writes
//                    covers-check/<id>-<hash>/ccov-<id>.json.)
//   covers-propose   research token: each frozen choice whose check passed goes to POST /stories/<id>/cover-proposals
//                    with the story revision the runner read, at most COVER_LIMITS.maxCoversPerDay a day.
//   covers-verify    verify token: for each proposal, the check result is sent to POST /cover-proposals/<id>/verification
//                    bound to the proposal's content_hash, pass only if the site holds exactly the checked file page,
//                    alt text, caption and story revision.
//   covers-submit    publish token: each checked proposal goes to POST /stories/<id>/cover (the site keeps its own daily
//                    limit and refuses the cover if anything changed since the check).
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
// Answers that say nothing was done, so the same step may run again: 503 busy / no_account (as in nm-run.mjs), and 502
// commons_unavailable (the site could not reach Commons and stored nothing; it releases the Idempotency-Key).
const nothingDone = (r) => (r?.status === 503 && ['busy', 'no_account'].includes(r?.body?.error?.code))
  || (r?.status === 502 && r?.body?.error?.code === 'commons_unavailable');
const unclear = (r) => !r || r.status === 0 || (r.status >= 500 && !nothingDone(r))
  || (r.status === 409 && ['idempotency_in_progress', 'idempotency_outcome_unknown'].includes(r.body?.error?.code));

/**
 * The canonical title of a Wikimedia Commons file page address, or null for anything else (another host, no File:).
 * MediaWiki treats the namespace and the first letter of the name as case-insensitive and underscores as spaces; every
 * other letter is case-sensitive (File:Lagos_Skyline.jpg and File:Lagos_skyline.jpg are two different files).
 */
export function fileTitle(u) {
  const m = /^https:\/\/commons\.(?:m\.)?wikimedia\.org\/wiki\/File:([^?#\s]+)$/.exec(String(u ?? '').trim());
  if (!m) return null;
  let name;
  try { name = decodeURIComponent(m[1]); } catch { return null; }
  name = name.replace(/_/g, ' ').replace(/\s+/g, ' ').trim();
  return name ? `File:${name.charAt(0).toUpperCase()}${name.slice(1)}` : null;
}

export function coverDirs(desk, date) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) throw new Error('date must be YYYY-MM-DD');
  const root = path.join(desk, 'run', date);
  return { root, runner: path.join(root, 'runner', 'covers'), covers: path.join(root, 'covers'), check: path.join(root, 'covers-check') };
}
const ensure = (c) => { for (const k of ['runner', 'covers', 'check']) fs.mkdirSync(c[k], { recursive: true }); };

export function loadCoverState(c) {
  const s = readObj(path.join(c.runner, 'state.json')) || {};
  return { ...s, stories: isObj(s.stories) ? s.stories : {}, proposed: Number.isInteger(s.proposed) ? s.proposed : 0 };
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
    if (e.revision !== undefined && e.revision !== s.revision && !e.unclear && !e.media_id) {
      for (const k of ['done', 'frozen_sha256', 'check_folder', 'file_url', 'proposal', 'verified', 'no_photo']) delete e[k];
      e.outcome = 'story changed: choosing again';
    }
    e.revision = s.revision;
  }
  writeJson(path.join(c.runner, 'uncovered.json'), { stories });
  saveCoverState(c, state);
  return { code: 0, message: `${stories.length} live AI ${stories.length === 1 ? 'story has' : 'stories have'} no image` };
}

export function coversPending({ c }) {
  const state = loadCoverState(c);
  const ids = listed(c).map((s) => s.id).filter((id) => !state.stories[id]?.done && !state.stories[id]?.frozen_sha256);
  // The covers stage works from this list only, never from the whole uncovered list.
  writeJson(path.join(c.runner, 'pending.json'), { ids });
  return ids;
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
    // A choice frozen earlier today is kept with its check; a later file from the stage never replaces it.
    if (e.frozen_sha256) {
      const kept = readText(path.join(c.runner, `cover-${story.id}.json`));
      if (kept !== null && sha256(kept) === e.frozen_sha256) {
        if (!e.proposal && !isFile(path.join(c.check, e.check_folder, `ccov-${story.id}.json`))) out.push({ id: story.id, folder: e.check_folder });
        continue;
      }
      for (const k of ['frozen_sha256', 'check_folder', 'file_url']) delete e[k];
    }
    const file = path.join(c.covers, `cover-${story.id}.json`);
    if (!isFile(file)) { e.outcome = 'no photo choice was written'; continue; }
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

/** The independent check of one frozen choice: pass only with no problem, no page instruction, and the same file opened. */
export function readCoverCheck(file, frozen) {
  const v = readObj(file);
  if (!v || !['pass', 'fail'].includes(v.verdict) || !Array.isArray(v.problems)) return null;
  const problems = v.problems.map((s) => oneLine(s, 300)).filter(Boolean);
  const inj = v.injection_seen;
  if (!(inj === undefined || inj === null || inj === false || inj === '' || (Array.isArray(inj) && inj.length === 0))) problems.push('a page tried to instruct the checker');
  const checked = fileTitle(v.checked_file);
  if (checked === null || checked !== fileTitle(frozen.file_url)) problems.push('the checker did not open the chosen Commons file page');
  return { pass: v.verdict === 'pass' && problems.length === 0, problems };
}

// The frozen choice of a story and its check, or why it may not go on.
function frozenChoice(c, id, e) {
  const text = readText(path.join(c.runner, `cover-${id}.json`));
  if (text === null || sha256(text) !== e.frozen_sha256) return { stop: 'the frozen choice is missing or changed' };
  let cover;
  try { cover = JSON.parse(text); } catch { return { stop: 'the frozen choice is missing or changed' }; }
  const check = readCoverCheck(path.join(c.check, e.check_folder, `ccov-${id}.json`), cover);
  return { cover, check };
}

const answerOutcome = (r, e, label) => {
  if (nothingDone(r)) return { retry: true, outcome: `not sent: ${errorOf(r)}; nothing was done, tried again next run` };
  if (unclear(r)) { Object.assign(e, { done: true, unclear: true }); return { outcome: `outcome unclear at ${label} (${errorOf(r)}); check the story on the site` }; }
  e.done = true;
  return { outcome: `refused at ${label}: ${errorOf(r)}`, stop: r?.status === 423 };
};

/** Step 1 (research token): each frozen choice whose check passed is proposed, with the revision the runner read. */
export async function coversPropose({ c, api }) {
  const state = loadCoverState(c);
  const out = [];
  for (const [id, e] of Object.entries(state.stories).sort(([a], [b]) => Number(b) - Number(a))) {
    if (!isObj(e) || e.done || !e.frozen_sha256 || e.proposal) continue;
    const { cover, check, stop } = frozenChoice(c, id, e);
    if (stop) { e.done = true; e.outcome = `not sent: ${stop}`; out.push([id, e.outcome]); continue; }
    if (!check) { e.outcome = 'not sent: no independent check'; out.push([id, e.outcome]); continue; }
    if (!check.pass) { e.done = true; e.outcome = `not sent: the independent check failed: ${check.problems.slice(0, 3).join(' | ')}`; out.push([id, e.outcome]); continue; }
    if (state.proposed >= COVER_LIMITS.maxCoversPerDay) { e.outcome = `not sent: at most ${COVER_LIMITS.maxCoversPerDay} covers a day`; out.push([id, e.outcome]); continue; }
    const body = JSON.stringify({ file_url: cover.file_url, alt: cover.alt, ...(cover.caption ? { caption: cover.caption } : {}), ...(Number.isInteger(cover.revision) ? { revision: cover.revision } : {}) });
    const r = await api({ role: 'research', method: 'POST', path: `/stories/${Number(id)}/cover-proposals`, body });
    const p = r?.body?.proposal;
    if (r?.ok && isObj(p) && Number.isInteger(p.id) && /^[0-9a-f]{64}$/.test(String(p.content_hash))) {
      state.proposed++;
      const m = isObj(p.media) ? p.media : {};
      e.proposal = { id: p.id, content_hash: p.content_hash, story_revision: p.story_revision ?? null, media_id: m.id ?? null,
        source_url: typeof m.source_url === 'string' ? m.source_url : null, alt: typeof m.alt === 'string' ? m.alt : null,
        caption: typeof m.caption === 'string' ? m.caption : null, credit: oneLine(m.credit, 160) };
      e.outcome = 'proposed: waiting for the verify token';
    } else if (r?.ok) {
      Object.assign(e, { done: true, unclear: true, outcome: 'outcome unclear at proposal (the site\'s answer named no proposal); check the story on the site' });
    } else {
      const a = answerOutcome(r, e, 'proposal');
      e.outcome = a.outcome;
      if (a.stop) { saveCoverState(c, state); out.push([id, e.outcome]); break; }
    }
    saveCoverState(c, state);
    out.push([id, e.outcome]);
  }
  saveCoverState(c, state);
  return out;
}

/**
 * Step 2 (verify token): the check result for each proposal, bound to its content hash. Pass only when the check passed
 * and the site holds exactly the checked file page, alt text, caption and story revision; otherwise fail, which refuses
 * the proposal on the site for good.
 */
export async function coversVerify({ c, api }) {
  const state = loadCoverState(c);
  const out = [];
  for (const [id, e] of Object.entries(state.stories).sort(([a], [b]) => Number(b) - Number(a))) {
    if (!isObj(e) || e.done || !isObj(e.proposal) || e.verified) continue;
    const { cover, check, stop } = frozenChoice(c, id, e);
    const problems = [];
    if (stop) problems.push(stop);
    else if (!check || !check.pass) problems.push('the independent check did not pass', ...(check?.problems ?? []).slice(0, 3));
    else {
      const p = e.proposal;
      if (fileTitle(p.source_url) === null || fileTitle(p.source_url) !== fileTitle(cover.file_url)) problems.push('the site holds another Commons file page than the one checked');
      if (p.alt !== cover.alt) problems.push('the site holds other alt text than the one checked');
      if ((p.caption ?? '') !== (cover.caption ?? '')) problems.push('the site holds another caption than the one checked');
      if (Number.isInteger(cover.revision) && p.story_revision !== cover.revision) problems.push('the proposal is for another revision of the story');
    }
    const verdict = problems.length === 0 ? 'pass' : 'fail';
    const body = JSON.stringify({ verdict, problems: problems.map((x) => oneLine(x, 300)), content_hash: e.proposal.content_hash });
    const r = await api({ role: 'verify', method: 'POST', path: `/cover-proposals/${Number(e.proposal.id)}/verification`, body });
    const status = r?.body?.proposal?.status;
    if (r?.ok && status === 'verified') {
      e.verified = true; e.outcome = 'checked: waiting for the publish token';
    } else if (r?.ok && status === 'refused') {
      Object.assign(e, { done: true, outcome: `not sent: ${problems.slice(0, 3).join(' | ') || 'the check was refused'}` });
    } else if (r?.ok) {
      Object.assign(e, { done: true, unclear: true, outcome: 'outcome unclear at the check (the site\'s answer named no status)' });
    } else {
      e.outcome = answerOutcome(r, e, 'the check').outcome;
    }
    saveCoverState(c, state);
    out.push([id, e.outcome]);
  }
  saveCoverState(c, state);
  return out;
}

/** Step 3 (publish token): each checked proposal is attached; the site checks everything again and keeps its own limit. */
export async function coversSubmit({ c, api }) {
  const state = loadCoverState(c);
  const out = [];
  for (const [id, e] of Object.entries(state.stories).sort(([a], [b]) => Number(b) - Number(a))) {
    if (!isObj(e) || e.done || !isObj(e.proposal) || !e.verified) continue;
    const r = await api({ role: 'publish', method: 'POST', path: `/stories/${Number(id)}/cover`, body: JSON.stringify({ proposal_id: Number(e.proposal.id) }) });
    if (r?.ok) {
      const media = r.body?.proposal?.media ?? {};
      Object.assign(e, { done: true, media_id: media.id ?? e.proposal.media_id ?? null, outcome: `cover added (media ${oneLine(media.id ?? e.proposal.media_id, 20)}, ${oneLine(media.credit ?? e.proposal.credit, 160)})` });
    } else if (r?.status === 429 && r?.body?.error?.code === 'cover_daily_limit') {
      e.outcome = `not sent: ${errorOf(r)}`;
      saveCoverState(c, state); out.push([id, e.outcome]); break;
    } else {
      const a = answerOutcome(r, e, 'attachment');
      e.outcome = a.outcome;
      if (a.stop) { saveCoverState(c, state); out.push([id, e.outcome]); break; }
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
