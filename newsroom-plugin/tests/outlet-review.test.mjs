// The outlet-quality review of 13 December 2026 (tools/coverage/outlet-review-2026-12-13.json, applied by
// tools/coverage/apply_review.py): rejected outlets are gone, held outlets are never a source, caution outlets carry
// their kind and note and stay usable.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadRegistry, heldHosts, pages } from '../bin/nm-coverage.mjs';
import { heldSources } from '../bin/nm-run.mjs';

const repo = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const review = JSON.parse(fs.readFileSync(path.join(repo, 'tools', 'coverage', 'outlet-review-2026-12-13.json'), 'utf8'));
const registry = loadRegistry();
const host = (url) => new URL(url).hostname.toLowerCase().replace(/^www\./, '');
const all = registry.places.flatMap((p) => p.outlets.map((o) => ({ place: p.name, ...o })));
const byHost = new Map(all.map((o) => [host(o.url), o]));
const verdicts = (v) => review.outlets.filter((o) => o.verdict === v);

test('the review covers the 132 merged outlets: 73 approve, 40 caution, 14 hold, 5 reject', () => {
  assert.equal(review.outlets.length, 132);
  assert.deepEqual(['approve', 'approve_with_caution', 'hold', 'reject'].map((v) => verdicts(v).length), [73, 40, 14, 5]);
  // The worldwide-coverage list of 2026-12-14 added places, outlets and subjects (worldwide-coverage.test.mjs) and no hold.
  assert.equal(registry.counts.hold, 14);
});

test('rejected outlets are removed from the registry', () => {
  for (const h of ['agenda.ge', 'newsday.co.tt', 'abpinfos.com', 'al-masdaronline.net', 'searchlight.vc']) {
    assert.ok(!byHost.has(h), `${h} is not in the registry`);
    assert.ok(verdicts('reject').some((o) => host(o.url) === h), `${h} was rejected by the review`);
  }
  assert.ok(!byHost.has('almasdaronline.com'), 'the possible real Al-Masdar address is not added unreviewed');
});

test('every other reviewed outlet records its verdict; held outlets have status hold and nothing else does', () => {
  const quality = { approve: 'approved', approve_with_caution: 'caution', hold: 'hold' };
  for (const r of review.outlets.filter((o) => o.verdict !== 'reject')) {
    const o = byHost.get(host(r.url));
    assert.ok(o, `${r.name} is in the registry`);
    assert.equal(o.quality, quality[r.verdict], `${r.name}: quality`);
    assert.equal(o.quality_kind, r.kind, `${r.name}: kind recorded`);
    assert.equal(o.quality_reviewed, '2026-12-13');
    if (r.verdict === 'hold' || r.verdict === 'approve_with_caution') assert.equal(o.quality_note, r.reasons, `${r.name}: note recorded`);
    assert.equal(o.status === 'hold', r.verdict === 'hold', `${r.name}: on hold exactly when the review says hold`);
  }
  assert.equal(all.filter((o) => o.status === 'hold').length, 14);
  assert.deepEqual(heldHosts(registry).map((h) => h.host).sort(), verdicts('hold').map((o) => host(o.url)).sort());
});

test('the outlet pages mark held outlets as never a source and caution outlets with their note', () => {
  const africa = pages(registry)['outlets-africa.md'];
  const humangle = africa.split('\n').find((l) => l.startsWith('| HumAngle |'));
  assert.match(humangle, /\*\*hold: never a source\*\*/);
  const ghanaweb = africa.split('\n').find((l) => l.startsWith('| GhanaWeb |') && l.includes('Review 2026-12-13'));
  assert.match(ghanaweb, /\*\*caution\*\*/);
  assert.match(ghanaweb, /aggregator/);
  assert.match(africa, /An outlet \*\*on hold\*\* is never a source/);
  assert.match(africa, /A caution outlet is not a reason to drop a story that otherwise qualifies/);
});

test('heldSources finds a held outlet by website, subdomain or name, and never a caution or ordinary outlet', () => {
  const pkg = (sources) => ({ sources });
  assert.deepEqual(heldSources(pkg([{ url: 'https://humanglemedia.com/some-report/', outlet: 'x' }])), ['HumAngle (Nigeria)']);
  assert.deepEqual(heldSources(pkg([{ url: 'https://www.frontiermyanmar.net/en/story', outlet: 'x' }])), ['Frontier Myanmar (Myanmar (Burma))']);
  assert.deepEqual(heldSources(pkg([{ url: 'https://news.taiwannews.com.tw/a', outlet: 'x' }])), ['Taiwan News (Taiwan)']);
  assert.deepEqual(heldSources(pkg([{ url: 'https://example.org/a', outlet: 'Ma\u2019an News Agency' }])), ["Ma'an News Agency (Palestine)"], 'punctuation and accents do not hide a held name');
  assert.deepEqual(heldSources(pkg([{ url: 'https://example.org/a', outlet: "Ma'an News Agency" }])), ["Ma'an News Agency (Palestine)"]);
  const caution = all.filter((o) => o.quality === 'caution' && o.quality_reviewed === '2026-12-13');
  assert.equal(caution.length, 40);
  for (const o of caution) assert.deepEqual(heldSources(pkg([{ url: o.url, outlet: o.name }])), [], `${o.name}: caution is not hold`);
  assert.deepEqual(heldSources(pkg([{ url: 'https://www.premiumtimesng.com/news/x', outlet: 'Premium Times' }])), []);
  assert.deepEqual(heldSources(pkg([{ url: 'https://philenews.com/x', outlet: 'Phileleftheros' }])), [], 'the parent site of a held subdomain is not held');
  assert.deepEqual(heldSources({}), []);
});
