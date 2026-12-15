// Global coverage (owner's request of 2026-12-11): the outlet registry, the daily rotation, the generated reference
// pages and the runner keeping a package's `countries`. Reads files only: no Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadRegistry, rotation, slotFor, pages, regionPlaces, sourceLists, REFERENCES, REGIONS, SLOTS, DAILY } from '../bin/nm-coverage.mjs';
import { serverShape } from '../bin/nm-run.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const registry = loadRegistry();
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');

// The website's own settings (this plugin lives in the website's repository): what the server accepts.
const repo = path.join(plugin, '..');
const php = (file) => read(repo, 'config', file);
const serverCountries = new Set([...php('coverage.php').matchAll(/^\s*'([a-z-]+)' => \['name'/gm)].map((m) => m[1]));
const phpList = (source, key) => {
  const m = new RegExp(`'${key}' => (?:[^\\[]*\\?: )?\\[([^\\]]*)\\]`).exec(source);
  assert.ok(m, `config list ${key} found`);
  return [...m[1].matchAll(/'([^']+)'/g)].map((x) => x[1]);
};
const api = php('newsroom_api.php');
const refusedHosts = [...phpList(api, 'blocklist'), ...phpList(api, 'copy_hosts'), ...phpList(php('autonomist_movements.php'), 'movement_domains')];
const hostMatches = (host, domain) => host === domain || host.endsWith(`.${domain}`);

test('the registry has every listed place, real-looking addresses and an honest status', () => {
  const slugs = registry.places.map((p) => p.slug);
  assert.equal(new Set(slugs).size, slugs.length, 'each place once');
  assert.equal(regionPlaces(registry, 'africa').length + DAILY.length, 55, '54 African countries and Western Sahara');
  assert.equal(regionPlaces(registry, 'asia').length, 52, 'the owner\'s 53 Asian entries, Egypt counted under Africa');
  assert.equal(regionPlaces(registry, 'americas').length, 58);
  assert.equal(regionPlaces(registry, 'europe').length, 44, 'worldwide coverage (2026-12-14): Europe, Russia under Asia');
  assert.equal(regionPlaces(registry, 'oceania').length, 21, 'Australia, New Zealand and 19 Pacific places');
  const international = /(^|\.)(bbc\.(com|co\.uk)|reuters\.com|apnews\.com|afp\.com|aljazeera\.(com|net)|cnn\.com|france24\.com|rfi\.fr|dw\.com|voanews\.com|jeuneafrique\.com|africanews\.com)$/i;
  let outlets = 0; let unconfirmed = 0; let hold = 0;
  for (const list of sourceLists(registry)) {
    const isPlace = registry.places.some((p) => p.outlets === list.sources);
    for (const o of list.sources) {
      if (isPlace) outlets += 1;
      if (o.status === 'unconfirmed') unconfirmed += 1;
      if (o.status === 'hold') hold += 1;
      const url = new URL(o.url);
      assert.match(url.protocol, /^https?:$/, `${o.name}: web address`);
      if (url.protocol === 'http:') assert.match(o.notes, /never cited/, `${o.name}: an http-only outlet is marked as not citable`);
      if (isPlace) assert.doesNotMatch(url.hostname, international, `${o.name}: international media is not a local outlet`);
      assert.ok(['confirmed', 'unconfirmed', 'hold'].includes(o.status), `${o.name}: status`);
      assert.equal(o.status === 'hold', o.quality === 'hold', `${o.name}: an outlet is on hold exactly when its review says hold`);
      assert.ok(['yes', 'partial', 'no'].includes(o.english), `${o.name}: English availability`);
      assert.ok(o.checked.length > 0, `${o.name}: how it was checked`);
    }
  }
  const subjectSources = registry.subjects.reduce((n, s) => n + s.sources.length, 0);
  assert.deepEqual(registry.counts, { places: registry.places.length, outlets, unconfirmed, hold, subjects: registry.subjects.length, subject_sources: subjectSources });
});

test('every countries slug the plugin offers is one the server accepts', () => {
  assert.equal(serverCountries.size, 230, '165 places and, since 2026-12-14, 44 European and 21 Pacific ones');
  for (const place of registry.places) {
    if (REGIONS.map(([key]) => key).includes(place.region)) assert.equal(place.countries_slug, place.slug, `${place.slug}: a listed place is its own value`);
    if (place.countries_slug !== null) assert.ok(serverCountries.has(place.countries_slug), `${place.slug}: ${place.countries_slug} is accepted by the server`);
  }
  for (const s of serverCountries) assert.ok(registry.places.some((p) => p.countries_slug === s), `${s} is offered`);
  // What the reporter reads: the slug shown in each heading of the outlet pages.
  for (const file of ['outlets-africa.md', 'outlets-asia.md', 'outlets-americas.md', 'outlets-europe.md', 'outlets-oceania.md']) {
    for (const m of read(REFERENCES, file).matchAll(/^### .*\(`([a-z-]+)`\)$/gm)) assert.ok(serverCountries.has(m[1]), `${file}: ${m[1]} is accepted by the server`);
    for (const m of read(REFERENCES, file).matchAll(/tag `([a-z-]+)` instead/g)) assert.ok(serverCountries.has(m[1]), `${file}: ${m[1]} is accepted by the server`);
  }
});

test('no registry outlet is on a website the server refuses as a source', () => {
  assert.ok(refusedHosts.includes('blogspot.com') && refusedHosts.includes('archive.org') && refusedHosts.includes('spsrasd.info'));
  for (const list of sourceLists(registry)) {
    for (const o of list.sources) {
      const host = new URL(o.url).hostname.toLowerCase().replace(/^www\./, '');
      for (const refused of refusedHosts) assert.ok(!hostMatches(host, refused), `${o.name} (${o.url}) is on ${refused}, which the server refuses`);
    }
  }
});

test('outlets run from abroad are not labelled private, and the state outlets the review found are labelled state', () => {
  const abroad = /based in (Spain|Paris|France|the Netherlands|Amsterdam|London|the UK|the United Kingdom|the US|the United States|Costa Rica|Washington)|datelines read Amsterdam|hosted on a South African domain|run from South Africa|\bin exile\b|\bdiaspora\b|outside the country/i;
  for (const place of registry.places) {
    for (const o of place.outlets) {
      if (abroad.test(o.notes)) assert.notEqual(o.ownership, 'private', `${o.name}: its note says it is run from abroad`);
    }
  }
  const owner = (name) => registry.places.flatMap((p) => p.outlets).find((o) => o.name === name)?.ownership;
  for (const name of ['Sidwaya', 'New Vision', 'Eswatini Observer', 'Le Soleil', 'Kuensel', 'Oman Observer', 'Jornal Notícias']) assert.equal(owner(name), 'state', name);
  for (const name of ['Swaziland News', 'Diario Rombe', 'Sudan Tribune']) assert.equal(owner(name), 'exile', name);
});

test('the rotation looks at every place and movement group once in days 1 to 28, and Nigeria every day', () => {
  const slots = rotation(registry);
  assert.equal(slots.length, SLOTS);
  for (const [lane] of REGIONS) {
    const seen = slots.flatMap((s) => s[lane]);
    assert.deepEqual([...seen].sort(), regionPlaces(registry, lane).map((p) => p.slug).sort(), `${lane}: each place exactly once`);
    // The Pacific has 21 places for 28 days, so a day may have none.
    const least = lane === 'oceania' ? 0 : 1;
    for (const s of slots) assert.ok(s[lane].length >= least && s[lane].length <= 3, `${lane}: day ${s.day} has ${least} to 3 places`);
  }
  assert.deepEqual(slots.flatMap((s) => s.movements).sort(), registry.movements.map((g) => g.slug).sort());
  assert.ok(!slots.some((s) => s.africa.includes('nigeria')), 'Nigeria is daily, not rotated');
  assert.equal(registry.movements.length, 46);
  assert.equal(registry.movements.reduce((n, g) => n + g.movements.length, 0), 116);
});

test('the slot depends only on the date', () => {
  assert.deepEqual(slotFor('2026-12-11', registry), slotFor('2027-03-11', registry));
  assert.equal(slotFor('2026-12-11', registry).day, 11);
  assert.deepEqual(slotFor('2026-12-30', registry), { day: 30, catchUp: true });
  assert.throws(() => slotFor('11/12/2026', registry));
  assert.throws(() => slotFor('2026-12-32', registry));
});

test('the generated reference pages are up to date with the registry', () => {
  for (const [file, text] of Object.entries(pages(registry))) {
    assert.equal(read(REFERENCES, file), text, `${file} is out of date: run node bin/nm-coverage.mjs write`);
  }
  assert.match(read(REFERENCES, 'coverage-rotation.md'), /\| 11 \| .*Comoros/);
  assert.match(read(REFERENCES, 'movements-watch.md'), /research aid, not a set of facts/);
});

test('the runner keeps a package\'s countries and movement mark, so they reach the site and the verifier', () => {
  const shaped = serverShape({ headline: 'h', countries: ['ghana'], movement: true, extra: 1 });
  assert.deepEqual(shaped.countries, ['ghana']);
  assert.equal(shaped.movement, true);
  assert.equal(shaped.extra, undefined);
});

test('the agents and skills point to the coverage references and the movement guardrails', () => {
  assert.match(read(plugin, 'agents', 'discovery-editor.md'), /coverage-rotation\.md/);
  assert.match(read(plugin, 'agents', 'reporter.md'), /autonomist-movements\.md/);
  assert.match(read(plugin, 'skills', 'source-intelligence', 'SKILL.md'), /references\/outlets-africa\.md/);
  assert.match(read(plugin, 'skills', 'editorial-style', 'SKILL.md'), /references\/autonomist-movements\.md/);
  const guard = read(plugin, 'skills', 'editorial-style', 'references', 'autonomist-movements.md');
  for (const rule of [/attribut/i, /independent source/i, /government/i, /violence/i, /recruit/i, /fundrais/i, /link/i, /flag, emblem/i, /"movement": true/, /movements_open/]) assert.match(guard, rule);
  assert.match(read(plugin, 'agents', 'verifier.md'), /six points.*cover-photo/s);
  // Changed on purpose (owner decisions of 2026-12-12): the general desk leaves movement stories to the movements desk,
  // which runs on the owner's switch (sections.movements_desk).
  assert.match(read(plugin, 'agents', 'discovery-editor.md'), /movements_desk/);
  const pkg = read(plugin, 'skills', 'newsroom-package', 'SKILL.md');
  assert.match(pkg, /"countries"/);
  assert.match(pkg, /`movement`/);
  assert.match(pkg, /autonomist-movements/);
  assert.match(pkg, /asia, americas/);
});
