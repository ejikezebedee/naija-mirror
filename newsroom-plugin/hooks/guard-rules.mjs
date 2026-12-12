// Newsroom guard (NR-SEC-1, v2). Imported by guard.mjs and by the tests.
//
// v2 is an ALLOWLIST (review findings #33-#35): newsroom agents hold no tokens and get no shell.
//  * Only the tools in ALLOWED_TOOLS may run; Bash, PowerShell and anything unknown are refused.
//  * File tools may read only inside the desk folder and this plugin (or, when the stage has its own
//    read list NM_READ_ROOTS, only those files and folders, the plugin and the stage's write folder),
//    and write only inside the stage's write folder. Network (UNC), device and stream paths are refused
//    before any file system call (review R2-21). A path must lie inside an allowed root as written
//    before it is canonicalised; it is then canonicalised (realpathSync.native expands Windows 8.3
//    short names such as SSH~1) and compared again. Nothing inside <desk>\beats (the beat desks' own folders,
//    task NB) can be read, written, searched or listed from a desk's stages: paths inside it are refused, and a Glob
//    or Grep that searches a folder holding it (the desk root) may not use a pattern that could reach into it.
//  * Grep searches only inside run/ or the plugin, and no Grep or Glob pattern may name a secret file
//    (review R2-23). An absolute pattern is allowed only when its fixed folder part is readable like a path
//    (so an agent can search the plugin by its full path), and its wildcard part follows the pattern rules.
//  * WebFetch / WebSearch: no private hosts, no credentials in URLs, short query strings, no long
//    token-like strings, no newsroom key (nmr_) or Claude credential (sk-ant-) prefix, no random-looking runs of
//    40+ base64url characters, never the newsroom API. This is a heuristic against accidental or careless
//    leaks, NOT an exfiltration barrier: data split into short pieces (under 40 characters each, or the
//    sk-ant- prefix broken by other characters) still passes. The barrier is that nothing secret is
//    reachable (no tokens in any stage, secret files refused).
// The roots come from the runner's environment: NM_DESK, NM_PLUGIN_ROOT (or CLAUDE_PLUGIN_ROOT),
// NM_WRITE_ROOT and optionally NM_READ_ROOTS (separated by ';'). If the desk, plugin or (for writes)
// write root is missing, every file tool is refused (fail closed).
import fs from 'node:fs';
import path from 'node:path';

export const ALLOWED_TOOLS = new Set([
  'Read', 'Write', 'Edit', 'MultiEdit', 'Glob', 'Grep', 'WebFetch', 'WebSearch',
  'Agent', 'Task', 'Skill', 'TodoWrite', 'ToolSearch', 'StructuredOutput',
]);
const FILE_TOOLS = new Set(['Read', 'Write', 'Edit', 'MultiEdit', 'Glob', 'Grep']);
const WRITE_TOOLS = new Set(['Write', 'Edit', 'MultiEdit']);

// Names that are never readable, even inside an allowed root.
const SECRET_NAME = /(^|[\\/])(\.env(\.[^\\/]*)?|\.git|\.ssh|\.aws|\.claude|\.naija-mirror|[^\\/]*\.token(\.dpapi)?|id_(rsa|ed25519|ecdsa)[^\\/]*|[^\\/]*credentials[^\\/]*)([\\/]|$)/i;
const SHORT_NAME = /(^|[\\/])[^\\/]*~\d+([\\/.]|$)/;
// A pattern (Grep glob, Glob pattern) that names or could name a secret file.
const SECRET_PATTERN = /\.env|\.git|\.ssh|\.aws|\.claude|naija-mirror|token|credential|id_(rsa|ed25519|ecdsa)|\.dpapi/i;
// Token-like data: a single unbroken "word" of 40+ letters, digits, + or = (a secret, a key, base64). Ordinary web
// addresses break words with / _ - . and so on (deep paths, Wikipedia and Commons titles, slugs), so they pass.
const TOKENISH = { test: (s) => String(s).split(/[^A-Za-z0-9+=]+/).some((w) => w.length >= 40) };
// Claude credentials: the subscription token the AI stages hold (sk-ant-oat01-...) and API keys (sk-ant-api03-...). Their
// body is base64url, so - and _ break it into short words that TOKENISH lets through (review of 2026-12-12: 332 of 500
// random token prefixes passed). Any address or query that names the sk-ant- prefix is refused: as written, with the
// tabs and line breaks a browser drops taken out, as the address parser reads it (host names lower-cased and
// IDN-mapped), and with every %XX escape decoded on its own, again and again until nothing changes (see decodedForms).
const CLAUDE_KEY = /sk-ant-/i;
// A run of base64url characters (letters, digits, - and _) that reads like random data rather than words: at least 40
// characters (the same length as TOKENISH) with both capital and small letters, and at least six switches between
// capitals, small letters and digits inside it (a capital followed by small letters, as in a Title_Case word, does not
// count). Random base64url has about four such switches every ten characters; words, slugs, Title_Case Wikipedia
// titles, CamelCase names, and ids without capitals (lower-case hex, UUIDs, BBC ids) have few or none, or are not
// counted at all. Shorter random ids are ordinary in the addresses a news desk fetches (verification of 2026-12-12: a
// 16-character minimum refused YouTube playlist and channel ids, Spotify episode ids, Google Drive file ids and share
// links' si= and fbclid= values), so they pass; an unbroken token body (95 characters) does not.
const RANDOM_RUN = /[A-Za-z0-9_-]{40,}/g;
const cls = (c) => (c >= 'A' && c <= 'Z' ? 'U' : c >= 'a' && c <= 'z' ? 'L' : c >= '0' && c <= '9' ? 'D' : null);
export function randomLooking(s) {
  for (const run of String(s).match(RANDOM_RUN) ?? []) {
    if (!/[A-Z]/.test(run) || !/[a-z]/.test(run)) continue;
    let switches = 0;
    for (let i = 1; i < run.length; i++) {
      const a = cls(run[i - 1]); const b = cls(run[i]);
      if (a && b && a !== b && !(a === 'U' && b === 'L')) switches++;
    }
    if (switches >= 6) return true;
  }
  return false;
}
// The forms of one address or query that are checked: as written with tabs and line breaks taken out (the address
// parser drops them), then with every %XX escape decoded, each on its own (a malformed escape elsewhere, such as a
// trailing %zz or 50%, does not stop the others from being decoded), again until nothing changes (%25 hides a %). A
// receiving server decodes each part on its own too (verification of 2026-12-12: decodeURIComponent over the whole
// string gave up on one bad escape, and three rounds missed a token encoded four times). null when it still changes
// after MAX_DECODES rounds: no real address is encoded that often, so it is refused.
const MAX_DECODES = 32;
const ESCAPE = /%([0-9a-f]{2})/gi;
const BROWSER_DROPS = /[\t\n\r]/g;
export function decodedForms(s) {
  const out = [String(s).replace(BROWSER_DROPS, '')];
  for (let i = 0; i < MAX_DECODES; i++) {
    const last = out[out.length - 1];
    const d = last.replace(ESCAPE, (_, h) => String.fromCharCode(parseInt(h, 16))).replace(BROWSER_DROPS, '');
    if (d === last) return out;
    out.push(d);
  }
  return null;
}
// Credential-like data in an address or a search query, or null.
export function credentialLike(s) {
  const forms = decodedForms(s);
  if (forms === null) return 'token-like';
  if (forms.some((f) => /nmr_/i.test(f) || CLAUDE_KEY.test(f))) return 'token';
  if (forms.some((f) => TOKENISH.test(f) || randomLooking(f))) return 'token-like';
  return null;
}

export function rootsFromEnv(env = process.env) {
  return {
    desk: env.NM_DESK || null,
    plugin: env.NM_PLUGIN_ROOT || env.CLAUDE_PLUGIN_ROOT || null,
    write: env.NM_WRITE_ROOT || null,
    read: env.NM_READ_ROOTS ? env.NM_READ_ROOTS.split(';').map((s) => s.trim()).filter(Boolean) : null,
  };
}

// Canonical absolute path: resolve against cwd, then expand the longest existing prefix with
// realpathSync.native (follows links, expands 8.3 names) and re-append the missing tail.
export function canonical(p, cwd = process.cwd()) {
  let abs = path.resolve(cwd, p);
  const tail = [];
  for (;;) {
    try {
      const real = fs.realpathSync.native(abs);
      return path.join(real, ...tail.reverse());
    } catch {
      const parent = path.dirname(abs);
      if (parent === abs) return path.join(abs, ...tail.reverse());
      tail.push(path.basename(abs));
      abs = parent;
    }
  }
}

// Network shares (\\host\share, //host/share), device and long paths (\\?\, \\.\) and NTFS streams (file.txt:stream)
// are refused before anything touches the file system: opening a UNC path makes Windows contact that host
// (DNS, SMB with automatic NTLM sign-in) even if the path is refused afterwards (review R2-21).
export function remotePath(p) {
  const s = String(p);
  if (/^[\\/]{2}/.test(s)) return true;
  const rest = /^[a-z]:/i.test(s) ? s.slice(2) : s;
  return rest.includes(':') || s.includes('\0');
}

function lexicallyInside(child, root) {
  const c = path.normalize(child).toLowerCase();
  const r = path.normalize(path.resolve(root)).toLowerCase().replace(/[\\/]+$/, '');
  return c === r || c.startsWith(r + path.sep);
}

function inside(child, root) {
  if (!root) return false;
  const c = path.normalize(child).toLowerCase();
  const r = path.normalize(canonical(root)).toLowerCase().replace(/[\\/]+$/, '');
  return c === r || c.startsWith(r + path.sep);
}

// Beat desks (task NB): a beat desk is a folder inside the main desk, <desk>\beats\<beat>. Its stages get that folder
// as their own desk, so they cannot reach the main desk or another beat. The main desk's stages could otherwise read the
// beat desks' files as part of their desk; nothing inside <desk>\beats is readable or writable from any desk's stages.
function inBeatDesks(lexical, c, roots) {
  if (!roots.desk) return false;
  const beats = path.join(roots.desk, 'beats');
  return lexicallyInside(lexical, beats) || lexicallyInside(lexical, canonical(beats)) || inside(c, beats);
}

// A Glob or Grep that searches a folder holding <desk>\beats (in practice the desk root) could list the beat desks' file
// names through its pattern ('**/*', 'beats/**'), although every path inside them is refused (review of task NB).
function coversBeats(folder, roots, cwd) {
  if (!roots.desk) return false;
  const lexical = path.resolve(cwd, folder);
  const c = canonical(lexical);
  const beats = path.join(roots.desk, 'beats');
  return [beats, canonical(beats)].some((b) => lexicallyInside(b, lexical) || lexicallyInside(b, c));
}

// From such a folder a pattern of several parts must start with a named folder (no wildcard or extglob character)
// other than beats, and a pattern of one part (it matches names in that folder only) may not hold '**' (any depth).
// Windows ignores trailing dots and spaces in a name, so 'beats.' counts as 'beats'.
const BEATS_REFUSAL = 'the beat desks\' folders are off limits to this desk; search a folder such as run\\ instead';
const WILD_PART = /[*?[\]{}()!@+]/;
function beatsPattern(pattern) {
  const parts = String(pattern || '').split(/[\\/]+/).filter((x) => x !== '' && x !== '.');
  if (parts.length === 0) return null;
  if (parts.length === 1) return parts[0].includes('**') ? BEATS_REFUSAL : null;
  if (WILD_PART.test(parts[0]) || parts[0].replace(/[. ]+$/, '').toLowerCase() === 'beats') return BEATS_REFUSAL;
  return null;
}

function readRoots(roots) {
  return roots.read && roots.read.length ? [...roots.read, roots.plugin, roots.write].filter(Boolean) : [roots.desk, roots.plugin];
}

function checkPath(p, roots, cwd, write) {
  if (p === undefined || p === null || p === '') return null;
  if (typeof p !== 'string') return 'unreadable file path';
  if (remotePath(p) || remotePath(cwd)) return 'network, device and stream paths are not allowed';
  if (SHORT_NAME.test(p)) return 'short (8.3) file names are not allowed';
  const lexical = path.resolve(cwd, p);
  if (remotePath(lexical)) return 'network, device and stream paths are not allowed';
  const allowed = write ? [roots.write] : readRoots(roots);
  const refusal = write ? 'the newsroom may only write inside this stage\'s folder'
    : roots.read && roots.read.length ? 'this stage may only read its own files and the plugin'
      : 'the newsroom may only read its desk folder and its own plugin';
  // As written first (no file system call for a path outside every root), then canonicalised.
  if (!allowed.some((r) => r && (lexicallyInside(lexical, r) || lexicallyInside(lexical, canonical(r))))) return refusal;
  const c = canonical(lexical);
  if (SECRET_NAME.test(c) || SECRET_NAME.test(lexical)) return 'this file is off limits to the newsroom';
  if (inBeatDesks(lexical, c, roots)) return 'the beat desks\' folders are off limits to this desk';
  return allowed.some((r) => inside(c, r)) ? null : refusal;
}

function badPattern(pattern) {
  const s = String(pattern || '');
  if (remotePath(s) || path.isAbsolute(s) || /^[a-z]:/i.test(s) || /(^|[\\/])\.\.([\\/]|$)/.test(s) || s.includes('~')) return 'file patterns must stay inside the folder';
  if (SECRET_PATTERN.test(s)) return 'this file is off limits to the newsroom';
  return null;
}

// A Glob pattern or Grep glob. An absolute one (for example C:/.../newsroom-plugin/skills/**/SKILL.md, as an agent
// writes it when it searches the plugin) is split into its fixed folder part, checked like a Read path (inside an
// allowed root, no secret or short name), and its wildcard part, checked like a relative pattern. The secret-name
// words are looked for only in the wildcard part, because the fixed part is the real folder: the plugin's own path
// may contain "naija-mirror" (found in the local end-to-end trial, where a search of the plugin was refused).
const GLOB_CHARS = /[*?[\]{}]/;
function patternCheck(pattern, roots, cwd) {
  const s = String(pattern || '');
  if (!(path.isAbsolute(s) || /^[a-z]:/i.test(s))) return badPattern(s);
  if (remotePath(s) || /(^|[\\/])\.\.([\\/]|$)/.test(s) || s.includes('~') || !/^([a-z]:)?[\\/]/i.test(s)) return 'file patterns must stay inside the folder';
  const parts = s.split(/[\\/]+/);
  const first = parts.findIndex((x) => GLOB_CHARS.test(x));
  const fixed = first < 0 ? parts : parts.slice(0, first);
  if (fixed.filter(Boolean).length < 2) return 'file patterns must stay inside the folder';
  const bad = checkPath(fixed.join('/'), roots, cwd, false);
  if (bad) return bad;
  if (first < 0) return null;
  const wild = parts.slice(first).join('/');
  return badPattern(wild) || (coversBeats(fixed.join('/'), roots, cwd) ? beatsPattern(wild) : null);
}

// Grep reads file contents, so it may search a folder only inside run/ (written by the runner and the stages) or the
// plugin, never the desk root or anything that could hold a stray secret file (review R2-23). One named file is
// checked like a Read.
function grepScope(p, roots, cwd) {
  const c = canonical(path.resolve(cwd, p));
  let isFile = false;
  try { isFile = fs.statSync(c).isFile(); } catch { isFile = false; }
  if (isFile) return null;
  const runRoot = roots.desk ? path.join(roots.desk, 'run') : null;
  const ok = roots.read && roots.read.length ? readRoots(roots).some((r) => inside(c, r)) : inside(c, runRoot) || inside(c, roots.plugin);
  return ok ? null : 'Grep may search only inside run\\ or the plugin; read single files with Read';
}

const PRIVATE_HOST = /^(localhost|.*\.local|.*\.internal|.*\.lan|0\.0\.0\.0|127\.\d+\.\d+\.\d+|10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(1[6-9]|2\d|3[01])\.\d+\.\d+|169\.254\.\d+\.\d+|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d+\.\d+|\[.*\]|\d+|0x[0-9a-f]+)$/i;

// Tracking parameters of share links: never needed to fetch the page, and their values are long random ids. An address
// refused only because of one of them gets a reason that says to leave it out (the value is not let through: it could
// carry anything).
const TRACKING_PARAM = /^(fbclid|gclid|dclid|gbraid|wbraid|msclkid|yclid|twclid|ttclid|igshid|igsh|mc_eid|mc_cid|_hsenc|_hsmi|mkt_tok|oly_enc_id|oly_anon_id|__s|vero_id|si)$/i;

export function checkUrl(raw) {
  let u;
  try { u = new URL(String(raw)); } catch { return 'not a valid web address'; }
  if (u.protocol !== 'https:' && u.protocol !== 'http:') return 'only http(s) pages may be fetched';
  if (u.username || u.password) return 'addresses with credentials are not allowed';
  const host = u.hostname.toLowerCase();
  if (PRIVATE_HOST.test(host) || !host.includes('.')) return 'private network addresses are not allowed';
  if (host.split('.').some((label) => label.length > 40)) return 'unusual host names are not allowed';
  if (/(^|\.)thenaijamirror\.com$/.test(host) && /^\/api\//i.test(u.pathname)) return 'the newsroom API is called only by the runner';
  if ((u.search + u.hash).length > 256) return 'long query strings are not allowed';
  // The newsroom keys' and Claude's prefixes anywhere in the address: as written and as parsed (host, path, query,
  // fragment; a user part is refused above already); random looking runs in the path, query and fragment (host names
  // are checked above).
  const forms = [decodedForms(raw), decodedForms(u.href)];
  if (forms.includes(null)) return 'addresses encoded over and over are not allowed';
  if (forms.flat().some((f) => /nmr_/i.test(f) || CLAUDE_KEY.test(f))) return 'addresses that carry token-like data are not allowed';
  if (credentialLike(u.pathname + u.search + u.hash)) {
    const tracking = [...u.searchParams.keys()].filter((k) => TRACKING_PARAM.test(k));
    if (tracking.length > 0) {
      const kept = new URLSearchParams([...u.searchParams].filter(([k]) => !TRACKING_PARAM.test(k))).toString();
      if (!credentialLike(u.pathname + (kept ? `?${kept}` : '') + u.hash)) {
        return `addresses that carry token-like data are not allowed: leave out the tracking parameter ${[...new Set(tracking)].join(', ')} and fetch the address again`;
      }
    }
    return 'addresses that carry token-like data are not allowed';
  }
  return null;
}

export function check(event, roots = rootsFromEnv()) {
  if (!event || typeof event !== 'object') return 'unreadable tool call';
  const tool = String(event.tool_name || '');
  const input = event.tool_input && typeof event.tool_input === 'object' ? event.tool_input : {};
  const cwd = typeof event.cwd === 'string' && event.cwd ? event.cwd : process.cwd();

  if (!ALLOWED_TOOLS.has(tool)) return `the tool ${tool || '(none)'} is not allowed in the newsroom`;

  if (FILE_TOOLS.has(tool)) {
    if (!roots.desk || !roots.plugin || (WRITE_TOOLS.has(tool) && !roots.write)) return 'newsroom folders are not configured';
    // Every path field given is checked, not only the first one present. Glob and Grep search in `path`, or in the
    // current folder when it is missing OR empty: an empty path must not skip the check (review R2-50).
    for (const k of ['file_path', 'notebook_path', 'path']) {
      const bad = checkPath(input[k], roots, cwd, WRITE_TOOLS.has(tool));
      if (bad) return bad;
    }
    if (tool === 'Glob' || tool === 'Grep') {
      const noPath = input.path === undefined || input.path === null || input.path === '';
      const p = noPath ? cwd : input.path;
      // A Glob whose pattern is absolute searches where the pattern says, not in the current folder; patternCheck()
      // then checks the pattern's own folder instead (so a stage with a read list can search the plugin by full path).
      const absoluteGlob = tool === 'Glob' && noPath && (path.isAbsolute(String(input.pattern || '')) || /^[a-z]:/i.test(String(input.pattern || '')));
      const bad = absoluteGlob ? null : checkPath(p, roots, cwd, false);
      if (bad) return bad;
      // Searching a folder that holds the beat desks: Grep never (it reads contents; grepScope() refuses the desk root
      // anyway), Glob only with a pattern that cannot reach into them.
      const overBeats = !absoluteGlob && coversBeats(p, roots, cwd);
      if (overBeats && tool === 'Grep') return BEATS_REFUSAL;
      if (overBeats && beatsPattern(input.pattern)) return BEATS_REFUSAL;
      if (tool === 'Glob') return patternCheck(input.pattern, roots, cwd);
      return (input.glob ? patternCheck(input.glob, roots, cwd) : null) || grepScope(p, roots, cwd);
    }
    return null;
  }

  if (tool === 'WebFetch') return checkUrl(input.url);

  if (tool === 'WebSearch') {
    const q = String(input.query || '');
    if (q.length > 300) return 'search queries must be short';
    if (credentialLike(q)) return 'search queries may not carry token-like data';
    return null;
  }

  return null;
}
