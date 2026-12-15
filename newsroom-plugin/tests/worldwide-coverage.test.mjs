// Worldwide coverage (2026-12-14): European and Pacific places, sources by subject with tiers, and three more beat
// desks (oceania, science, accountability), all switched off. Reads files only: no Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadRegistry, sourceLists, heldHosts, pages, REFERENCES } from '../bin/nm-coverage.mjs';
import { BEATS as RUN_BEATS } from '../bin/nm-run.mjs';
import { BEATS as SERVER_BEATS } from '../runner/linux/newsroom-run.mjs';
import { DEFAULT_SCHEDULE, validateSchedule } from '../runner/linux/scheduler.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const json = (...p) => JSON.parse(read(...p));
const registry = loadRegistry();
const host = (url) => new URL(url).hostname.toLowerCase().replace(/^www\./, '');
const NEW_BEATS = ['oceania', 'science', 'accountability'];
const SUBJECTS = ['science-technology', 'investigations-accountability', 'public-records-courts', 'economics-business', 'indigenous-communities', 'regional-newsrooms', 'nigerian-diaspora'];

const added = sourceLists(registry).flatMap((list) => list.sources.filter((o) => o.added === '2026-12-14').map((o) => ({ list: list.name, ...o })));
const homepage = json(repo, 'tools', 'coverage', 'homepage-check-2026-12-14.json');
const manual = json(repo, 'tools', 'coverage', 'manual-check-2026-12-14.json');
const review = json(repo, 'tools', 'coverage', 'outlet-review-2026-12-14.json');
const notAdded = json(repo, 'tools', 'coverage', 'not-added-2026-12-14.json');

test('every source added on 2026-12-14 has a tier, a language and a recorded check', () => {
  assert.equal(added.length, 295);
  assert.equal(review.outlets.length, added.length, 'the review lists every added source');
  const confirmedBy = (url) => homepage[url]?.confirmed === true || manual.some((m) => m.url === url && m.confirmed === true);
  for (const o of added) {
    assert.ok([1, 2, 3].includes(o.tier), `${o.name}: tier 1, 2 or 3`);
    assert.ok(o.language.trim().length > 0, `${o.name}: language`);
    assert.ok(['yes', 'partial', 'no'].includes(o.english), `${o.name}: English availability`);
    assert.equal(o.status, 'confirmed', `${o.name}: only checked addresses were added`);
    assert.ok(o.checked.includes('2026-12-14'), `${o.name}: how and when it was checked`);
    assert.ok(confirmedBy(o.url), `${o.name}: the home-page check or the recorded manual check confirms ${o.url}`);
    assert.equal(o.quality_reviewed, '2026-12-14', `${o.name}: reviewed`);
    assert.ok(['approved', 'caution'].includes(o.quality), `${o.name}: approved or caution, never held`);
    if (o.quality === 'caution') assert.ok(o.quality_note && o.quality_kind, `${o.name}: a caution says why`);
    // Campaigning organisations, preprint servers and press-release services are leads only.
    if (o.tier === 3) assert.equal(o.quality, 'caution', `${o.name}: a Tier 3 source is marked caution`);
    assert.match(o.url, /^https:\/\//, `${o.name}: https`);
  }
});

test('a source that could not be checked, or that desks cannot open, was not added', () => {
  const hosts = new Set(sourceLists(registry).flatMap((l) => l.sources.map((o) => host(o.url))));
  assert.equal(notAdded.length, 14);
  for (const n of notAdded) {
    assert.ok(!hosts.has(host(n.url)), `${n.name} (${n.url}) is not in the registry`);
    assert.ok(n.why.length > 0, `${n.name}: why it was left out`);
  }
  for (const h of ['news.sky.com', 'elpais.com', 'ekathimerini.com', 'newscientist.com', 'kpress.info', 'euractiv.com']) assert.ok(!hosts.has(h), h);
});

test('a source added on 2026-12-14 is listed once across places and subjects', () => {
  // Older lists share one outlet between neighbouring places on purpose (BES Reporter: Bonaire and Saba).
  const key = (o) => `${host(o.url)}${new URL(o.url).pathname.replace(/\/$/, '')}`;
  const everywhere = sourceLists(registry).flatMap((list) => list.sources.map((o) => key(o)));
  for (const o of added) assert.equal(everywhere.filter((k) => k === key(o)).length, 1, `${o.name} (${o.list}) is listed once`);
});

test('the subjects cover science, accountability, records, business, Indigenous communities, regions and the diaspora', () => {
  assert.deepEqual(registry.subjects.map((s) => s.slug), SUBJECTS);
  for (const s of registry.subjects) {
    assert.ok(s.name && s.about.length > 40, `${s.slug}: name and guidance`);
    assert.ok(s.sources.length >= 2, `${s.slug}: sources`);
  }
  const bySlug = Object.fromEntries(registry.subjects.map((s) => [s.slug, s]));
  assert.match(bySlug['science-technology'].about, /Preprints .* not peer reviewed/);
  assert.match(bySlug['investigations-accountability'].about, /Campaigning organisations .* claims to attribute/);
  for (const name of ['Nature', 'The Lancet', 'OCCRP', 'ICIJ', 'CourtListener', 'International Monetary Fund', 'ICT']) {
    assert.ok(registry.subjects.some((s) => s.sources.some((o) => o.name === name)), name);
  }
  // A place outlet marked for a subject names a real subject.
  const focus = registry.places.flatMap((p) => p.outlets.flatMap((o) => o.focus ?? []));
  assert.ok(focus.length >= 8);
  for (const f of focus) assert.ok(SUBJECTS.includes(f), f);
});

test('European and Pacific places: Russia stays under Asia, and a place without an outlet says where to look', () => {
  const region = (r) => registry.places.filter((p) => p.region === r);
  assert.equal(region('europe').length, 44);
  assert.equal(region('oceania').length, 21);
  assert.equal(registry.places.find((p) => p.slug === 'russia').region, 'asia');
  for (const p of [...region('europe'), ...region('oceania')]) {
    assert.equal(p.countries_slug, p.slug, `${p.slug}: its own countries value`);
    if (p.outlets.length === 0) assert.match(p.note ?? '', /RNZ Pacific and ABC Pacific/, `${p.slug}: where to look instead`);
  }
  assert.deepEqual(registry.places.filter((p) => ['europe', 'oceania'].includes(p.region) && p.outlets.length === 0).map((p) => p.slug).sort(),
    ['kiribati', 'micronesia', 'nauru', 'niue', 'tuvalu']);
  // The registry's region order: Africa, Asia, Americas, Europe, Oceania, then the movement territories.
  assert.deepEqual([...new Set(registry.places.map((p) => p.region))], ['africa', 'asia', 'americas', 'europe', 'oceania', 'movement-territories']);
});

test('the generated pages show Europe, the Pacific, tiers and the subject rules', () => {
  const all = pages(registry);
  for (const file of ['outlets-europe.md', 'outlets-oceania.md', 'sources-subjects.md']) assert.equal(read(REFERENCES, file), all[file], `${file} is up to date`);
  assert.match(all['coverage-rotation.md'], /\| Day \| Africa \| Asia \| Americas \| Europe \| Pacific \| Movement groups/);
  assert.doesNotMatch(all['coverage-rotation.md'], /are not `countries` values/, 'France, Portugal, Spain and the UK are places now');
  assert.match(all['outlets-europe.md'], /### Germany \(`germany`\)/);
  assert.match(all['outlets-europe.md'], /\| Outlet \| Address \| Language \| English \| Ownership \| Tier \| Status \| Notes \|/);
  assert.match(all['outlets-oceania.md'], /### Fiji \(`fiji`\)/);
  assert.match(all['outlets-africa.md'], /\| Premium Times \| [^|]+ \| [^|]+ \| [^|]+ \| [^|]+ \| – \|/, 'an older outlet has no tier');
  const subjects = all['sources-subjects.md'];
  assert.match(subjects, /never makes a claim true; not being covered never makes it false/);
  assert.match(subjects, /a preprint is not peer reviewed/);
  assert.match(subjects, /\| Nature \| https:\/\/www\.nature\.com\/ \| 1 \|/);
  assert.match(subjects, /National Indigenous Times \(Australia\)/, 'place outlets marked for a subject are listed with it');
  const skill = read(plugin, 'skills', 'source-intelligence', 'SKILL.md');
  for (const file of ['outlets-europe.md', 'outlets-oceania.md', 'sources-subjects.md']) assert.match(skill, new RegExp(`references/${file.replace('.', '\\.')}`));
});

test('a held source in a subject list is never cited either', () => {
  const fake = { places: [], subjects: [{ name: 'Test subject', sources: [{ name: 'Held wire', url: 'https://www.held.example/', status: 'hold' }, { name: 'Fine', url: 'https://fine.example/', status: 'confirmed' }] }] };
  assert.deepEqual(heldHosts(fake), [{ host: 'held.example', name: 'Held wire', place: 'Test subject' }]);
  assert.equal(heldHosts(registry).length, 14, 'the worldwide list added no held source');
});

test('the three new beat desks are known everywhere and switched off by default', () => {
  for (const beats of [RUN_BEATS, SERVER_BEATS]) for (const b of NEW_BEATS) assert.ok(beats.includes(b), b);
  assert.match(read(plugin, 'runner', 'beat-lock.ps1'), /\$NewsroomBeats = @\([^)]*"oceania", "science", "accountability"\)/);
  assert.match(read(repo, 'deploy', 'newsroom-runner', 'Dockerfile'), /beats\/oceania beats\/science beats\/accountability; do/);
  assert.match(read(repo, 'deploy', 'newsroom-runner', 'newsroom-runner-checks'), /\|oceania\|science\|accountability\) ;;/);
  assert.match(read(plugin, 'commands', 'research.md'), /`oceania`, `science`, `accountability`: this run is then a \*\*beat desk\*\*/);
  // Off in the server timetable and its example; the PC launcher's default beats are unchanged.
  for (const b of NEW_BEATS) assert.equal(DEFAULT_SCHEDULE.desks.find((d) => d.desk === b)?.enabled, false, `${b} is off`);
  const example = json(repo, 'deploy', 'newsroom-runner', 'schedule.example.json');
  for (const b of NEW_BEATS) assert.equal(example.desks.find((d) => d.desk === b)?.enabled, false, `${b} is off in the example`);
  assert.deepEqual(validateSchedule(example).errors, []);
  assert.equal(DEFAULT_SCHEDULE.max_starts_per_day, 7, 'the daily start cap is unchanged');
  assert.match(read(plugin, 'runner', 'newsroom-beats.ps1'), /\[string\[\]\]\$Beats = @\("africa", "asia", "americas", "europe-mideast"\)/);
  // The discovery editor tells each new beat what it covers, and the asia beat leaves Russia to europe-mideast.
  const block = read(plugin, 'agents', 'discovery-editor.md').split('<!-- beat-desks: begin')[1].split('<!-- beat-desks: end')[0];
  for (const b of NEW_BEATS) assert.match(block, new RegExp(`\\* \`${b}\`: `), b);
  assert.match(block, /`asia`: .*except those under its Western Asia heading, Iran and Russia/);
  assert.match(block, /`europe-mideast`: Europe \(the places in `outlets-europe\.md`/);
  assert.match(block, /`science`: .*Nigerian stories stay with `nigeria` and `igbo`/);
  assert.match(block, /`accountability`: .*Nigerian stories stay with `nigeria` and `igbo`/);
});

test('subscription-first sources carry a paywall mark and a note desks can see (review finding PR78-3)', () => {
  const byHost = new Map(added.map((o) => [host(o.url), o]));
  const subscription = ['mediapart.fr', 'republik.ch', 'thesaturdaypaper.com.au', 'hs.fi', 'aftenposten.no', 'dn.se', 'nzz.ch', 'dennikn.sk', 'ftm.nl', 'asia.nikkei.com'];
  for (const h of subscription) {
    const o = byHost.get(h);
    assert.ok(o, `${h} is a source added on 2026-12-14`);
    assert.equal(o.paywall, 'subscription', `${o.name}: subscription-first`);
    assert.match(o.notes, /Subscription-first: most articles need a subscription/, `${o.name}: the note says so`);
  }
  for (const o of added.filter((x) => x.paywall)) {
    assert.ok(['subscription', 'partial'].includes(o.paywall), `${o.name}: paywall is subscription or partial`);
    assert.match(o.notes, /need a subscription/, `${o.name}: the mark is explained in the notes the pages show`);
  }
  assert.ok(added.filter((o) => o.paywall === 'partial').length > 0);
  assert.ok(!added.some((o) => o.paywall && o.tier === 1 && !['nature.com', 'science.org', 'thelancet.com'].includes(host(o.url))), 'official records are free');
  assert.match(registry.method, /"paywall" field .* not a page-by-page check/);
  assert.match(read(plugin, 'skills', 'source-intelligence', 'references', 'outlets-europe.md'), /Mediapart .* Subscription-first/);
});

test('Les Nouvelles Calédoniennes is listed as the free online-only title it became in 2023 (review finding PR78-5)', () => {
  const lnc = added.find((o) => host(o.url) === 'lnc.nc');
  assert.equal(lnc.quality_kind, 'online news outlet');
  assert.match(lnc.notes, /liquidation in March 2023/);
  assert.match(lnc.notes, /free, online-only/);
  assert.doesNotMatch(lnc.notes, /Daily newspaper|national daily/);
  assert.equal(lnc.paywall, undefined);
});
