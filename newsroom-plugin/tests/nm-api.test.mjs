// Tests for the newsroom API client (NR-4.1, NR-4.2, NR-SEC-2). Uses a stub fetch: SIMULATION, not the real server.
import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { call, baseUrl, idempotencyKey, validPath, redact } from '../bin/nm-api.mjs';

const TOKEN = 'nmt_research_' + 'a'.repeat(40);
const dir = mkdtempSync(join(tmpdir(), 'nm-tokens-'));
writeFileSync(join(dir, 'research.token'), TOKEN + '\n');
writeFileSync(join(dir, 'publish.token'), 'nmt_publish_' + 'b'.repeat(40));
const env = { NM_TOKEN_DIR: dir, NM_API_BASE: 'http://127.0.0.1:8000/api/newsroom/v1' };
const noSleep = async () => {};

function stub(responses) {
  const calls = [];
  const fetchImpl = async (url, opts) => {
    calls.push({ url, opts });
    const r = responses.shift();
    if (r instanceof Error) throw r;
    return { status: r.status, text: async () => JSON.stringify(r.body ?? {}) };
  };
  return { calls, fetchImpl };
}

test('only allowed API addresses are used', () => {
  assert.equal(baseUrl({}), 'https://thenaijamirror.com/api/newsroom/v1');
  assert.throws(() => baseUrl({ NM_API_BASE: 'https://evil.example/api/newsroom/v1' }));
  assert.throws(() => baseUrl({ NM_API_BASE: 'http://thenaijamirror.com/api/newsroom/v1' }));
});

test('paths are validated', () => {
  assert.ok(validPath('/packages/12/publish'));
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

test('POST sends bearer token, JSON and the same Idempotency-Key on every retry', async () => {
  const { calls, fetchImpl } = stub([new Error('ECONNRESET'), { status: 503 }, { status: 201, body: { id: 7 } }]);
  const r = await call({ role: 'research', method: 'POST', path: '/packages', body: '{"headline":"x"}', env, fetchImpl, sleep: noSleep });
  assert.equal(r.status, 201);
  assert.equal(r.ok, true);
  assert.equal(calls.length, 3);
  const keys = new Set(calls.map((c) => c.opts.headers['Idempotency-Key']));
  assert.equal(keys.size, 1);
  assert.equal(calls[0].opts.headers.Authorization, `Bearer ${TOKEN}`);
  assert.equal(calls[0].opts.redirect, 'error');
});

test('a gate refusal (4xx) is not retried', async () => {
  const { calls, fetchImpl } = stub([{ status: 422, body: { gates: { G3: 'fail' } } }]);
  const r = await call({ role: 'research', method: 'POST', path: '/packages', body: '{}', env, fetchImpl, sleep: noSleep });
  assert.equal(r.status, 422);
  assert.equal(calls.length, 1);
});

test('the token never appears in output, even in error messages', async () => {
  const { fetchImpl } = stub([new Error(`failed with ${TOKEN}`), new Error(`failed with ${TOKEN}`), new Error('x'), new Error(`again ${TOKEN}`)]);
  const r = await call({ role: 'research', method: 'GET', path: '/status', env, fetchImpl, sleep: noSleep });
  assert.equal(r.ok, false);
  assert.ok(!JSON.stringify(r).includes(TOKEN));
  assert.equal(redact(`a ${TOKEN} b`, TOKEN), 'a [REDACTED] b');
});

test('bad use is refused before any network call', async () => {
  const { calls, fetchImpl } = stub([]);
  await assert.rejects(call({ role: 'admin', method: 'GET', path: '/status', env, fetchImpl }));
  await assert.rejects(call({ role: 'research', method: 'DELETE', path: '/stories/1', env, fetchImpl }));
  await assert.rejects(call({ role: 'research', method: 'POST', path: '/packages', body: 'not json', env, fetchImpl }));
  assert.equal(calls.length, 0);
});
