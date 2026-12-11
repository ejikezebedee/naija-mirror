// Newsroom guard (NR-SEC-1, v2). Imported by guard.mjs and by the tests.
//
// v2 is an ALLOWLIST (review findings #33-#35): newsroom agents hold no tokens and get no shell.
//  * Only the tools in ALLOWED_TOOLS may run; Bash, PowerShell and anything unknown are refused.
//  * File tools may read only inside the desk folder and this plugin, and write only inside the
//    stage's write folder. Paths are canonicalised (realpathSync.native expands Windows 8.3 short
//    names such as SSH~1) before they are compared.
//  * WebFetch / WebSearch may not carry data out: no private hosts, no credentials in URLs,
//    short query strings, no long token-like strings, never the newsroom API.
// The roots come from the runner's environment: NM_DESK, NM_PLUGIN_ROOT (or CLAUDE_PLUGIN_ROOT)
// and NM_WRITE_ROOT. If they are missing, every file tool is refused (fail closed).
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
// Token-like data: a single unbroken "word" of 40+ letters, digits, + or = (a secret, a key, base64). Ordinary web
// addresses break words with / _ - . and so on (deep paths, Wikipedia and Commons titles, slugs), so they pass.
const TOKENISH = { test: (s) => String(s).split(/[^A-Za-z0-9+=]+/).some((w) => w.length >= 40) };

export function rootsFromEnv(env = process.env) {
  return {
    desk: env.NM_DESK || null,
    plugin: env.NM_PLUGIN_ROOT || env.CLAUDE_PLUGIN_ROOT || null,
    write: env.NM_WRITE_ROOT || null,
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

function inside(child, root) {
  if (!root) return false;
  const c = path.normalize(child).toLowerCase();
  const r = path.normalize(canonical(root)).toLowerCase().replace(/[\\/]+$/, '');
  return c === r || c.startsWith(r + path.sep);
}

function checkPath(p, roots, cwd, write) {
  if (!p) return null;
  if (SHORT_NAME.test(p)) return 'short (8.3) file names are not allowed';
  const c = canonical(p, cwd);
  if (SECRET_NAME.test(c)) return 'this file is off limits to the newsroom';
  if (write) return inside(c, roots.write) ? null : 'the newsroom may only write inside this stage\'s folder';
  return inside(c, roots.desk) || inside(c, roots.plugin) ? null : 'the newsroom may only read its desk folder and its own plugin';
}

function badPattern(pattern) {
  const s = String(pattern || '');
  if (path.isAbsolute(s) || /^[a-z]:/i.test(s) || /(^|[\\/])\.\.([\\/]|$)/.test(s) || s.includes('~')) return 'file patterns must stay inside the folder';
  return null;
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
  if (/nmr_/i.test(raw) || TOKENISH.test(safeDecode(u.pathname + u.search + u.hash))) return 'addresses that carry token-like data are not allowed';
  return null;
}

export function check(event, roots = rootsFromEnv()) {
  if (!event || typeof event !== 'object') return 'unreadable tool call';
  const tool = String(event.tool_name || '');
  const input = event.tool_input || {};
  const cwd = event.cwd || process.cwd();

  if (!ALLOWED_TOOLS.has(tool)) return `the tool ${tool || '(none)'} is not allowed in the newsroom`;

  if (FILE_TOOLS.has(tool)) {
    if (!roots.desk || !roots.plugin || (WRITE_TOOLS.has(tool) && !roots.write)) return 'newsroom folders are not configured';
    const p = input.file_path || input.notebook_path || input.path || (tool === 'Glob' || tool === 'Grep' ? cwd : '');
    const bad = checkPath(p, roots, cwd, WRITE_TOOLS.has(tool));
    if (bad) return bad;
    if (tool === 'Glob') return badPattern(input.pattern);
    if (tool === 'Grep') return input.glob ? badPattern(input.glob) : null;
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
