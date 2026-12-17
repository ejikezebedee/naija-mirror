// nm-search.mjs — the search editor's fixed checks (owner, 2026-12-17: "Assign an agent or sub-agent that its job is to
// rewrite any news that will become an issue with google search"). No AI, no network, no keys.
//
// Two runner steps, around the AI stage `search-edit` (commands/search-edit.md, agents/search-editor.md), after the
// research and movements stages and before the server's first check (nm-run.mjs prepare):
//   search-flags   for every new package in work/, lists what would trouble Google Search / Google News: wording shared
//                  with a source excerpt (9 or more words in a row; the server refuses 12), a headline that credits a
//                  newspaper ("Punch reports ...", "according to ..."), a thin body, headline and summary rules, relative
//                  days. Writes runner/search/flags-<id>.json, keeps a frozen copy of work/ in runner/search/before/,
//                  and prints the ids that have something to rewrite (one per line, for the runner's list).
//   search-review  after the stage: checks each rewritten package against its frozen copy with fixed rules (only the
//                  headline, summary, body and claim texts may change; no new figure, quotation, link or source; the
//                  server's lengths and copy limit still met; the credit the server requires kept). A rewrite that
//                  breaks a rule is undone (the frozen package goes back to work/): a story is never dropped or harmed
//                  by this stage. Any other file the stage changed or added in work/ is put back or removed. Records
//                  before/after figures in runner/search/result-<id>.json and runner/search/summary.json for the log.
// Each package gets one pass per run: a package with a frozen copy is never flagged again (no loops).
//
// The copy check follows the server's G5 (app/Services/Newsroom/TextChecks.php copiedRun, unquoted, words): texts as
// readers see them, lower-cased words with punctuation dropped, quotations exempt when a speech word is in the same
// sentence. It is an approximation (the server renders the body with its Markdown renderer); the server stays the
// authority and the margin (9 here, 12 there) covers the difference.
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';

export const SEARCH = {
  copyFlagWords: 9,        // flag a run this long (skill margin: at most 8 words the same as any excerpt)
  serverCopyWords: 12,     // config/newsroom_api.php gates.copy_run_words
  thinWords: 300,          // a body shorter than this is a thin retelling for Google (median was ~199 on 2026-12-17)
  headline: { min: 30, max: 110 },
  summary: { min: 70, max: 200 },
  body: { min: 150, max: 2000 },
};
// Only these keys of a package may change in the search edit; inside `claims` only a claim's `text`, and new
// background claims may be added (see reviewPackage).
const EDITABLE = new Set(['headline', 'summary', 'body', 'claims']);
const ID = /^[a-z0-9][a-z0-9-]{0,39}$/;
const ITEM_ID = /^[A-Za-z0-9_-]{1,40}$/;
// The files of work/ the runner reads (nm-run.mjs packageIds, prepare, report).
const RUNNER_READS = /^(?:(?:pkg|img|dropped)-.+\.json|(?:movement-)?candidates\.json)$/;

const isObj = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const sha256 = (s) => createHash('sha256').update(s).digest('hex');
const isFile = (f) => { try { return fs.lstatSync(f).isFile(); } catch { return false; } };
const readText = (f, max = 5_000_000) => { try { const st = fs.lstatSync(f); return st.isFile() && st.size <= max ? fs.readFileSync(f, 'utf8') : null; } catch { return null; } };
const readObj = (f) => { const t = readText(f); if (t === null) return null; try { const v = JSON.parse(t); return isObj(v) ? v : null; } catch { return null; } };
const writeJson = (f, data) => fs.writeFileSync(f, JSON.stringify(data, null, 2) + '\n');
const listFiles = (dir) => { try { return fs.readdirSync(dir).filter((f) => isFile(path.join(dir, f))); } catch { return []; } };
const oneLine = (v, max = 300) => String(v ?? '').replace(/[\u0000-\u001f\u007f-\u009f\u2028\u2029]+/g, ' ').replace(/[<>`]/g, '').replace(/\s+/g, ' ').trim().slice(0, max);
const str = (v) => (typeof v === 'string' ? v : '');

// ---------------------------------------------------------------------------------------------------------------
// Text as the server reads it (TextChecks)

// clean(): NFKC, invisible characters removed.
export function clean(text) {
  return String(text ?? '').normalize('NFKC').replace(/[\u00AD\u180E\u200B-\u200F\u202A-\u202E\u2060-\u2064\u2066-\u2069\uFEFF]/g, '');
}
export function words(text) {
  return clean(text).toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(Boolean);
}
export const normalised = (text) => words(text).join(' ');
const withoutAddresses = (text) => String(text ?? '').replace(/(?<![\p{L}\p{N}])(?:(?:https?|ftp):\/\/|www\.)[^\s<>()[\]]+/giu, ' ');

const LINK = String.raw`(?:\[[^\[\]\n]+\]\(\s*<?[^()\s<>]+>?(?:\s+"[^"\n]*")?\s*\)|<https?:\/\/[^>\s]+>|https?:\/\/[^\s,;]+)`;
const SOURCES_LINE = new RegExp(String.raw`^[ \t*_]*sources?[*_]*[ \t]*:[ \t*_]*${LINK}(?:[ \t]*(?:[,;|·•]|and)[ \t]*${LINK})*[ \t*_.]*$`, 'iu');
const DISCLOSURE = normalised('This report was prepared with AI assistance and checked against the sources listed.');
// The body without its closing "Sources:" line of links (and the old AI sentence), as TextChecks::withoutClosingLines.
export function withoutClosingLines(markdown) {
  const lines = String(markdown ?? '').split(/\r\n|\n|\r/);
  while (lines.length > 0) {
    const last = lines[lines.length - 1];
    if (last.trim() === '' || SOURCES_LINE.test(last) || normalised(last) === DISCLOSURE) { lines.pop(); continue; }
    break;
  }
  return lines.join('\n');
}
// The closing lines themselves (kept unchanged by the search edit).
export function closingLines(markdown) {
  const all = String(markdown ?? '').split(/\r\n|\n|\r/);
  const kept = withoutClosingLines(markdown).split(/\r\n|\n|\r/).length;
  return all.slice(kept).join('\n').trim();
}
// The body as readers see it, approximately: Markdown links become their text, images and HTML tags go, addresses go.
export function readerBody(markdown) {
  let t = withoutClosingLines(markdown);
  t = t.replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1').replace(/\[([^\]]+)\]\([^)]*\)/g, '$1').replace(/<[a-zA-Z/!?][^>]*>/g, '');
  t = t.replace(/^[ \t]{0,3}(?:#{1,6}[ \t]+|>[ \t]?|[-*+][ \t]+|\d+[.)][ \t]+)/gm, '');
  return withoutAddresses(t);
}
export function readerTexts(pkg) {
  return { headline: withoutAddresses(str(pkg.headline)), summary: withoutAddresses(str(pkg.summary)), body: readerBody(str(pkg.body)) };
}

const QUOTATION_PATTERNS = [
  /"([^"]+)"/gu, /“([^“”]+)”/gu, /”([^“”]+)”/gu, /“([^“”"]+)"/gu, /"([^“”"]+)”/gu, /„([^„“”]+)[“”]/gu, /‟([^‟“”]+)”/gu,
  /«([^«»]+)»/gu, /»([^«»]+)«/gu, /‹([^‹›]+)›/gu, /›([^‹›]+)‹/gu, /「([^「」]+)」/gu, /『([^『』]+)』/gu, /〝([^〝〞〟]+)[〞〟]/gu,
];
const SINGLE_QUOTATION_PATTERNS = [
  /(?<![\p{L}\p{N}])‘(?!\p{N})((?:[^‘’]|’(?=\p{L}))+)’(?![\p{L}\p{N}])/gu,
  /(?:^|(?<=[\s(\[–—-]))'(?!\p{N})((?:[^']|'(?=\p{L}))+?)'(?=[\s\p{P}]|$)/gmu,
];
const SPEECH = new RegExp(String.raw`\b(?:said|says|say|saying|told|tells|tell|added|adds|stated|states|noted|notes|explained|explains|announced|announces`
  + String.raw`|declared|declares|warned|warns|stressed|stresses|insisted|insists|argued|argues|urged|urges|disclosed|discloses|maintained|maintains`
  + String.raw`|wrote|writes|asked|asks|replied|replies|responded|responds|recalled|recalls|observed|observes|remarked|remarks|emphasi[sz]ed|emphasi[sz]es`
  + String.raw`|assured|assures|promised|promises|vowed|vows|pledged|pledges|revealed|reveals|confirmed|confirms|alleged|alleges|lamented|laments`
  + String.raw`|cautioned|cautions|acknowledged|acknowledges|conceded|concedes|contended|contends|reiterated|reiterates|commented|comments|continued`
  + String.raw`|concluded|concludes|demanded|demands|testified|testifies|tweeted|tweets|posted|admitted|admits|claimed|claims|described|describes`
  + String.raw`|according to|in a statement)\b`, 'i');
const ABBREVIATIONS = 'mr|mrs|ms|messrs|dr|prof|gov|govs|sen|sens|hon|rep|reps|gen|lt|col|maj|capt|cpt|brig|adm|cdr|cmdr|sgt|cpl|insp|supt'
  + '|rev|rt|st|jr|sr|engr|barr|arc|pharm|amb|comr|pres|sec|dep|asst|fr|pst|alh|mal|vs|approx|dept|govt|corp|inc|ltd';
const withoutAbbreviationPoints = (t) => t
  .replace(new RegExp(`(?<![\\p{L}\\p{N}])(${ABBREVIATIONS})\\.`, 'giu'), '$1')
  .replace(/(?<![\p{L}\p{N}])(?:\p{L}\.)+/gu, (m) => m.replace(/\./g, ''));
const wordCount = (t) => String(t ?? '').trim().split(/\s+/).filter(Boolean).length;

// [offset, length, inner words] of each quotation in one paragraph (TextChecks::quotationSpans).
function quotationSpans(paragraph) {
  const spans = [];
  for (const [patterns, minWords] of [[QUOTATION_PATTERNS, 1], [SINGLE_QUOTATION_PATTERNS, 3]]) {
    for (const re of patterns) {
      for (const m of paragraph.matchAll(re)) {
        const inner = m[1].trim();
        if (inner !== '' && wordCount(inner) >= minWords) spans.push([m.index, m[0].length, inner]);
      }
    }
  }
  return spans;
}
export function quotations(text) {
  return clean(text).split(/\n[ \t\r]*\n/).flatMap((p) => quotationSpans(p).map((s) => s[2]));
}
// The text without its attributed quotations (TextChecks::unquoted): the parts the copy check reads.
export function unquoted(text) {
  const t = clean(text);
  const exempt = [];
  let start = 0;
  for (const paragraph of t.split(/(\n[ \t\r]*\n)/)) {
    if (/^\n[ \t\r]*\n$/.test(paragraph)) { start += paragraph.length; continue; }
    for (const [offset, length] of quotationSpans(paragraph)) {
      let before = withoutAbbreviationPoints(paragraph.slice(Math.max(0, offset - 150), offset)).replace(/^[\s\S]*[.!?]/u, '');
      let after = withoutAbbreviationPoints(paragraph.slice(offset + length, offset + length + 150)).replace(/[.!?][\s\S]*$/u, '');
      if (SPEECH.test(before) || SPEECH.test(after)) exempt.push([start + offset, start + offset + length]);
    }
    start += paragraph.length;
  }
  exempt.sort((a, b) => a[0] - b[0]);
  const segments = [];
  let from = 0;
  for (const [b, e] of exempt) { if (b > from) segments.push(t.slice(from, b)); from = Math.max(from, e); }
  segments.push(t.slice(from));
  return segments;
}

// Every run of `min` or more consecutive words a story text shares with an excerpt (all of them, longest first),
// with the field and the source it matches: [{ field, run, words, source_id }].
export function sharedRuns(storyTexts, excerpts, min = SEARCH.copyFlagWords) {
  const grams = new Map();
  for (const { id, text } of excerpts) {
    const w = words(text);
    for (let i = 0; i + min <= w.length; i++) { const g = w.slice(i, i + min).join(' '); if (!grams.has(g)) grams.set(g, id); }
  }
  const found = [];
  for (const [field, text] of Object.entries(storyTexts)) {
    for (const segment of unquoted(text)) {
      const w = words(segment);
      let i = 0;
      while (i + min <= w.length) {
        const g = w.slice(i, i + min).join(' ');
        if (!grams.has(g)) { i++; continue; }
        let j = i;
        while (j + 1 + min <= w.length && grams.has(w.slice(j + 1, j + 1 + min).join(' '))) j++;
        const run = w.slice(i, j + min);
        found.push({ field, run: run.join(' '), words: run.length, source_id: grams.get(g) });
        i = j + min;
      }
    }
  }
  return found.sort((a, b) => b.words - a.words);
}
// The longest run of words shared with any excerpt (0 when none of 3 or more), for the before/after figures.
export function longestRun(storyTexts, excerpts) {
  return sharedRuns(storyTexts, excerpts, 3)[0]?.words ?? 0;
}

// ---------------------------------------------------------------------------------------------------------------
// What would trouble Google Search / Google News

// A headline that credits a news report rather than stating the news: "X reports ...", "... according to X",
// "reportedly", "media reports", "report says".
const OUTLET_CREDIT = /\b(?:according to|reportedly|media reports?|reports? say|report says|reports? claim|it was reported|sources say|sources said)\b|,\s*per\s+[^,]{2,80}$|,\s+[^,]{2,80}\breport\.?$/i;
// "reports" / "reported" as a verb ("Punch reports ...", "..., Vanguard reported"), not as an adjective ("Meyer's
// reported offer", "the reported deal").
const REPORTS = /(?<!(?:'s|’s|\bthe|\ba|\ban|\bits|\btheir|\bhis|\bher)\s)\breport(?:s|ed)\b/i;
const CLICKBAIT = /\b(?:shocking|you won'?t believe|here'?s why|here is why|what happened next|jaw[- ]dropping|must[- ]see|breaking news|just in|goes viral|mind[- ]blowing|unbelievable|bombshell|see photos|see video)\b|^\s*breaking\b/i;
const RELATIVE_TIME = /\b(?:yesterday|today|tomorrow|tonight|last night|this (?:morning|afternoon|evening|week|weekend)|last week|next week)\b|\b(?:on|last|this|next) (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b(?!,?\s+\d{1,2}\b)/i;
const STOPWORDS = new Set('the a an and or of in on at to for from by with as is are was were be been has have had it its that this these those into over after before about than says said will would could new'.split(' '));

// The names the server requires the headline to credit (G1 waiver / G3, movement stories and the Igbo sections): every
// `attributed_to` of a claim. When the headline credits one of them it keeps doing so.
export function requiredCredits(pkg) {
  return [...new Set((Array.isArray(pkg.claims) ? pkg.claims : []).filter(isObj).map((c) => str(c.attributed_to).trim()).filter(Boolean))];
}
const outletNames = (pkg) => [...new Set((Array.isArray(pkg.sources) ? pkg.sources : []).filter(isObj).map((s) => str(s.outlet).trim()).filter((s) => s.length >= 3))];
const mentions = (text, name) => {
  const n = normalised(name);
  return n !== '' && ` ${normalised(text)} `.includes(` ${n} `);
};
// The English part of "<English name> (<name in another script>)".
const creditForms = (name) => [name, name.replace(/\s*\([^)]*\)\s*$/, '')].filter((x) => x.trim() !== '');

// The attribution in a headline that credits a news report rather than stating the news ("X reports ...", "...,
// according to X", "reportedly"), or null. A headline that credits a person or body with "says" ("Police say ...",
// "Tinubu says ...") is ordinary news style and is not flagged; neither is a credit the server requires
// (requiredCredits: movement stories and the Igbo sections).
export function attributionHeadline(pkg) {
  const h = clean(str(pkg.headline));
  const required = requiredCredits(pkg).flatMap(creditForms);
  if (required.some((n) => mentions(h, n))) return null;
  const m = OUTLET_CREDIT.exec(h) ?? REPORTS.exec(h);
  return m ? m[0] : null;
}

// A credit the server requires that opens the headline with "reports" ("Tamil Guardian reports police summoned ..."):
// it stays, but the news goes first and the credit last ("Police summon ..., Tamil Guardian reports"), so the key
// names lead. Returns the name, or null.
export function creditFirstHeadline(pkg) {
  const h = normalised(pkg.headline);
  for (const name of requiredCredits(pkg).flatMap(creditForms)) {
    const n = normalised(name);
    if (n !== '' && new RegExp(`^${n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')} (?:reports|reported|report)\\b`).test(h)) return name;
  }
  return null;
}

// Excerpts whose facts the body does not use yet (at least 3 of their content words are missing from it): the
// material a thin story can be built out from, without anything new.
function unusedExcerpts(pkg) {
  const body = new Set(words(readerBody(str(pkg.body))));
  return (Array.isArray(pkg.sources) ? pkg.sources : []).filter(isObj).filter((s) => {
    const missing = words(s.excerpt).filter((w) => w.length > 3 && !STOPWORDS.has(w) && !body.has(w));
    return missing.length >= 3;
  }).map((s) => str(s.id));
}

export function bodyWords(pkg) { return wordCount(readerBody(str(pkg.body))); }

// Everything the search editor should rewrite in one package: [{ type, ... }], empty when nothing.
export function packageFindings(pkg) {
  const out = [];
  const texts = readerTexts(pkg);
  const excerpts = (Array.isArray(pkg.sources) ? pkg.sources : []).filter(isObj).map((s) => ({ id: str(s.id), text: str(s.excerpt) }));
  for (const r of sharedRuns(texts, excerpts)) {
    out.push({ type: 'copied_words', field: r.field, words: r.words, run: r.run, source_id: r.source_id,
      fix: `reword: at most 8 words in a row the same as source ${r.source_id}'s excerpt (names and figures stay exact)` });
  }
  const credit = attributionHeadline(pkg);
  if (credit) {
    out.push({ type: 'attribution_headline', found: credit,
      fix: 'state the news itself in the headline and credit the outlet in the body; keep a credit only for an accusation, an unconfirmed claim or one side\'s figures, and then credit the person or body that made it, not the newspaper' });
  }
  const first = creditFirstHeadline(pkg);
  if (first) {
    out.push({ type: 'credit_first_headline', name: first,
      fix: `keep crediting ${first} (the server requires it), but put the news first and the credit last: "<the news>, ${first} reports"` });
  }
  const bw = bodyWords(pkg);
  if (bw < SEARCH.thinWords) {
    out.push({ type: 'thin', body_words: bw, unused_excerpts: unusedExcerpts(pkg),
      fix: `add sourced context to reach about ${SEARCH.thinWords} words or more, only from this package's own sources (their excerpts and the pages they come from); never a new figure that no excerpt has` });
  }
  for (const [field, lim] of [['headline', SEARCH.headline], ['summary', SEARCH.summary]]) {
    const n = str(pkg[field]).trim().length;
    if (n < lim.min || n > lim.max) out.push({ type: `${field}_length`, characters: n, fix: `${lim.min} to ${lim.max} characters` });
  }
  const h = clean(str(pkg.headline));
  const letters = h.replace(/[^\p{L}]/gu, '');
  // An acronym the story or its sources also write in capitals (INEC, NEITI, NMDPRA) is a name, not shouting.
  const written = [texts.body, ...excerpts.map((e) => e.text), ...outletNames(pkg),
    ...(Array.isArray(pkg.sources) ? pkg.sources : []).filter(isObj).map((x) => str(x.title))].join(' ');
  const capsWords = (h.match(/(?<![\p{L}\p{N}])\p{Lu}{4,}(?![\p{L}\p{N}])/gu) ?? []).filter((w) => !new RegExp(`(?<![\\p{L}\\p{N}])${w}(?![\\p{L}\\p{N}])`, 'u').test(written));
  if ((letters.length > 0 && letters.replace(/[^\p{Lu}]/gu, '').length / letters.length > 0.5) || capsWords.length > 0) {
    out.push({ type: 'all_caps', words: capsWords, fix: 'sentence case; capitals only for names and acronyms' });
  }
  for (const field of ['headline', 'summary']) {
    const m = CLICKBAIT.exec(clean(str(pkg[field])));
    if (m) out.push({ type: 'clickbait', field, found: m[0], fix: 'plain, factual wording' });
  }
  if (/!/.test(h)) out.push({ type: 'clickbait', field: 'headline', found: '!', fix: 'no exclamation mark' });
  if (/\?\s*$/.test(h) && !/[«"“].*\?\s*["”»]?\s*$/.test(h)) out.push({ type: 'clickbait', field: 'headline', found: '?', fix: 'state the news; no question headline' });
  const counts = {};
  for (const w of words(h)) if (w.length >= 4 && !STOPWORDS.has(w)) counts[w] = (counts[w] ?? 0) + 1;
  const stuffed = Object.entries(counts).filter(([, n]) => n >= 3).map(([w]) => w);
  if (stuffed.length > 0) out.push({ type: 'keyword_repeat', field: 'headline', words: stuffed, fix: 'say each word once' });
  const nh = normalised(pkg.headline); const ns = normalised(pkg.summary);
  if (nh !== '' && (ns === nh || ns.startsWith(nh))) out.push({ type: 'summary_repeats_headline', fix: 'the summary adds the next most important fact, not the headline again' });
  for (const field of ['headline', 'summary', 'body']) {
    const m = RELATIVE_TIME.exec(field === 'body' ? unquoted(texts.body).join(' ') : clean(str(pkg[field])));
    if (m) out.push({ type: 'relative_time', field, found: m[0], fix: 'the absolute date the sources give (for example "on 16 December 2026"), or leave the day out' });
  }
  return out;
}

// ---------------------------------------------------------------------------------------------------------------
// Review of the rewrite

const NUMBER_WORDS = 'zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen twenty thirty forty fifty sixty seventy eighty ninety hundred thousand million billion trillion'.split(' ');
const VAGUE = ['dozen', 'dozens', 'tens', 'hundreds', 'thousands', 'millions', 'billions', 'trillions', 'scores', 'several', 'numerous', 'few', 'many',
  'handful', 'countless', 'half', 'halved', 'majority', 'most', 'double', 'doubled', 'triple', 'tripled', 'quadruple', 'quadrupled', 'twice', 'thrice'];
const QUANTITY_WORDS = new Set([...NUMBER_WORDS, ...VAGUE]);
// The figures and quantity words of a text (G4 reads these): digit groups as written, number words and vague words.
const ONE_BEFORE = new Set(['no', 'any', 'every', 'each', 'the', 'this', 'that', 'which']);
const ONE_AFTER = new Set(['of', 'another', 'by', 'after']);
export function figureTokens(text) {
  const t = clean(text).toLowerCase();
  const digits = t.match(/\d+(?:[.,]\d+)*/g) ?? [];
  const w = t.split(/[^\p{L}-]+/u).filter(Boolean);
  const qty = [];
  w.forEach((x, i) => {
    for (const part of x.split('-')) {
      if (!QUANTITY_WORDS.has(part)) continue;
      // "one" is not a figure in "the one", "one of", "one-off" ... (TextChecks::pronounOne and the skill's list).
      if (part === 'one' && (x !== 'one' || ONE_BEFORE.has(w[i - 1]) || ONE_AFTER.has(w[i + 1]))) continue;
      qty.push(part);
    }
  });
  return new Set([...digits, ...qty]);
}
const tokenIn = (token, text) => {
  const t = clean(text).toLowerCase();
  if (/^\d/.test(token)) return new RegExp(`(?<![\\d.,])${token.replace(/[.,]/g, '\\$&')}(?![\\d]|[.,]\\d)`).test(t);
  return new RegExp(`(?<![\\p{L}])${token}(?![\\p{L}])`, 'u').test(t);
};
function dateTokens(pkg) {
  const out = new Set();
  for (const d of [pkg.event_date, ...(Array.isArray(pkg.sources) ? pkg.sources.filter(isObj).map((s) => s.published_at) : [])]) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(str(d));
    if (m) { out.add(m[1]); out.add(String(Number(m[3]))); out.add(m[3]); }
  }
  return out;
}
const stable = (v) => JSON.stringify(v, (k, x) => (isObj(x) ? Object.fromEntries(Object.keys(x).sort().map((key) => [key, x[key]])) : x));
const hostOf = (u) => { try { return new URL(u).hostname.toLowerCase().replace(/^www\./, ''); } catch { return ''; } };
const linksOf = (md) => new Set([...String(md ?? '').matchAll(/\]\(\s*<?([^()\s<>]+)>?/g)].map((m) => m[1]).concat(String(md ?? '').match(/https?:\/\/[^\s<>()[\]]+/g) ?? []));
const CONFIRM = /could not independently confirm/i;
// Web addresses and bare domain names ("punchng.com", "www.x.org", "https://..."), lower-cased.
export function addressesIn(text) {
  const t = clean(text).toLowerCase();
  const found = t.match(/(?:https?:\/\/|www\.)[^\s<>()[\]"']+|(?<![\p{L}\p{N}@.-])(?:[a-z0-9-]+\.)+(?:com|org|net|ng|info|news|tv|co|io|africa|gov|edu|int|uk|za|ke|gh|fr|de|us|me|online|site|blog|xyz)(?![\p{L}\p{N}-])(?:\/[^\s<>()[\]"']*)?/gu) ?? [];
  return new Set(found.map((a) => a.replace(/[.,;:]+$/, '')));
}

// Whether the rewritten package may replace the original: { ok, problems: [...] }.
export function reviewPackage(before, after) {
  const problems = [];
  if (!isObj(after)) return { ok: false, problems: ['the rewritten package is not a JSON object'] };
  for (const k of new Set([...Object.keys(before), ...Object.keys(after)])) {
    if (!EDITABLE.has(k) && stable(before[k]) !== stable(after[k])) problems.push(`"${k}" was changed; only the headline, summary, body and claim texts may change`);
  }
  for (const k of ['headline', 'summary', 'body']) if (typeof after[k] !== 'string' || after[k].trim() === '') problems.push(`the ${k} is missing`);
  if (problems.length > 0) return { ok: false, problems };

  // Claims: every original claim kept with its sources, weight and credit; new ones are background or corroborated.
  const sourceIds = new Set((Array.isArray(before.sources) ? before.sources : []).filter(isObj).map((s) => str(s.id)));
  const hostById = new Map((Array.isArray(before.sources) ? before.sources : []).filter(isObj).map((s) => [str(s.id), hostOf(s.url)]));
  const credits = new Set(requiredCredits(before));
  const oldClaims = new Map((Array.isArray(before.claims) ? before.claims : []).filter(isObj).map((c) => [str(c.id), c]));
  const newClaims = Array.isArray(after.claims) ? after.claims : null;
  if (!newClaims || !newClaims.every(isObj)) problems.push('"claims" is not a list of claims');
  else {
    const seen = new Set();
    for (const c of newClaims) {
      const id = str(c.id);
      if (!ITEM_ID.test(id) || seen.has(id)) { problems.push(`claim id "${oneLine(id, 40)}" is missing or repeated`); continue; }
      seen.add(id);
      if (typeof c.text !== 'string' || c.text.trim() === '') problems.push(`claim ${id} has no text`);
      const old = oldClaims.get(id);
      if (old) {
        for (const k of new Set([...Object.keys(old), ...Object.keys(c)])) {
          if (k !== 'text' && stable(old[k]) !== stable(c[k])) problems.push(`claim ${id}: "${k}" was changed; only its text may change`);
        }
        continue;
      }
      const ids = Array.isArray(c.source_ids) ? c.source_ids.map(str) : [];
      if (ids.length === 0 || ids.some((s) => !sourceIds.has(s))) problems.push(`new claim ${id} must cite sources of the package`);
      if (Object.keys(c).some((k) => !['id', 'text', 'consequential', 'source_ids', 'attributed_to'].includes(k))) problems.push(`new claim ${id} has keys a claim does not have`);
      if (c.attributed_to !== undefined && !credits.has(str(c.attributed_to))) problems.push(`new claim ${id} credits a name the package does not already credit`);
      if (c.consequential === true && c.attributed_to === undefined && new Set(ids.map((s) => hostById.get(s))).size < 2) {
        problems.push(`new claim ${id} is consequential but cites fewer than 2 websites`);
      }
    }
    for (const id of oldClaims.keys()) if (!seen.has(id)) problems.push(`claim ${id} was removed`);
  }

  // No new figure, quantity word, quotation, link or web address (claim texts included); the closing Sources line
  // and the disclosure line kept.
  const claimTexts = (p) => (Array.isArray(p.claims) ? p.claims : []).filter(isObj).map((c) => str(c.text));
  const oldText = [...Object.values(readerTexts(before)), ...claimTexts(before)].join('\n');
  const newTexts = { ...readerTexts(after), claims: claimTexts(after).join('\n') };
  const oldAddresses = addressesIn([str(before.headline), str(before.summary), str(before.body), ...claimTexts(before)].join('\n'));
  for (const a of addressesIn([str(after.headline), str(after.summary), str(after.body), ...claimTexts(after)].join('\n'))) {
    if (!oldAddresses.has(a)) problems.push(`new web address ${oneLine(a, 120)}`);
  }
  const excerpts = (Array.isArray(before.sources) ? before.sources : []).filter(isObj).map((s) => str(s.excerpt));
  const dates = dateTokens(before);
  const oldFigures = figureTokens(oldText);
  for (const token of figureTokens(Object.values(newTexts).join('\n'))) {
    if (oldFigures.has(token) || dates.has(token) || excerpts.some((e) => tokenIn(token, e))) continue;
    problems.push(`new figure or quantity "${token}" is in no excerpt`);
  }
  const oldQuotes = new Set([...Object.values(readerTexts(before)), ...claimTexts(before)].flatMap(quotations).map(normalised));
  for (const q of Object.values(newTexts).flatMap(quotations)) {
    if (!oldQuotes.has(normalised(q))) problems.push(`new quotation "${oneLine(q, 80)}"; quotations may not be added or changed`);
  }
  const oldLinks = linksOf(before.body);
  for (const l of linksOf(after.body)) if (!oldLinks.has(l)) problems.push(`new link ${oneLine(l, 120)}`);
  if (closingLines(before.body) !== closingLines(after.body)) problems.push('the closing Sources line was changed');
  if (CONFIRM.test(str(before.body)) && !CONFIRM.test(str(after.body))) problems.push('the "could not independently confirm" line was removed');
  if (/(^|\n)[ \t]{0,3}>/.test(str(after.body)) && !/(^|\n)[ \t]{0,3}>/.test(str(before.body))) problems.push('a block quote was added');

  // The server's limits, never worse than before.
  for (const [field, lim] of [['headline', SEARCH.headline], ['summary', SEARCH.summary]]) {
    const n = after[field].trim().length; const was = str(before[field]).trim().length;
    if ((n < lim.min || n > lim.max) && was >= lim.min && was <= lim.max) problems.push(`the ${field} has ${n} characters (${lim.min} to ${lim.max})`);
  }
  const bw = wordCount(str(after.body)); const bwas = wordCount(str(before.body));
  if ((bw < SEARCH.body.min || bw > SEARCH.body.max) && bwas >= SEARCH.body.min && bwas <= SEARCH.body.max) problems.push(`the body has ${bw} words (${SEARCH.body.min} to ${SEARCH.body.max})`);
  const exc = excerpts.map((text, i) => ({ id: String(i), text }));
  const longBefore = longestRun(readerTexts(before), exc); const longAfter = longestRun(readerTexts(after), exc);
  if (longAfter >= SEARCH.serverCopyWords || (longAfter >= SEARCH.copyFlagWords && longAfter > longBefore)) {
    problems.push(`${longAfter} words in a row are the same as an excerpt (at most 8)`);
  }
  // A credit the server requires (G1 waiver / G3) stays in the headline.
  const required = [...credits].flatMap(creditForms);
  if (required.some((n) => mentions(before.headline, n)) && !required.some((n) => mentions(after.headline, n))) {
    problems.push('the headline no longer credits the name the server requires it to credit');
  }
  return { ok: problems.length === 0, problems };
}

// ---------------------------------------------------------------------------------------------------------------
// The runner steps

export function searchDirs(d) {
  const root = path.join(d.runner, 'search');
  return { root, before: path.join(root, 'before') };
}
const pkgIdOf = (f) => /^pkg-(.+)\.json$/.exec(f)?.[1];

// search-flags: returns the ids with something to rewrite. `ids` are the packages of the run in order (packageIds) and
// `skip(id)` says whether one was already sent to the server's check (then it is never touched).
export function searchFlags({ d, ids, skip = () => false }) {
  const s = searchDirs(d);
  fs.mkdirSync(s.before, { recursive: true });
  const flagged = [];
  for (const id of ids) {
    if (!ID.test(id) || skip(id)) continue;
    if (isFile(path.join(s.root, `flags-${id}.json`))) continue; // one pass per package per run
    const raw = readText(path.join(d.work, `pkg-${id}.json`));
    let pkg = null;
    try { pkg = raw === null ? null : JSON.parse(raw); } catch { pkg = null; }
    if (!isObj(pkg)) continue; // the server's check reports a broken package
    const findings = packageFindings(pkg);
    const texts = readerTexts(pkg);
    const excerpts = (Array.isArray(pkg.sources) ? pkg.sources : []).filter(isObj).map((x) => ({ id: str(x.id), text: str(x.excerpt) }));
    writeJson(path.join(s.root, `flags-${id}.json`), {
      id, findings, required_credits: requiredCredits(pkg),
      before: { body_words: bodyWords(pkg), longest_shared_run: longestRun(texts, excerpts), attribution_headline: attributionHeadline(pkg) !== null, credit_first: creditFirstHeadline(pkg) !== null, headline: oneLine(pkg.headline, 200) },
    });
    if (findings.length > 0) flagged.push(id);
  }
  // Frozen copy of every file in work/ (the stage may write only the flagged packages and its change notes).
  if (flagged.length > 0) {
    for (const f of listFiles(d.work)) {
      const t = readText(path.join(d.work, f));
      if (t !== null && !isFile(path.join(s.before, f))) fs.writeFileSync(path.join(s.before, f), t);
    }
    writeJson(path.join(s.root, 'pending.json'), { ids: flagged });
  }
  return flagged;
}

// search-review: after the stage. Returns [[id, outcome], ...] for the runner's log.
export function searchReview({ d }) {
  const s = searchDirs(d);
  const pending = readObj(path.join(s.root, 'pending.json'));
  const ids = Array.isArray(pending?.ids) ? pending.ids.filter((x) => typeof x === 'string' && ID.test(x)) : [];
  if (ids.length === 0) return [];
  const out = [];
  const allowed = new Set(ids.flatMap((id) => [`pkg-${id}.json`, `search-${id}.json`]));
  // Every other file of work/ that was there before the stage (packages, photos, drops, candidate lists, injection
  // notes, the research summary) and that the stage changed or removed is put back as it was. A file the stage added is
  // removed when the runner would read it (a package, photo, drop or candidate list); any other new file is left (the
  // runner never reads it).
  const frozen = new Set(listFiles(s.before).filter((f) => !allowed.has(f)));
  for (const f of listFiles(d.work)) {
    if (allowed.has(f)) continue;
    if (!frozen.has(f)) {
      if (RUNNER_READS.test(f)) { fs.rmSync(path.join(d.work, f), { force: true }); out.push([f, 'added by the search edit: removed']); }
      continue;
    }
    const was = readText(path.join(s.before, f));
    if (readText(path.join(d.work, f)) !== was) { fs.writeFileSync(path.join(d.work, f), was ?? ''); out.push([f, 'changed by the search edit: put back']); }
  }
  for (const f of frozen) {
    if (!isFile(path.join(d.work, f))) { fs.writeFileSync(path.join(d.work, f), readText(path.join(s.before, f)) ?? ''); out.push([f, 'removed by the search edit: put back']); }
  }
  const results = [];
  for (const id of ids) {
    const result = { id, outcome: 'unchanged', problems: [], changes: [] };
    const beforeRaw = readText(path.join(s.before, `pkg-${id}.json`));
    let before = null; try { before = JSON.parse(beforeRaw ?? ''); } catch { before = null; }
    if (!isObj(before)) continue;
    const afterRaw = readText(path.join(d.work, `pkg-${id}.json`));
    let after = null; try { after = JSON.parse(afterRaw ?? ''); } catch { after = null; }
    const note = readObj(path.join(d.work, `search-${id}.json`));
    result.changes = (Array.isArray(note?.changes) ? note.changes : []).slice(0, 12).map((c) => oneLine(c, 200)).filter(Boolean);
    if (note?.injection_seen) result.injection_seen = oneLine(note.injection_seen, 300);
    if (afterRaw !== beforeRaw) {
      const r = reviewPackage(before, after);
      if (r.ok) result.outcome = 'rewritten';
      else {
        result.outcome = 'rewrite undone';
        result.problems = r.problems.slice(0, 10).map((p) => oneLine(p, 200));
        fs.writeFileSync(path.join(d.work, `pkg-${id}.json`), beforeRaw);
      }
    }
    const final = result.outcome === 'rewritten' ? after : before;
    const excerpts = (Array.isArray(final.sources) ? final.sources : []).filter(isObj).map((x) => ({ id: str(x.id), text: str(x.excerpt) }));
    const flags = readObj(path.join(s.root, `flags-${id}.json`));
    result.before = isObj(flags?.before) ? flags.before : null;
    result.after = { body_words: bodyWords(final), longest_shared_run: longestRun(readerTexts(final), excerpts), attribution_headline: attributionHeadline(final) !== null, credit_first: creditFirstHeadline(final) !== null, headline: oneLine(final.headline, 200) };
    result.remaining = packageFindings(final).map((f) => f.type);
    writeJson(path.join(s.root, `result-${id}.json`), result);
    results.push(result);
    out.push([id, result.outcome + (result.problems.length ? ` (${result.problems.slice(0, 3).join('; ')})` : '')]);
  }
  writeJson(path.join(s.root, 'summary.json'), summarise(results));
  fs.rmSync(path.join(s.root, 'pending.json'), { force: true });
  return out;
}

export function summarise(results) {
  const n = (f) => results.filter(f).length;
  const median = (xs) => { const v = xs.filter(Number.isFinite).sort((a, b) => a - b); return v.length ? v[Math.floor((v.length - 1) / 2)] : null; };
  return {
    packages: results.length,
    rewritten: n((r) => r.outcome === 'rewritten'),
    undone: n((r) => r.outcome === 'rewrite undone'),
    unchanged: n((r) => r.outcome === 'unchanged'),
    attribution_headlines: { before: n((r) => r.before?.attribution_headline), after: n((r) => r.after?.attribution_headline) },
    credit_first_headlines: { before: n((r) => r.before?.credit_first), after: n((r) => r.after?.credit_first) },
    copied_9_or_more: { before: n((r) => (r.before?.longest_shared_run ?? 0) >= SEARCH.copyFlagWords), after: n((r) => (r.after?.longest_shared_run ?? 0) >= SEARCH.copyFlagWords) },
    median_body_words: { before: median(results.map((r) => r.before?.body_words)), after: median(results.map((r) => r.after?.body_words)) },
  };
}

// Lines for the owner's daily log (nm-run.mjs report).
export function searchReportLines(d) {
  const s = searchDirs(d);
  const sum = readObj(path.join(s.root, 'summary.json'));
  if (!sum) return [];
  const lines = [`- Search editor: ${sum.rewritten} of ${sum.packages} flagged stories rewritten, ${sum.undone} rewrites undone (they broke a rule), ${sum.unchanged} unchanged; `
    + `"X reports" headlines ${sum.attribution_headlines.before} → ${sum.attribution_headlines.after} (required credits put after the news ${sum.credit_first_headlines?.before ?? 0} → ${sum.credit_first_headlines?.after ?? 0}); copied runs of 9+ words ${sum.copied_9_or_more.before} → ${sum.copied_9_or_more.after}; `
    + `median length ${sum.median_body_words.before ?? '-'} → ${sum.median_body_words.after ?? '-'} words.`];
  for (const f of listFiles(s.root).filter((x) => /^result-.+\.json$/.test(x)).sort()) {
    const r = readObj(path.join(s.root, f));
    if (!r) continue;
    if (r.injection_seen) lines.push(`- [INJECTION SEEN] ${oneLine(r.injection_seen, 300)} (search editor, ${oneLine(r.id, 40)})`);
    if (r.outcome === 'unchanged') continue;
    const what = r.outcome === 'rewritten' ? (r.changes.join('; ') || 'rewritten') : `undone: ${r.problems.slice(0, 2).join('; ')}`;
    lines.push(`  - ${oneLine(r.id, 40)} ${oneLine(r.after?.headline, 120)}: ${oneLine(what, 400)}`);
  }
  return lines;
}

export { pkgIdOf, sha256 };
