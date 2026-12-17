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
// Any value as one short line: never throws (a value from the stage may be an object, deeply nested, or carry its own
// "toString").
const oneLine = (v, max = 300) => {
  let s = '';
  if (typeof v === 'string') s = v;
  else if (typeof v === 'number' || typeof v === 'boolean') s = String(v);
  else if (v !== null && v !== undefined) { try { s = JSON.stringify(v) ?? ''; } catch { s = ''; } }
  return oneLineOf(s.slice(0, max * 4), max);
};
const oneLineOf = (v, max) => v.replace(/[\u0000-\u001f\u007f-\u009f\u2028\u2029]+/g, ' ').replace(/[<>`]/g, '').replace(/\s+/g, ' ').trim().slice(0, max);
const str = (v) => (typeof v === 'string' ? v : '');
// Size limits: a text above them is never read by the patterns below (they would be slow on it) and a rewrite above them
// is undone. The server's own limits are far lower (headline 110, summary 200 characters, body 2,000 words).
const LIMITS = { headline: 400, summary: 1000, body: 40000, text: 4000, excerpt: 20000, items: 200 };
// The package's texts are within LIMITS (null), or what is too large.
export function oversized(pkg) {
  for (const k of ['headline', 'summary', 'body']) if (str(pkg[k]).length > LIMITS[k]) return `the ${k} is longer than ${LIMITS[k]} characters`;
  for (const k of ['claims', 'sources', 'quotes']) {
    const list = pkg[k];
    if (Array.isArray(list) && list.length > LIMITS.items) return `"${k}" has more than ${LIMITS.items} items`;
    for (const x of Array.isArray(list) ? list : []) {
      if (!isObj(x)) continue;
      if (str(x.text).length > LIMITS.text) return `a ${k} text is longer than ${LIMITS.text} characters`;
      if (str(x.excerpt).length > LIMITS.excerpt) return `an excerpt is longer than ${LIMITS.excerpt} characters`;
    }
  }
  return null;
}
// Article::countWords: the server's word count (G7 reads it on the body as sent).
export const countWords = (t) => (str(t).match(/[\p{L}\p{N}][\p{L}\p{N}'’-]*/gu) ?? []).length;

// ---------------------------------------------------------------------------------------------------------------
// Text as the server reads it (TextChecks)

// clean(): NFKC, invisible characters removed.
export function clean(text) {
  return str(text).normalize('NFKC').replace(/[\u00AD\u180E\u200B-\u200F\u202A-\u202E\u2060-\u2064\u2066-\u2069\uFEFF]/g, '');
}
export function words(text) {
  return clean(text).toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(Boolean);
}
export const normalised = (text) => words(text).join(' ');
const withoutAddresses = (text) => String(text ?? '').replace(/(?<![\p{L}\p{N}])(?:(?:https?|ftp):\/\/|www\.)[^\s<>()[\]]+/giu, ' ');

const LINK = String.raw`(?:\[[^\[\]\n]+\]\(\s*<?[^()\s<>]+>?(?:\s+"[^"\n]*")?\s*\)|<https?:\/\/[^>\s]+>|https?:\/\/[^\s,;|·•]+)`;
const SOURCES_LINE = new RegExp(String.raw`^[ \t*_]*sources?[*_]*[ \t]*:[ \t*_]*${LINK}(?:(?:[ \t]*[,;|·•][ \t]*|[ \t]+and[ \t]+)${LINK})*[ \t*_.]*$`, 'iu');
const DISCLOSURE = normalised('This report was prepared with AI assistance and checked against the sources listed.');
// The body without its closing "Sources:" line of links (and the old AI sentence), as TextChecks::withoutClosingLines.
export function withoutClosingLines(markdown) {
  const lines = String(markdown ?? '').split(/\r\n|\n|\r/);
  while (lines.length > 0) {
    const last = lines[lines.length - 1];
    if (last.trim() === '' || (last.length <= LIMITS.text && SOURCES_LINE.test(last)) || normalised(last) === DISCLOSURE) { lines.pop(); continue; }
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
  /(?<![\p{L}\p{N}])‘(?!\p{N})((?:[^‘’]|’(?=\p{L})){1,400})’(?![\p{L}\p{N}])/gu,
  /(?:^|(?<=[\s(\[–—-]))'(?!\p{N})((?:[^']|'(?=\p{L})){1,400}?)'(?=[\s\p{P}]|$)/gmu,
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
const UTF8 = new TextEncoder();
const UTF8_DECODE = new TextDecoder();
// mb_strcut(): `length` bytes from byte `start`; a cut inside a character moves back to that character's first byte.
function strcut(bytes, start, length) {
  let from = Math.min(start, bytes.length);
  while (from > 0 && (bytes[from] & 0xC0) === 0x80) from--;
  let to = Math.min(bytes.length, start + length);
  while (to > from && to < bytes.length && (bytes[to] & 0xC0) === 0x80) to--;
  return UTF8_DECODE.decode(bytes.subarray(from, to));
}
// The text without its attributed quotations (TextChecks::unquoted): the parts the copy check reads.
export function unquoted(text) {
  const t = clean(text);
  const exempt = [];
  let start = 0;
  for (const paragraph of t.split(/(\n[ \t\r]*\n)/)) {
    if (/^\n[ \t\r]*\n$/.test(paragraph)) { start += paragraph.length; continue; }
    const bytes = UTF8.encode(paragraph);
    for (const [offset, length] of quotationSpans(paragraph)) {
      // 150 bytes before and after, as the server's mb_strcut reads them.
      const at = UTF8.encode(paragraph.slice(0, offset)).length;
      const end = at + UTF8.encode(paragraph.slice(offset, offset + length)).length;
      const before = withoutAbbreviationPoints(strcut(bytes, Math.max(0, at - 150), Math.min(at, 150))).replace(/^[\s\S]*[.!?]/u, '');
      const after = withoutAbbreviationPoints(strcut(bytes, end, 150)).replace(/[.!?][\s\S]*$/u, '');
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

// The maximal runs of `min` or more words that story words `a` share, in the same order and without a gap, with excerpt
// words `b`: [{ start, length }] (start in `a`). Longest common contiguous runs, one excerpt at a time, as the server's
// copiedRun reads them (a run of 12 matches only when one excerpt has those 12 words in a row).
function commonRuns(a, b, min) {
  const runs = [];
  let prev = new Uint32Array(b.length + 1);
  let cur = new Uint32Array(b.length + 1);
  for (let i = 1; i <= a.length; i++) {
    for (let j = 1; j <= b.length; j++) {
      const n = a[i - 1] === b[j - 1] ? prev[j - 1] + 1 : 0;
      cur[j] = n;
      if (n >= min && (i === a.length || j === b.length || a[i] !== b[j])) runs.push({ start: i - n, length: n });
    }
    [prev, cur] = [cur, prev];
  }
  return runs;
}
// Every run of `min` or more consecutive words a story text shares with an excerpt (longest first; a run inside a longer
// one is left out), with the field and the source it matches: [{ field, run, words, source_id }].
export function sharedRuns(storyTexts, excerpts, min = SEARCH.copyFlagWords) {
  const sources = excerpts.map(({ id, text }) => ({ id: str(id), w: words(str(text)) })).filter((x) => x.w.length >= min);
  const found = [];
  for (const [field, text] of Object.entries(storyTexts)) {
    for (const segment of unquoted(text)) {
      const w = words(segment);
      if (w.length < min) continue;
      const candidates = sources.flatMap((x) => commonRuns(w, x.w, min).map((r) => ({ ...r, id: x.id })));
      candidates.sort((x, y) => y.length - x.length || x.start - y.start);
      const taken = [];
      for (const r of candidates) {
        if (taken.some(([b, e]) => b <= r.start && r.start + r.length <= e)) continue;
        taken.push([r.start, r.start + r.length]);
        found.push({ field, run: w.slice(r.start, r.start + r.length).join(' '), words: r.length, source_id: r.id });
      }
    }
  }
  return found.sort((x, y) => y.words - x.words);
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
// The movement of a source marked as a movement's own statement counts too (EditorialGates names them alike).
export function requiredCredits(pkg) {
  const claims = (Array.isArray(pkg.claims) ? pkg.claims : []).filter(isObj).map((c) => str(c.attributed_to).trim());
  const statements = (Array.isArray(pkg.sources) ? pkg.sources : []).filter((x) => isObj(x) && x.type === 'movement_statement').map((x) => str(x.movement).trim());
  return [...new Set([...claims, ...statements].filter(Boolean))];
}

// The verbs MovementChecks::VERB accepts for a credit.
const CREDIT_VERB = String.raw`(?:said|says|say|saying|claim(?:s|ed|ing)?|alleg(?:e|es|ed|ing)|accus(?:e|es|ed|ing)|report(?:s|ed)?|stated|states|posted`
  + String.raw`|wrote|writes|added|adds|insist(?:s|ed)?|told|tells)(?![\p{L}\p{N}])`;
const escapeRe = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
// Whether the headline credits `name` in its main clause in one of the plainest forms the server accepts
// (MovementChecks::attributesTo with $headline): "<name> says ...", "<name>: ...", "According to <name>, ...", or at the
// end after a comma, colon or dash ("..., <name> says", "..., says <name>", "..., according to <name>"). A subset of the
// server's forms, so a rewrite this accepts is never refused for the credit; one it does not accept is undone.
export function headlineCredits(headline, name) {
  const text = clean(str(headline)).replace(/’/g, "'").replace(/\s+/gu, ' ').trim();
  const n = str(name).trim();
  if (n === '' || text.length > LIMITS.headline) return false;
  const m = String.raw`(?<![\p{L}\p{N}'-])${escapeRe(n).replace(/ +/g, String.raw`\s+`)}(?![\p{L}\p{N}])`;
  const V = CREDIT_VERB;
  return [String.raw`^\W*${m}\s+${V}`, String.raw`^\W*${m}\s*:`, String.raw`^\W*according\s+to\s+${m}`,
    String.raw`[,;:–—-]\s*${m}\s+${V}\W*$`, String.raw`[,;:–—-]\s*${V}\s+${m}\W*$`, String.raw`[,;:–—-]\s*according\s+to\s+${m}\W*$`]
    .some((f) => new RegExp(f, 'iu').test(text));
}

// The watched movement names and acronyms (config/autonomist_movements.php watch; a test keeps the two lists the same).
// A rewrite may not bring a new one into a story: the server would treat it as a movement story.
export const WATCH = {
  names: ['Biafra', 'Indigenous People of Biafra', 'Eastern Security Network', 'Nnamdi Kanu', 'Simon Ekpa',
    'Movement for the Actualization of the Sovereign State of Biafra', 'Yoruba Nation', 'Oduduwa Republic', 'Sunday Igboho',
    'Niger Delta Avengers', 'Movement for the Emancipation of the Niger Delta', 'Ambazonia', 'Southern Cameroons',
    'Bakassi Freedom Fighters', 'Bakassi Self-Determination Front', 'Movement for the Self-Determination of Kabylie',
    'Provisional Government of Kabylia', 'Ferhat Mehenni', 'Oromo Liberation Army', 'OLF-Shene', 'Ogaden National Liberation Front',
    'Movement of Democratic Forces of Casamance', 'Front for the Liberation of the Enclave of Cabinda', 'Polisario',
    'Sahrawi Arab Democratic Republic', 'Mombasa Republican Council', 'Pwani si Kenya', 'Caprivi Liberation Army',
    'Barotse', 'Linyungandambo', 'Mthwakazi', 'Azawad', 'Cape Independence', 'Uamsho'],
  acronyms: ['IPOB', 'ESN', 'MASSOB', 'MEND', 'SCNC', 'MAK', 'ONLF', 'MFDC', 'FLEC', 'SADR'],
};
// config autonomist_movements.loaded_terms (same test).
export const LOADED_TERMS = ['freedom fighter', 'freedom fighters', 'patriot', 'patriots', 'hero', 'heroes', 'heroic', 'heroically', 'martyr', 'martyrs',
  'martyrdom', 'valiant', 'gallant', 'glorious', 'long live', 'liberation struggle', 'brave', 'courageous', 'triumph',
  'triumphant', 'victorious', 'rightful', 'illegitimate', 'bandit', 'bandits', 'terrorists', 'rebel', 'rebels', 'thugs',
  'miscreants', 'hoodlums', 'secessionist criminals', 'criminal separatists'];
// DeskSections::watchedIn: names case-insensitively at the start of a word, acronyms exactly as whole words.
export function watchedIn(text) {
  const t = str(text).normalize('NFKC').replace(/[\u00AD\u200B-\u200F\u2060-\u2064\uFEFF]/g, '');
  return [...WATCH.names.filter((n) => new RegExp(`(?<![\\p{L}\\p{N}])${escapeRe(n)}`, 'iu').test(t)),
    ...WATCH.acronyms.filter((a) => new RegExp(`(?<![\\p{L}\\p{N}])${escapeRe(a)}(?![\\p{L}\\p{N}])`, 'u').test(t))];
}
// DeskSections::watchedTerms: every text of a package the server reads for watched names.
const watchedTerms = (pkg) => watchedIn([str(pkg.headline), str(pkg.summary), str(pkg.body),
  ...['claims', 'quotes'].flatMap((k) => (Array.isArray(pkg[k]) ? pkg[k] : []).filter(isObj).map((x) => str(x.text)))].join('\n'));
// A movement story (marked, in the movements section, or naming a watched movement): the search edit rewords it only;
// it never adds to it (MV rules: every claim credited, two websites, the neutrality checklist).
export const isMovementStory = (pkg) => pkg.movement === true || str(pkg.section) === 'autonomist-movements' || watchedTerms(pkg).length > 0;
const loadedCount = (text, term) => (clean(text).match(new RegExp(`(?<![\\p{L}\\p{N}])${escapeRe(term).replace(/ +/g, String.raw`\s+`)}(?![\\p{L}\\p{N}])`, 'giu')) ?? []).length;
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
  const h = normalised(str(pkg.headline));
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
    const missing = words(str(s.excerpt)).filter((w) => w.length > 3 && !STOPWORDS.has(w) && !body.has(w));
    return missing.length >= 3;
  }).map((s) => str(s.id));
}

export function bodyWords(pkg) { return countWords(readerBody(str(pkg.body))); }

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
  if (bw < SEARCH.thinWords && !isMovementStory(pkg)) {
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
  const nh = normalised(str(pkg.headline)); const ns = normalised(str(pkg.summary));
  if (nh !== '' && (ns === nh || ns.startsWith(nh))) out.push({ type: 'summary_repeats_headline', fix: 'the summary adds the next most important fact, not the headline again' });
  for (const field of ['headline', 'summary', 'body']) {
    const m = RELATIVE_TIME.exec(field === 'body' ? unquoted(texts.body).join(' ') : clean(str(pkg[field])));
    if (m) out.push({ type: 'relative_time', field, found: m[0], fix: 'the absolute date the sources give (for example "on 16 December 2026"), or leave the day out' });
  }
  return out;
}

// ---------------------------------------------------------------------------------------------------------------
// Review of the rewrite

// Figures as values (G4 reads figures and quantity words): { kind, num, scale, cur, raw }.
//   kind 'n'  an amount or count: digits ("1,500", "N5bn", "5 per cent") or number words ("twenty-one", "five million"),
//             with its scale (k, m, b, t, %) and currency;
//   kind 'd'  a date or a time: a number next to a month name ("16 December", "Dec. 16"), a year (1900 to 2099), a
//             clock time ("10:30", "9am");
//   kind 'w'  a vague quantity word ("dozens", "several", "half").
// A new count must be the same value, scale and (when it names one) currency as a figure of an excerpt or of the old
// text: "N5 billion" for "N5 million" is a new figure, and a date's day ("16 December") never supports a count ("16 people").
const UNITS = { zero: 0, one: 1, two: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9, ten: 10, eleven: 11, twelve: 12,
  thirteen: 13, fourteen: 14, fifteen: 15, sixteen: 16, seventeen: 17, eighteen: 18, nineteen: 19 };
const TENS = { twenty: 20, thirty: 30, forty: 40, fifty: 50, sixty: 60, seventy: 70, eighty: 80, ninety: 90 };
const SCALE_WORDS = { hundred: 'h', thousand: 'k', million: 'm', billion: 'b', trillion: 't' };
const VAGUE = new Set(['dozen', 'dozens', 'tens', 'hundreds', 'thousands', 'millions', 'billions', 'trillions', 'scores', 'several', 'numerous', 'few', 'many',
  'handful', 'countless', 'half', 'halved', 'majority', 'most', 'double', 'doubled', 'triple', 'tripled', 'quadruple', 'quadrupled', 'twice', 'thrice']);
const FRACTION = /^(?:one|two|three|four|five|nine)-(?:half|halves|thirds?|quarters?|fifths?|tenths?)$/;
const isNumberWord = (w) => w in UNITS || w in TENS || w in SCALE_WORDS;
// "one" is not a figure in "the one", "one of", "one-off" ... (TextChecks::pronounOne and the skill's list).
const ONE_BEFORE = new Set(['no', 'any', 'every', 'each', 'the', 'this', 'that', 'which']);
const ONE_AFTER = new Set(['of', 'another', 'by', 'after']);
const MONTH = String.raw`(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)`;
const SCALE_OF = { thousand: 'k', k: 'k', million: 'm', mn: 'm', m: 'm', billion: 'b', bn: 'b', b: 'b', trillion: 't', trn: 't', tn: 't', '%': '%', percent: '%', 'per cent': '%', percentage: '%' };
const CURRENCY_OF = { '₦': 'ngn', n: 'ngn', ngn: 'ngn', '$': 'usd', usd: 'usd', 'us$': 'usd', '£': 'gbp', gbp: 'gbp', '€': 'eur', eur: 'eur',
  ksh: 'kes', kes: 'kes', ghs: 'ghs', '₵': 'ghs', 'gh₵': 'ghs', r: 'zar', zar: 'zar', '¥': 'jpy', cfa: 'xof', fcfa: 'xof' };
const DIGIT_FIGURE = new RegExp(String.raw`(?<![\p{L}\p{N}.,:])(?:([₦$£€¥₵]|gh₵|us\$)\s?|(ngn|usd|gbp|eur|ksh|kes|ghs|zar|cfa|fcfa)\s?|([nr])(?=\d))?`
  + String.raw`(\d+(?:[.,:]\d+)*)(?:st|nd|rd|th)?(?:\s?(%|per\s?cent|percent|thousand|million|billion|trillion|bn|mn|trn|tn|k|m|b)(?![\p{L}\p{N}]))?`
  + String.raw`(?:\s?(am|pm|a\.m\.|p\.m\.))?`, 'gu');
const numberValue = (ws) => {
  let total = 0; let cur = 0;
  for (const w of ws) {
    if (w in UNITS) cur += UNITS[w];
    else if (w in TENS) cur += TENS[w];
    else if (w === 'hundred') cur = (cur || 1) * 100;
    else if (w === 'thousand') { total += (cur || 1) * 1000; cur = 0; } else return null;
  }
  return total + cur;
};
const plain = (num) => num.replace(/,(?=\d{3}(?!\d))/g, '');
export function figuresOf(text) {
  const t = clean(text).toLowerCase().replace(/[‐-―−]/g, '-');
  const out = [];
  for (const m of t.matchAll(DIGIT_FIGURE)) {
    const [raw, sym, code, letter, digits, scaleWord, ampm] = m;
    const cur = CURRENCY_OF[sym ?? code ?? letter ?? ''] ?? '';
    const scale = scaleWord ? SCALE_OF[scaleWord.replace(/\s+/g, ' ')] ?? '' : '';
    const num = plain(digits);
    const before = t.slice(Math.max(0, m.index - 12), m.index);
    const after = t.slice(m.index + raw.length, m.index + raw.length + 14);
    const isDate = !cur && !scale && (ampm || /:/.test(num) || (/^\d{4}$/.test(num) && +num >= 1900 && +num <= 2099)
      || new RegExp(String.raw`^\s*(?:of\s+)?${MONTH}(?![\p{L}])`, 'u').test(after) || new RegExp(String.raw`(?<![\p{L}])${MONTH}\.?\s*$`, 'u').test(before));
    out.push({ kind: isDate ? 'd' : 'n', num, scale, cur, raw: raw.trim() });
  }
  // Number words, read in the text without the digit figures (so the "million" of "N5 million" is not read twice).
  const w = t.replace(DIGIT_FIGURE, ' 0 ').split(/[^\p{L}-]+/u).filter(Boolean);
  for (let i = 0; i < w.length; i++) {
    if (FRACTION.test(w[i])) { out.push({ kind: 'w', num: w[i], scale: '', cur: '', raw: w[i] }); continue; }
    if (VAGUE.has(w[i])) { out.push({ kind: 'w', num: w[i], scale: '', cur: '', raw: w[i] }); continue; }
    const parts = (x) => x.split('-').filter(Boolean);
    if (!(parts(w[i]).length > 0 && parts(w[i]).every(isNumberWord))) continue;
    let j = i; const seq = [];
    while (j < w.length && (parts(w[j]).length > 0 && parts(w[j]).every(isNumberWord) || (w[j] === 'and' && seq.length > 0 && j + 1 < w.length && parts(w[j + 1]).every(isNumberWord)))) {
      if (w[j] !== 'and') seq.push(...parts(w[j]));
      j++;
    }
    const raw = w.slice(i, j).join(' ');
    i = j - 1;
    if (raw === 'one' && (ONE_BEFORE.has(w[j - 2]) || ONE_AFTER.has(w[j]))) continue;
    let scale = '';
    let nums = seq;
    if (['million', 'billion', 'trillion'].includes(seq[seq.length - 1])) { scale = SCALE_WORDS[seq[seq.length - 1]]; nums = seq.slice(0, -1); }
    const value = nums.length === 0 ? 1 : numberValue(nums);
    out.push({ kind: 'n', num: value === null ? raw : String(value), scale, cur: '', raw });
  }
  return out;
}
// Whether figure `f` is supported by one of `pool` (figures of the texts it may come from).
function figureSupported(f, pool) {
  if (f.kind === 'w') return pool.some((p) => p.kind === 'w' && p.num === f.num);
  if (f.kind === 'd') return pool.some((p) => p.num === f.num && p.scale === '');
  return pool.some((p) => p.kind === 'n' && p.num === f.num && p.scale === f.scale && (f.cur === '' || p.cur === f.cur));
}
// The days and years of the event date and of the sources' publication dates (a rewrite may write the date out).
function dateTokens(pkg) {
  const out = new Set();
  for (const d of [pkg.event_date, ...(Array.isArray(pkg.sources) ? pkg.sources.filter(isObj).map((s) => s.published_at) : [])]) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(str(d));
    if (m) { out.add(m[1]); out.add(String(Number(m[3]))); }
  }
  return out;
}
const stable = (v) => JSON.stringify(v, (k, x) => (isObj(x) ? Object.fromEntries(Object.keys(x).sort().map((key) => [key, x[key]])) : x));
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
  const tooLarge = oversized(after);
  if (tooLarge) return { ok: false, problems: [tooLarge] };
  for (const k of new Set([...Object.keys(before), ...Object.keys(after)])) {
    if (!EDITABLE.has(k) && stable(before[k]) !== stable(after[k])) problems.push(`"${oneLine(k, 40)}" was changed; only the headline, summary, body and claim texts may change`);
  }
  for (const k of ['headline', 'summary', 'body']) if (typeof after[k] !== 'string' || after[k].trim() === '') problems.push(`the ${k} is missing`);
  if (problems.length > 0) return { ok: false, problems };
  const movement = isMovementStory(before);

  // Claims: every original claim kept with its sources, weight and credit (a credited claim's text unchanged: G3 reads
  // its wording); new claims are uncredited background from the package's own sources, never in a movement story.
  const sourceIds = new Set((Array.isArray(before.sources) ? before.sources : []).filter(isObj).map((s) => str(s.id)));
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
          if (k !== 'text' && stable(old[k]) !== stable(c[k])) problems.push(`claim ${id}: "${oneLine(k, 40)}" was changed; only its text may change`);
        }
        if (str(old.attributed_to).trim() !== '' && c.text !== old.text) problems.push(`claim ${id} is credited to ${oneLine(old.attributed_to, 80)}; its text may not change`);
        continue;
      }
      if (movement) { problems.push(`new claim ${id}: a movement story gets no new claims`); continue; }
      const ids = Array.isArray(c.source_ids) ? c.source_ids : [];
      if (ids.length === 0 || ids.some((x) => typeof x !== 'string' || !sourceIds.has(x))) problems.push(`new claim ${id} must cite sources of the package`);
      if (Object.keys(c).some((k) => !['id', 'text', 'consequential', 'source_ids', 'attributed_to'].includes(k))) problems.push(`new claim ${id} has keys a claim does not have`);
      if (c.consequential !== false) problems.push(`new claim ${id} must be background ("consequential": false)`);
      if (c.attributed_to !== undefined && c.attributed_to !== '') problems.push(`new claim ${id} may not credit anyone ("attributed_to")`);
    }
    for (const id of oldClaims.keys()) if (!seen.has(id)) problems.push(`claim ${id} was removed`);
  }

  // No new figure or quantity word, quotation, link, web address or watched movement name (claim texts included); the
  // closing Sources line and the disclosure line kept.
  const claimTexts = (p) => (Array.isArray(p.claims) ? p.claims : []).filter(isObj).map((c) => str(c.text));
  const oldReader = Object.values(readerTexts(before)).join('\n');
  const newReader = Object.values(readerTexts(after)).join('\n');
  const oldAddresses = addressesIn([str(before.headline), str(before.summary), str(before.body), ...claimTexts(before)].join('\n'));
  for (const a of addressesIn([str(after.headline), str(after.summary), str(after.body), ...claimTexts(after)].join('\n'))) {
    if (!oldAddresses.has(a)) problems.push(`new web address ${oneLine(a, 120)}`);
  }
  const excerpts = (Array.isArray(before.sources) ? before.sources : []).filter(isObj).map((s) => str(s.excerpt));
  const dates = dateTokens(before);
  // Story text: a figure of an excerpt or of the old story text (a date also from the event and publication dates).
  // Claim texts: also a figure of the old claim texts.
  const readerPool = [...excerpts.flatMap(figuresOf), ...figuresOf(oldReader)];
  const claimPool = [...readerPool, ...figuresOf(claimTexts(before).join('\n'))];
  const reported = new Set();
  for (const [figures, pool, where] of [[figuresOf(newReader), readerPool, 'story'], [figuresOf(claimTexts(after).join('\n')), claimPool, 'claims']]) {
    for (const f of figures) {
      if (figureSupported(f, pool) || (f.kind === 'd' && dates.has(f.num))) continue;
      if (reported.has(f.raw)) continue;
      reported.add(f.raw);
      problems.push(`new figure "${oneLine(f.raw, 40)}" in the ${where} is in no excerpt`);
    }
  }
  const oldQuotes = new Set([...Object.values(readerTexts(before)), ...claimTexts(before)].flatMap(quotations).map(normalised));
  for (const q of [...Object.values(readerTexts(after)), ...claimTexts(after)].flatMap(quotations)) {
    if (!oldQuotes.has(normalised(q))) problems.push(`new quotation "${oneLine(q, 80)}"; quotations may not be added or changed`);
  }
  const oldLinks = linksOf(before.body);
  for (const l of linksOf(after.body)) if (!oldLinks.has(l)) problems.push(`new link ${oneLine(l, 120)}`);
  if (closingLines(before.body) !== closingLines(after.body)) problems.push('the closing Sources line was changed');
  if (CONFIRM.test(str(before.body)) && !CONFIRM.test(str(after.body))) problems.push('the "could not independently confirm" line was removed');
  if (/(^|\n)[ \t]{0,3}>/.test(str(after.body)) && !/(^|\n)[ \t]{0,3}>/.test(str(before.body))) problems.push('a block quote was added');
  const watchedBefore = new Set(watchedTerms(before));
  for (const w of watchedTerms(after)) if (!watchedBefore.has(w)) problems.push(`the rewrite names the watched movement "${w}", which the story did not`);

  // A movement story is reworded only: not built out, and no loaded word added (MovementChecks::loadedTerms).
  if (movement) {
    if (countWords(str(after.body)) > countWords(str(before.body)) + 25) problems.push('a movement story may be reworded but not made longer');
    for (const term of LOADED_TERMS) if (loadedCount(newReader, term) > loadedCount(oldReader, term)) problems.push(`the loaded word "${term}" was added to a movement story`);
  }

  // The server's limits, never worse than before.
  for (const [field, lim] of [['headline', SEARCH.headline], ['summary', SEARCH.summary]]) {
    const n = after[field].trim().length; const was = str(before[field]).trim().length;
    if ((n < lim.min || n > lim.max) && was >= lim.min && was <= lim.max) problems.push(`the ${field} has ${n} characters (${lim.min} to ${lim.max})`);
  }
  const bw = countWords(after.body); const bwas = countWords(str(before.body));
  if ((bw < SEARCH.body.min || bw > SEARCH.body.max) && bwas >= SEARCH.body.min && bwas <= SEARCH.body.max) problems.push(`the body has ${bw} words (${SEARCH.body.min} to ${SEARCH.body.max})`);
  const exc = excerpts.map((text, i) => ({ id: String(i), text }));
  const longBefore = longestRun(readerTexts(before), exc); const longAfter = longestRun(readerTexts(after), exc);
  if (longAfter >= SEARCH.serverCopyWords || (longAfter >= SEARCH.copyFlagWords && longAfter > longBefore)) {
    problems.push(`${longAfter} words in a row are the same as an excerpt (at most 8)`);
  }
  // A credit the server requires (G1 waiver / G3) stays in the headline, in a form the server reads as a credit.
  const required = requiredCredits(before).flatMap(creditForms);
  if (required.some((n) => mentions(before.headline, n)) && !required.some((n) => mentions(after.headline, n))) {
    problems.push('the headline no longer credits the name the server requires it to credit');
  } else if (required.some((n) => headlineCredits(before.headline, n)) && !required.some((n) => headlineCredits(after.headline, n))) {
    problems.push(`the headline must credit ${oneLine(required[0], 80)} as the server reads a credit ("<the news>, ${oneLine(required[0], 80)} says", "${oneLine(required[0], 80)} says ...")`);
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
    if (!isObj(pkg) || oversized(pkg)) continue; // the server's check reports a broken or oversized package
    const findings = packageFindings(pkg);
    writeJson(path.join(s.root, `flags-${id}.json`), { id, findings, required_credits: requiredCredits(pkg), movement_story: isMovementStory(pkg), before: figuresFor(pkg) });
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

// search-review: after the stage. Returns [[id, outcome], ...] for the runner's log. It fails closed: when a package
// cannot be reviewed its rewrite is undone, and when the step itself fails every flagged package goes back to its
// frozen copy before the error is passed on (the runner then goes on to the server's check with the originals).
export function searchReview({ d }) {
  const s = searchDirs(d);
  const pending = readObj(path.join(s.root, 'pending.json'));
  const ids = Array.isArray(pending?.ids) ? pending.ids.filter((x) => typeof x === 'string' && ID.test(x)) : [];
  if (ids.length === 0) return [];
  try {
    return reviewAll(d, s, ids);
  } catch (error) {
    for (const id of ids) {
      const raw = readText(path.join(s.before, `pkg-${id}.json`));
      if (raw !== null) fs.writeFileSync(path.join(d.work, `pkg-${id}.json`), raw);
    }
    try { restoreOthers(d, s, ids); } catch { /* the packages are back; the error below is reported */ }
    try {
      writeJson(path.join(s.root, 'summary.json'), { ...summarise([]), packages: ids.length, undone: ids.length, error: 'the review failed, so every rewrite was undone' });
      fs.rmSync(path.join(s.root, 'pending.json'), { force: true });
    } catch { /* reported below */ }
    throw error;
  }
}

// Every other file of work/ that was there before the stage (packages, photos, drops, candidate lists, injection notes,
// the research summary) and that the stage changed or removed is put back as it was. A file the stage added is removed
// when the runner would read it (a package, photo, drop or candidate list); any other new file is left (the runner never
// reads it).
function restoreOthers(d, s, ids) {
  const out = [];
  const allowed = new Set(ids.flatMap((id) => [`pkg-${id}.json`, `search-${id}.json`]));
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
  return out;
}

const parse = (raw) => { try { return JSON.parse(raw ?? ''); } catch { return null; } };
const figuresFor = (pkg) => {
  const excerpts = (Array.isArray(pkg.sources) ? pkg.sources : []).filter(isObj).map((x) => ({ id: str(x.id), text: str(x.excerpt) }));
  return { body_words: bodyWords(pkg), longest_shared_run: longestRun(readerTexts(pkg), excerpts), attribution_headline: attributionHeadline(pkg) !== null, credit_first: creditFirstHeadline(pkg) !== null, headline: oneLine(pkg.headline, 200) };
};

function reviewAll(d, s, ids) {
  const out = restoreOthers(d, s, ids);
  const results = [];
  for (const id of ids) {
    const beforeRaw = readText(path.join(s.before, `pkg-${id}.json`));
    const before = parse(beforeRaw);
    if (!isObj(before)) continue;
    const result = { id, outcome: 'unchanged', problems: [], changes: [] };
    const target = path.join(d.work, `pkg-${id}.json`);
    let after = null;
    try {
      const afterRaw = readText(target);
      after = parse(afterRaw);
      const note = readObj(path.join(d.work, `search-${id}.json`));
      result.changes = (Array.isArray(note?.changes) ? note.changes : []).slice(0, 12).map((c) => oneLine(c, 200)).filter(Boolean);
      if (note?.injection_seen) result.injection_seen = oneLine(note.injection_seen, 300);
      if (afterRaw !== beforeRaw) {
        const r = reviewPackage(before, after);
        if (r.ok) result.outcome = 'rewritten';
        else {
          result.outcome = 'rewrite undone';
          result.problems = r.problems.slice(0, 10).map((p) => oneLine(p, 200));
        }
      }
    } catch {
      result.outcome = 'rewrite undone';
      result.problems = ['the rewrite could not be reviewed'];
    }
    if (result.outcome !== 'rewritten' && readText(target) !== beforeRaw) fs.writeFileSync(target, beforeRaw);
    const final = result.outcome === 'rewritten' ? after : before;
    const flags = readObj(path.join(s.root, `flags-${id}.json`));
    result.before = isObj(flags?.before) ? flags.before : null;
    try {
      result.after = figuresFor(final);
      result.remaining = packageFindings(final).map((f) => f.type);
    } catch {
      result.after = null;
      result.remaining = [];
    }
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
