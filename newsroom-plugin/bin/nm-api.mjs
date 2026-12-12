#!/usr/bin/env node
// nm-api.mjs — HTTP client for the newsroom API (NR-4.1, NR-4.2, NR-SEC-2). Used ONLY by the runner (nm-run.mjs);
// newsroom agents never run it and never hold a token (review findings #0/#36).
//
// Tokens come from environment variables that the PowerShell runner sets for the node process only, after
// decrypting the DPAPI-protected token files: NM_TOKEN_RESEARCH, NM_TOKEN_VERIFY, NM_TOKEN_PUBLISH.
// Every POST carries an Idempotency-Key derived from role + method + path + body, so a retry can never act twice.
// Network errors and 5xx are retried 3 times with backoff, always with the same key. 4xx answers are returned, with
// two exceptions that are waits, not new attempts (review R2-29, R2-30):
//  * 409 idempotency_in_progress: the first request with this key is still running on the server. Wait about 5 s and
//    ask again with the SAME key (at most 6 tries in all), until the server replays the stored answer.
//  * 429 rate_limited: the per-token limit. Wait for Retry-After (at most 120 s) and try again, at most 3 times.
// 409 idempotency_outcome_unknown (the server may already have acted, and will not run the request again for 24 h) is
// returned at once; the runner logs it and does not retry that item in the run. A "still running" answer after the
// last try, a network failure after the last retry and a server error are returned too; the runner treats them as an
// unclear outcome in the same way. An item is never re-sent with a different key.
import { createHash } from 'node:crypto';

export const ALLOWED_BASES = [
  'https://thenaijamirror.com/api/newsroom/v1',
  'https://staging.thenaijamirror.com/api/newsroom/v1',
  'http://127.0.0.1:8000/api/newsroom/v1',
  'http://localhost:8000/api/newsroom/v1',
];
export const ROLES = ['research', 'verify', 'publish'];
const TOKEN_ENV = { research: 'NM_TOKEN_RESEARCH', verify: 'NM_TOKEN_VERIFY', publish: 'NM_TOKEN_PUBLISH' };

export function baseUrl(env = process.env) {
  const base = (env.NM_API_BASE || ALLOWED_BASES[0]).replace(/\/+$/, '');
  if (!ALLOWED_BASES.includes(base)) throw new Error(`NM_API_BASE ${base} is not an allowed newsroom API address`);
  return base;
}

export function validPath(p) {
  return typeof p === 'string' && /^\/[a-z0-9\-_/?=&.:%]*$/i.test(p) && !p.includes('..') && !p.includes('//');
}

export function idempotencyKey(role, method, p, body) {
  return 'nm-' + createHash('sha256').update([role, method.toUpperCase(), p, body ?? ''].join('\n')).digest('hex').slice(0, 48);
}

export function tokenFor(role, env = process.env) {
  if (!ROLES.includes(role)) throw new Error(`role must be one of ${ROLES.join(', ')}`);
  const token = String(env[TOKEN_ENV[role]] || '').trim();
  if (!/^[A-Za-z0-9_\-.|]{20,200}$/.test(token)) throw new Error(`the ${role} token is missing or malformed (${TOKEN_ENV[role]})`);
  return token;
}

export function redact(text, ...secrets) {
  let out = String(text);
  for (const s of secrets) if (s) out = out.split(s).join('[REDACTED]');
  return out;
}

export async function call({ role, method, path, body = null, env = process.env, fetchImpl = fetch,
  sleep = (ms) => new Promise((r) => setTimeout(r, ms)), retries = 3, timeoutMs = 90000,
  inProgressTries = 6, inProgressWaitMs = 5000, rateLimitRetries = 3, maxRateLimitWaitSeconds = 120 }) {
  method = String(method).toUpperCase();
  if (!['GET', 'POST'].includes(method)) throw new Error('method must be GET or POST');
  if (!validPath(path)) throw new Error('invalid API path');
  if (method === 'GET' && body !== null) throw new Error('GET takes no body');
  if (method === 'POST') {
    if (body === null) body = '{}';
    JSON.parse(body); // must be valid JSON
  }
  const token = tokenFor(role, env);
  const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json', 'User-Agent': 'naija-mirror-newsroom-runner/2.0' };
  if (method === 'POST') {
    headers['Content-Type'] = 'application/json';
    headers['Idempotency-Key'] = idempotencyKey(role, method, path, body);
  }
  const url = baseUrl(env) + path;

  let last = null;
  let inProgress = 0; let limited = 0;
  for (let attempt = 0; attempt <= retries;) {
    try {
      const res = await fetchImpl(url, { method, headers, body: body ?? undefined, redirect: 'error', signal: AbortSignal.timeout(timeoutMs) });
      const text = await res.text();
      let parsed;
      try { parsed = JSON.parse(text); } catch { parsed = { raw: redact(text, token).slice(0, 2000) }; }
      const retryAfter = Number(res.headers?.get?.('retry-after')) || null;
      const result = { status: res.status, ok: res.status >= 200 && res.status < 300, body: parsed, retryAfter };
      const code = parsed?.error?.code;
      if (res.status === 409 && code === 'idempotency_in_progress' && ++inProgress < inProgressTries) {
        await sleep(inProgressWaitMs); continue;
      }
      if (res.status === 429 && code === 'rate_limited' && limited++ < rateLimitRetries) {
        await sleep((Math.min(retryAfter ?? 60, maxRateLimitWaitSeconds) + 1) * 1000); continue;
      }
      if (res.status < 500) return result;
      last = result;
    } catch (e) {
      last = { status: 0, ok: false, body: { error: { code: 'network', message: redact(e?.message || String(e), token) } }, retryAfter: null };
    }
    attempt++;
    if (attempt <= retries) await sleep(1000 * 2 ** (attempt - 1));
  }
  return last;
}
