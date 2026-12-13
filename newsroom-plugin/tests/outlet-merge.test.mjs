// The outlets merged on 13 December 2026 from the world-coverage list (tools/coverage/merge_outlets.py): no duplicates
// of the registry's own outlets, the registry's format, and a status that matches the home-page check.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadRegistry } from '../bin/nm-coverage.mjs';
import { names } from '../../tools/coverage/check_homepages.mjs';

const repo = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const registry = loadRegistry();
const MARK = 'Added on 13 December 2026';
const host = (url) => new URL(url).hostname.toLowerCase().replace(/^www\./, '');
const SECOND = new Set(['co', 'com', 'org', 'net', 'gov', 'ac', 'edu', 'news', 'info', 'gouv', 'go', 'or', 'ne', 'nic', 'web', 'gob', 'mil']);
const domain = (h) => { const p = h.split('.'); return p.length >= 3 && p.at(-1).length === 2 && SECOND.has(p.at(-2)) ? p.slice(-3).join('.') : p.slice(-2).join('.'); };
const norm = (name) => name.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\(.*?\)/g, ' ').trim().replace(/^the\s+/, '').replace(/[^a-z0-9]+/g, '');
const all = registry.places.flatMap((p) => p.outlets.map((o) => ({ place: p.slug, ...o })));
const added = all.filter((o) => o.notes.includes(MARK));

test('the merge added outlets to the registry without duplicating any', () => {
  assert.equal(added.length, 127, '132 merged, 5 removed by the outlet review of 13 December 2026');
  const others = all.filter((o) => !o.notes.includes(MARK));
  for (const o of added) {
    assert.ok(!all.some((x) => x !== o && host(x.url) === host(o.url)), `${o.name}: its website is listed once`);
    const samePlace = others.filter((x) => x.place === o.place);
    assert.ok(!samePlace.some((x) => domain(host(x.url)) === domain(host(o.url))), `${o.name}: no other outlet of ${o.place} on the same domain`);
    assert.ok(!samePlace.some((x) => norm(x.name) === norm(o.name)), `${o.name}: not already listed for ${o.place} by name`);
  }
});

test('a page confirms an outlet only by its title or site name, never by its address', () => {
  assert.equal(names('Searchlight', '', ''), false, 'no title and no site name');
  assert.equal(names('Al-Masdar Online', 'Home', ''), false);
  assert.equal(names('Al-Masdar Online', '', 'Al-Masdar Online'), true);
  assert.equal(names('The Namibian', 'The Namibian - Namibia\'s leading newspaper', ''), true);
  assert.equal(names('Daily Monitor', 'Monitor: Uganda news', ''), true, 'distinctive words are enough');
});

test('merged outlets use the registry format and an honest status', () => {
  const checks = JSON.parse(fs.readFileSync(path.join(repo, 'tools', 'coverage', 'homepage-check-2026-12-13.json'), 'utf8'));
  const byFinal = new Map(Object.values(checks).filter((r) => r.final).map((r) => [r.final, r]));
  for (const o of added) {
    assert.match(o.url, /^https:\/\//, `${o.name}: https`);
    assert.ok(['yes', 'partial', 'no'].includes(o.english), `${o.name}: English availability`);
    assert.ok(['private', 'state', 'public broadcaster', 'exile', 'foreign-run', 'unknown'].includes(o.ownership), `${o.name}: ownership`);
    assert.ok(o.language.length > 0 && o.checked.length > 0, `${o.name}: language and check`);
    if (o.status === 'confirmed') {
      const r = byFinal.get(o.url);
      assert.ok(r && r.confirmed && r.status >= 200 && r.status < 300, `${o.name}: confirmed only when its home page answered and named it`);
      // Recomputed here from what the page itself showed (title and site name, never the address).
      assert.ok(names(o.name, r.title ?? '', r.site ?? ''), `${o.name}: "${r.title}" / "${r.site}" names the outlet`);
      assert.match(o.checked, /names the outlet/);
    } else if (o.status === 'hold') {
      assert.equal(o.quality, 'hold', `${o.name}: on hold by the outlet review`);
    } else {
      assert.equal(o.status, 'unconfirmed');
      assert.match(o.checked, /before use/, `${o.name}: an unconfirmed outlet says to check it first`);
    }
  }
  // Addresses that now land on another website were left out (a lapsed domain became a gambling site).
  for (const url of ['https://eritreahub.org', 'https://www.politico.cd', 'https://en.sun.mv']) {
    assert.ok(!all.some((o) => o.url.startsWith(url)), `${url} is not in the registry`);
  }
});
