// Tests for the runner's API client (NR-4.1, NR-4.2, NR-SEC-2). Uses a stub fetch: SIMULATION, not the real server.
import test from 'node:test';
import assert from 'node:assert/strict';
import { call, baseUrl, idempotencyKey, validPath, redact, tokenFor } from '../bin/nm-api.mjs';

const TOKENS = { research: 'nmr_research_' + 'a'.repeat(40), verify: 'nmr_verify_' + 'v'.repeat(40), publish: 'nmr_publish_' + 'b'.repeat(40) };
const env = { NM_TOKEN_RESEARCH: TOKENS.research, NM_TOKEN_VERIFY: TOKENS.verify, NM_TOKEN_PUBLISH: TOKENS.publish, NM_API_BASE: 'http://127.0.0.1:8000/api/newsroom/v1' };
const noSleep = async () => {};

function stub(responses) {
  const calls = [];
  const fetchImpl = async (url, opts) => {
    calls.push({ url, opts });
    const r = responses.shift();
    if (r instanceof Error) throw r;
    return { status: r.status, headers: { get: (h) => (h === 'retry-after' ? r.retryAfter ?? null : null) }, text: async () => JSON.stringify(r.body ?? {}) };
  };
  return { calls, fetchImpl };
}

test('only allowed API addresses are used', () => {
  assert.equal(baseUrl({}), 'https://thenaijamirror.com/api/newsroom/v1');
  assert.throws(() => baseUrl({ NM_API_BASE: 'https://evil.example/api/newsroom/v1' }));
  assert.throws(() => baseUrl({ NM_API_BASE: 'http://thenaijamirror.com/api/newsroom/v1' }));
});

test('each role uses only its own token from the environment', () => {
  assert.equal(tokenFor('research', env), TOKENS.research);
  assert.equal(tokenFor('verify', env), TOKENS.verify);
  assert.equal(tokenFor('publish', env), TOKENS.publish);
  assert.throws(() => tokenFor('admin', env));
  assert.throws(() => tokenFor('publish', { NM_TOKEN_RESEARCH: TOKENS.research }), /missing/);
});

test('paths are validated', () => {
  assert.ok(validPath('/packages/12/publish'));
  assert.ok(validPath('/stories?since=2026-12-04&ai=1'));
  assert.ok(!validPath('/../admin'));
  assert.ok(!validPath('https://evil.example'));
  assert.ok(!validPath('//evil.example/x'));
});

test('the idempotency key is stable for the same request and differs otherwise', () => {
  const a = idempotencyKey('research', 'POST', '/packages', '{"x":1}');
  assert.equal(a, idempotencyKey('research', 'post', '/packages', '{"x":1}'));
  assert.notEqual(a, idempotencyKey('research', 'POST', '/packages', '{"x":2}'));
  assert.notEqual(a, idempotencyKey('publish', 'POST', '/packages', '{"x":1}'));
});

test('POST sends the role token, JSON and the same Idempotency-Key on every retry', async () => {
  const { calls, fetchImpl } = stub([new Error('ECONNRESET'), { status: 503 }, { status: 201, body: { package: { id: 7 } } }]);
  const r = await call({ role: 'research', method: 'POST', path: '/packages', body: '{"headline":"x"}', env, fetchImpl, sleep: noSleep });
  assert.equal(r.status, 201);
  assert.equal(calls.length, 3);
  assert.equal(new Set(calls.map((c) => c.opts.headers['Idempotency-Key'])).size, 1);
  assert.equal(calls[0].opts.headers.Authorization, `Bearer ${TOKENS.research}`);
  assert.equal(calls[0].opts.redirect, 'error');
});

test('a 4xx answer is returned at once with Retry-After, never retried', async () => {
  const { calls, fetchImpl } = stub([{ status: 429, retryAfter: '120', body: { error: { code: 'min_gap' } } }]);
  const r = await call({ role: 'publish', method: 'POST', path: '/packages/3/publish', env, fetchImpl, sleep: noSleep });
  assert.equal(r.status, 429);
  assert.equal(r.retryAfter, 120);
  assert.equal(calls.length, 1);
});

test('tokens never appear in output, even in error messages', async () => {
  const msg = `failed with ${TOKENS.research}`;
  const { fetchImpl } = stub([new Error(msg), new Error(msg), new Error(msg), new Error(msg)]);
  const r = await call({ role: 'research', method: 'GET', path: '/status', env, fetchImpl, sleep: noSleep });
  assert.equal(r.ok, false);
  assert.ok(!JSON.stringify(r).includes(TOKENS.research));
  assert.equal(redact(`a ${TOKENS.publish} b`, TOKENS.publish), 'a [REDACTED] b');
});

test('bad use is refused before any network call', async () => {
  const { calls, fetchImpl } = stub([]);
  await assert.rejects(call({ role: 'admin', method: 'GET', path: '/status', env, fetchImpl }));
  await assert.rejects(call({ role: 'research', method: 'DELETE', path: '/stories/1', env, fetchImpl }));
  await assert.rejects(call({ role: 'research', method: 'POST', path: '/packages', body: 'not json', env, fetchImpl }));
  assert.equal(calls.length, 0);
});

test('R2-29: "still running" (409 idempotency_in_progress) is retried with the same key, about 5 s apart, at most 6 tries', async () => {
  const inProgress = { status: 409, body: { error: { code: 'idempotency_in_progress' } } };
  const waits = [];
  const sleep = async (ms) => { waits.push(ms); };
  const a = stub([inProgress, inProgress, { status: 201, body: { package: { id: 7 } } }]);
  const r = await call({ role: 'research', method: 'POST', path: '/packages', body: '{"x":1}', env, fetchImpl: a.fetchImpl, sleep });
  assert.equal(r.status, 201);
  assert.equal(a.calls.length, 3);
  assert.equal(new Set(a.calls.map((c) => c.opts.headers['Idempotency-Key'])).size, 1);
  assert.deepEqual(waits, [5000, 5000]);
  const b = stub(Array.from({ length: 10 }, () => inProgress));
  const r2 = await call({ role: 'research', method: 'POST', path: '/packages', body: '{"x":1}', env, fetchImpl: b.fetchImpl, sleep: noSleep });
  assert.equal(r2.status, 409);
  assert.equal(b.calls.length, 6);
});

test('R2-29: an unknown outcome (409 idempotency_outcome_unknown) is returned at once and never re-sent', async () => {
  const { calls, fetchImpl } = stub([{ status: 409, body: { error: { code: 'idempotency_outcome_unknown' } } }, { status: 201 }]);
  const r = await call({ role: 'research', method: 'POST', path: '/packages', body: '{"x":1}', env, fetchImpl, sleep: noSleep });
  assert.equal(r.status, 409);
  assert.equal(r.body.error.code, 'idempotency_outcome_unknown');
  assert.equal(calls.length, 1);
});

test('R2-30: a per-token rate limit (429 rate_limited) is waited out per Retry-After and retried a few times', async () => {
  const waits = [];
  const { calls, fetchImpl } = stub([{ status: 429, retryAfter: '7', body: { error: { code: 'rate_limited' } } }, { status: 200, body: { ok: true } }]);
  const r = await call({ role: 'research', method: 'POST', path: '/packages/check', body: '{"x":1}', env, fetchImpl, sleep: async (ms) => { waits.push(ms); } });
  assert.equal(r.status, 200);
  assert.equal(calls.length, 2);
  assert.deepEqual(waits, [8000]);
  const limited = { status: 429, retryAfter: '1', body: { error: { code: 'rate_limited' } } };
  const b = stub([limited, limited, limited, limited, limited]);
  const r2 = await call({ role: 'research', method: 'GET', path: '/status', env, fetchImpl: b.fetchImpl, sleep: noSleep });
  assert.equal(r2.status, 429);
  assert.equal(b.calls.length, 4);
});
