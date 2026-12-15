// Adds the worldwide sources of tools/coverage/world-sources-2026-12-14.json to the newsroom's outlet registry
// (owner brief of 2026-12-14: worldwide coverage of verified, under-reported news). Run from the repository root:
//
//   node tools/coverage/add_world_sources.mjs candidates <scratch>/candidates.json
//   node tools/coverage/check_homepages.mjs <scratch>/candidates.json tools/coverage/homepage-check-2026-12-14.json
//   node tools/coverage/add_world_sources.mjs merge tools/coverage/homepage-check-2026-12-14.json
//   python -I tools/coverage/apply_review.py tools/coverage/outlet-review-2026-12-14.json
//   node newsroom-plugin/bin/nm-coverage.mjs write
//
// "candidates" leaves out a source whose website the registry already lists, or that the server refuses as a source.
// "merge" adds ONLY sources whose home page answered and whose title or site name names them (check_homepages.mjs),
// or that a recorded manual check confirmed (tools/coverage/manual-check-2026-12-14.json: a browser page title, a
// redirect the checker saw, or web search results showing that exact address is the outlet's; each entry says which). Everything else is left out and listed in tools/coverage/not-added-2026-12-14.json, so nothing unchecked
// enters the registry. It also writes tools/coverage/outlet-review-2026-12-14.json (the desk review of the added
// sources) for apply_review.py. Running it twice gives the same registry: a website already listed is skipped.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.join(here, '..', '..');
const REGISTRY = path.join(ROOT, 'newsroom-plugin', 'skills', 'source-intelligence', 'references', 'outlet-registry.json');
const SOURCE = path.join(here, 'world-sources-2026-12-14.json');
const MANUAL = path.join(here, 'manual-check-2026-12-14.json');
const DATE = '2026-12-14';

export const host = (url) => new URL(url).hostname.toLowerCase().replace(/^www\./, '');

export function refusedHosts(root = ROOT) {
  const hosts = new Set();
  for (const [file, keys] of [['newsroom_api.php', ['blocklist', 'copy_hosts']], ['autonomist_movements.php', ['movement_domains']]]) {
    const text = fs.readFileSync(path.join(root, 'config', file), 'utf8');
    for (const key of keys) {
      const m = new RegExp(`'${key}' => (?:[^\\[]*\\?: )?\\[([^\\]]*)\\]`).exec(text);
      for (const x of m ? m[1].matchAll(/'([^']+)'/g) : []) hosts.add(x[1]);
    }
  }
  return hosts;
}

// Every row of the source list as an object.
export function rows(source) {
  return source.outlets.map(([target, name, url, language, english, ownership, tier, kind, verdict, reason, focus]) => {
    const [type, slug] = target.split(':');
    return { type, slug, name, url, language, english, ownership, tier, kind, verdict, reason, focus: focus ? [focus] : [] };
  });
}

export function candidates(registry, source, refused) {
  const listed = new Set([...registry.places.flatMap((p) => p.outlets), ...(registry.subjects ?? []).flatMap((s) => s.sources)].map((o) => host(o.url)));
  const out = []; const skipped = [];
  for (const r of rows(source)) {
    const h = host(r.url);
    if (listed.has(h)) { skipped.push({ name: r.name, url: r.url, why: 'website already in the registry' }); continue; }
    if ([...refused].some((x) => h === x || h.endsWith(`.${x}`))) { skipped.push({ name: r.name, url: r.url, why: 'website the server refuses as a source' }); continue; }
    if (out.some((c) => host(c.url) === h)) { skipped.push({ name: r.name, url: r.url, why: 'listed twice in the source list' }); continue; }
    out.push(r);
  }
  return { out, skipped };
}

const shownOf = (c) => c.site || c.title || '';
function checkedText(c, m) {
  if (c?.confirmed) return `fetched homepage ${DATE} (HTTP ${c.status}); its title or site name, "${shownOf(c)}", names the outlet`;
  return `opened by hand ${m.checked_on}: ${m.evidence}`;
}

export function merge(registry, source, checks, manual = {}) {
  const { out } = candidates(registry, source, refusedHosts());
  const places = new Map(registry.places.map((p) => [p.slug, p]));
  registry.subjects ??= [];
  const subjects = new Map(registry.subjects.map((s) => [s.slug, s]));
  const added = []; const notAdded = [];
  for (const r of out) {
    const c = checks[r.url]; const m = manual[r.url];
    const moved = c?.final && host(c.final) !== host(r.url);
    if (!(c?.confirmed || m?.confirmed) || (moved && !m?.confirmed)) {
      const auto = c?.status ? `home page check: HTTP ${c.status}${c.title ? `, title "${c.title}"` : ''}${moved ? `, moved to ${c.final}` : ''}` : `home page check: ${c?.error ?? 'not checked'}`;
      notAdded.push({ name: r.name, url: r.url, target: `${r.type}:${r.slug}`, why: m ? `${auto}; ${m.evidence}` : `${auto}; not confirmed by hand` });
      continue;
    }
    const outlet = {
      name: r.name, url: r.url, language: r.language, english: r.english, ownership: r.ownership, tier: r.tier,
      notes: `${r.reason} Added on 14 December 2026 (worldwide coverage; kind: ${r.kind}).`,
      status: 'confirmed', checked: checkedText(c, m), added: DATE,
      ...(r.focus.length ? { focus: r.focus } : {}),
    };
    if (r.type === 'place') {
      if (!places.has(r.slug)) {
        const def = source.places[r.slug];
        if (!def) throw new Error(`no place ${r.slug}`);
        const place = { slug: r.slug, name: def.name, region: def.region, group: def.group, outlets: [], countries_slug: r.slug };
        registry.places.push(place); places.set(r.slug, place);
      }
      places.get(r.slug).outlets.push(outlet);
    } else {
      if (!subjects.has(r.slug)) {
        const def = source.subjects[r.slug];
        if (!def) throw new Error(`no subject ${r.slug}`);
        const subject = { slug: r.slug, name: def.name, about: def.about, sources: [] };
        registry.subjects.push(subject); subjects.set(r.slug, subject);
      }
      subjects.get(r.slug).sources.push(outlet);
    }
    added.push(r);
  }
  // Places of the new regions that have no confirmed outlet still get their entry (and a country page on the site,
  // which stays out of search engines until it has reporting): the note says where to look instead.
  for (const [slug, def] of Object.entries(source.places)) {
    if (places.has(slug)) continue;
    const place = { slug, name: def.name, region: def.region, group: def.group,
      note: source.empty_place_notes?.[slug] ?? 'No local news website was confirmed on 14 December 2026. Use RNZ Pacific and ABC Pacific (listed under New Zealand and Australia), the regional newsrooms list and the government\'s own statements.',
      outlets: [], countries_slug: slug };
    registry.places.push(place); places.set(slug, place);
  }
  for (const [slug, note] of Object.entries(source.empty_place_notes ?? {})) {
    const p = places.get(slug);
    if (p && p.outlets.length === 0) p.note = note;
  }
  // Keep each region's places together, in the source list's order for the new regions (the generated pages group
  // consecutive places by sub-region).
  const order = Object.keys(source.places);
  const regionRank = { africa: 0, asia: 1, americas: 2, europe: 3, oceania: 4, 'movement-territories': 5 };
  const first = new Map(registry.places.map((p, i) => [p.slug, i]));
  registry.places.sort((a, b) => (regionRank[a.region] - regionRank[b.region])
    || ((order.includes(a.slug) && order.includes(b.slug)) ? order.indexOf(a.slug) - order.indexOf(b.slug) : first.get(a.slug) - first.get(b.slug)));
  // Subjects in the source list's order.
  const subjectOrder = Object.keys(source.subjects);
  registry.subjects.sort((a, b) => subjectOrder.indexOf(a.slug) - subjectOrder.indexOf(b.slug));
  if (!registry.method.includes('Added on 14 December 2026')) {
    registry.method += ' Sources whose notes say "Added on 14 December 2026" (field "added") come from tools/coverage/world-sources-2026-12-14.json: new places in Europe, Australia, New Zealand and the Pacific islands, more outlets for Russia and North America, and the subject lists under "subjects" (sources not tied to one place). Each has a "tier" (1 primary or official record, 2 established news organisation or peer-reviewed publisher, 3 lead only) and was added only after a check on 14 December 2026 confirmed its address: its home page named it or, when the site refused automated requests or had moved, a recorded manual check did (tools/coverage/manual-check-2026-12-14.json); the "checked" field says which.';
  }
  const review = {
    reviewed: DATE,
    method: 'single-pass desk review by the coding session (Claude Opus 5.5): reviewer knowledge of each outlet plus the address check of 2026-12-14 (home page, or the recorded manual check); no adversarial second pass. Caution marks state-owned, state-funded, campaigning, aggregating, preprint and censorship-bound sources.',
    outlets: added.map((r) => ({ name: r.name, place: r.type === 'place' ? source.places[r.slug]?.name ?? places.get(r.slug).name : source.subjects[r.slug].name, url: r.url,
      verdict: r.verdict === 'c' ? 'approve_with_caution' : 'approve', kind: r.kind, reachable: 'yes', reasons: r.reason })),
  };
  return { registry, review, notAdded };
}

function main([command, file]) {
  const registry = JSON.parse(fs.readFileSync(REGISTRY, 'utf8'));
  const source = JSON.parse(fs.readFileSync(SOURCE, 'utf8'));
  if (command === 'candidates') {
    const { out, skipped } = candidates(registry, source, refusedHosts());
    fs.writeFileSync(file, JSON.stringify(out.map((r) => ({ name: r.name, url: r.url })), null, 1) + '\n');
    console.log(out.length, 'to check;', skipped.length, 'skipped', skipped);
    return 0;
  }
  if (command === 'merge') {
    const checks = JSON.parse(fs.readFileSync(file, 'utf8'));
    const manual = fs.existsSync(MANUAL) ? Object.fromEntries(JSON.parse(fs.readFileSync(MANUAL, 'utf8')).map((m) => [m.url, m])) : {};
    const { registry: next, review, notAdded } = merge(registry, source, checks, manual);
    const outlets = next.places.flatMap((p) => p.outlets);
    const sources = next.subjects.flatMap((s) => s.sources);
    next.counts = { places: next.places.length, outlets: outlets.length, unconfirmed: outlets.filter((o) => o.status === 'unconfirmed').length,
      hold: outlets.filter((o) => o.status === 'hold').length, subjects: next.subjects.length, subject_sources: sources.length };
    fs.writeFileSync(REGISTRY, JSON.stringify(next, null, 1));
    // A second run adds nothing: keep the review and the list of left-out sources from the run that added them.
    if (review.outlets.length > 0) {
      fs.writeFileSync(path.join(here, `outlet-review-${DATE}.json`), JSON.stringify(review, null, 1) + '\n');
      fs.writeFileSync(path.join(here, `not-added-${DATE}.json`), JSON.stringify(notAdded, null, 1) + '\n');
    }
    console.log(review.outlets.length, 'added;', notAdded.length, 'not added;', next.counts);
    return 0;
  }
  console.error('usage: node add_world_sources.mjs candidates <out.json> | merge <homepage-check.json>');
  return 2;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) process.exitCode = main(process.argv.slice(2));
