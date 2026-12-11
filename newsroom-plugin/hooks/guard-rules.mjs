// Newsroom guard (NR-SEC-1, v2). Imported by guard.mjs and by the tests.
//
// v2 is an ALLOWLIST (review findings #33-#35): newsroom agents hold no tokens and get no shell.
//  * Only the tools in ALLOWED_TOOLS may run; Bash, PowerShell and anything unknown are refused.
//  * File tools may read only inside the desk folder and this plugin (or, when the stage has its own
//    read list NM_READ_ROOTS, only those files and folders, the plugin and the stage's write folder),
//    and write only inside the stage's write folder. Network (UNC), device and stream paths are refused
//    before any file system call (review R2-21). A path must lie inside an allowed root as written
//    before it is canonicalised; it is then canonicalised (realpathSync.native expands Windows 8.3
//    short names such as SSH~1) and compared again.
//  * Grep searches only inside run/ or the plugin, and no Grep or Glob pattern may name a secret file
//    (review R2-23).
//  * WebFetch / WebSearch: no private hosts, no credentials in URLs, short query strings, no long
//    token-like strings, never the newsroom API. This is a heuristic against accidental or careless
//    leaks, NOT an exfiltration barrier: data split into short pieces still passes. The barrier is that
//    nothing secret is reachable (no tokens in any stage, secret files refused).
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
  return allowed.some((r) => inside(c, r)) ? null : refusal;
}

function badPattern(pattern) {
  const s = String(pattern || '');
  if (remotePath(s) || path.isAbsolute(s) || /^[a-z]:/i.test(s) || /(^|[\\/])\.\.([\\/]|$)/.test(s) || s.includes('~')) return 'file patterns must stay inside the folder';
  if (SECRET_PATTERN.test(s)) return 'this file is off limits to the newsroom';
  return null;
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

function safeDecode(s) {
  try { return decodeURIComponent(s); } catch { return s; }
}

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
  if (/nmr_/i.test(raw) || /nmr_/i.test(safeDecode(String(raw))) || TOKENISH.test(safeDecode(u.pathname + u.search + u.hash))) return 'addresses that carry token-like data are not allowed';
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
      const p = input.path === undefined || input.path === null || input.path === '' ? cwd : input.path;
      const bad = checkPath(p, roots, cwd, false);
      if (bad) return bad;
      if (tool === 'Glob') return badPattern(input.pattern);
      return (input.glob ? badPattern(input.glob) : null) || grepScope(p, roots, cwd);
    }
    return null;
  }

  if (tool === 'WebFetch') return checkUrl(input.url);

  if (tool === 'WebSearch') {
    const q = String(input.query || '');
    if (q.length > 300) return 'search queries must be short';
    if (/nmr_/i.test(q) || TOKENISH.test(q)) return 'search queries may not carry token-like data';
    return null;
  }

  return null;
}
