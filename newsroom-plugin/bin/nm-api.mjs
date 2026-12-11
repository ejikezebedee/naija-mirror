#!/usr/bin/env node
// nm-api.mjs — the newsroom's only way to write to The Naija Mirror (requirements NR-4.1, NR-4.2, NR-SEC-2).
//
// Usage:
//   node nm-api.mjs <role> <METHOD> <path> [body.json]
//     role   research | publish      (selects the token: research = submit, publish = verify/publish/correct)
//     path   API path under /api/newsroom/v1, e.g. /status, /packages, /packages/12/publish
//     body   a JSON file (POST only)
//
// The token is read from %USERPROFILE%\.naija-mirror\tokens\<role>.token and never printed.
// Every POST carries an Idempotency-Key derived from role + method + path + body, so a retry of the same request
// can never publish twice. Network errors and 5xx are retried 3 times with backoff; 4xx (gate refusals) are not.
// Output: one JSON object on stdout {status, ok, body}. Exit 0 on 2xx, 3 on 4xx, 4 on network/5xx failure, 2 on bad use.
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { homedir } from 'node:os';
import { join } from 'node:path';

export const ALLOWED_BASES = [
  'https://thenaijamirror.com/api/newsroom/v1',
  'https://staging.thenaijamirror.com/api/newsroom/v1',
  'http://127.0.0.1:8000/api/newsroom/v1',
  'http://localhost:8000/api/newsroom/v1',
];
export const ROLES = ['research', 'publish'];

export function baseUrl(env = process.env) {
  const base = (env.NM_API_BASE || ALLOWED_BASES[0]).replace(/\/+$/, '');
  if (!ALLOWED_BASES.includes(base)) throw new Error(`NM_API_BASE ${base} is not an allowed newsroom API address`);
  return base;
}

export function validPath(path) {
  return typeof path === 'string' && /^\/[a-z0-9\-_/?=&.:%]*$/i.test(path) && !path.includes('..') && !path.includes('//');
}

export function idempotencyKey(role, method, path, body) {
  return 'nm-' + createHash('sha256').update([role, method.toUpperCase(), path, body ?? ''].join('\n')).digest('hex').slice(0, 48);
}

export function tokenPath(role, env = process.env) {
  const dir = env.NM_TOKEN_DIR || join(env.USERPROFILE || homedir(), '.naija-mirror', 'tokens');
  return join(dir, `${role}.token`);
}

export function redact(text, token) {
  if (!token) return text;
  return String(text).split(token).join('[REDACTED]');
}

export async function call({ role, method, path, body = null, env = process.env, fetchImpl = fetch, sleep = (ms) => new Promise((r) => setTimeout(r, ms)), retries = 3 }) {
  if (!ROLES.includes(role)) throw new Error(`role must be one of ${ROLES.join(', ')}`);
  method = String(method).toUpperCase();
  if (!['GET', 'POST'].includes(method)) throw new Error('method must be GET or POST');
  if (!validPath(path)) throw new Error('invalid API path');
  if (method === 'GET' && body !== null) throw new Error('GET takes no body');
  if (body !== null) JSON.parse(body); // must be valid JSON

  const token = readFileSync(tokenPath(role, env), 'utf8').trim();
  if (!/^[A-Za-z0-9_\-.|]{20,200}$/.test(token)) throw new Error(`the ${role} token file is empty or malformed`);

  const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json', 'User-Agent': 'naija-mirror-newsroom/1.0' };
  if (method === 'POST') {
    headers['Content-Type'] = 'application/json';
    headers['Idempotency-Key'] = idempotencyKey(role, method, path, body);
  }
  const url = baseUrl(env) + path;

  let lastError = null;
  for (let attempt = 0; attempt <= retries; attempt++) {
    if (attempt > 0) await sleep(1000 * 2 ** (attempt - 1));
    try {
      const res = await fetchImpl(url, { method, headers, body: body ?? undefined, redirect: 'error', signal: AbortSignal.timeout(60000) });
      const text = await res.text();
      let parsed;
      try { parsed = JSON.parse(text); } catch { parsed = { raw: redact(text, token).slice(0, 2000) }; }
      if (res.status >= 500) { lastError = { status: res.status, ok: false, body: parsed }; continue; }
      return { status: res.status, ok: res.status >= 200 && res.status < 300, body: parsed };
    } catch (e) {
      lastError = { status: 0, ok: false, body: { error: redact(e?.message || String(e), token) } };
    }
  }
  return lastError;
}

async function cli(argv) {
  const [role, method, path, file] = argv;
  if (!role || !method || !path) {
    process.stderr.write('usage: node nm-api.mjs <research|publish> <GET|POST> <path> [body.json]\n');
    return 2;
  }
  try {
    const body = file ? readFileSync(file, 'utf8') : (method.toUpperCase() === 'POST' ? '{}' : null);
    const result = await call({ role, method, path, body });
    process.stdout.write(JSON.stringify(result, null, 2) + '\n');
    if (result.ok) return 0;
    return result.status >= 400 && result.status < 500 ? 3 : 4;
  } catch (e) {
    process.stdout.write(JSON.stringify({ status: 0, ok: false, body: { error: e.message } }) + '\n');
    return 2;
  }
}

if (process.argv[1] && /nm-api\.mjs$/.test(process.argv[1])) {
  cli(process.argv.slice(2)).then((code) => process.exit(code));
}
