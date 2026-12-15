#!/usr/bin/env node
// Paywall marks and one correction for the sources added on 2026-12-14 (review of PR 78, findings PR78-3 and PR78-5).
//
//   node tools/coverage/paywall_notes.mjs            update outlet-registry.json (safe to run again: nothing changes twice)
//   node newsroom-plugin/bin/nm-coverage.mjs write   then regenerate the reference pages
//
// Method: the marks come from the reviewer's knowledge of each site's subscription model on 2026-12-15, not from a
// page-by-page check. "subscription" means most articles need a subscription; "partial" means some do. A desk that
// finds an article free reads and cites it normally; a mark only tells desks to look for a free source first.
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const registryPath = join(root, 'newsroom-plugin', 'skills', 'source-intelligence', 'references', 'outlet-registry.json');
const evidencePath = join(root, 'tools', 'coverage', 'world-sources-2026-12-14.json');

// Hosts, so that a renamed outlet still matches.
export const PAYWALL = {
  subscription: [
    'mediapart.fr', 'republik.ch', 'thesaturdaypaper.com.au', 'hs.fi', 'aftenposten.no', 'dn.se', 'nzz.ch', 'dennikn.sk',
    'ftm.nl', 'asia.nikkei.com', 'politiken.dk', 'nrc.nl', 'crikey.com.au', 'rp.pl', 'reporter.lu',
  ],
  partial: [
    'lemonde.fr', 'ledevoir.com', 'irishtimes.com', 'spiegel.de', 'sueddeutsche.de', 'corriere.it', 'postimees.ee', 'delfi.lt',
    'publico.pt', 'sme.sk', 'spectator.sme.sk', 'delo.si', 'heimildin.is', 'apache.be', 'dossier.at', 'nzherald.co.nz',
    'statnews.com', 'theafricareport.com', 'devex.com', 'politico.eu', 'technologyreview.com', 'thediplomat.com',
    'euobserver.com', 'nature.com', 'science.org', 'thelancet.com',
  ],
};

export const NOTE = {
  subscription: 'Subscription-first: most articles need a subscription, so a desk often cannot read them. Look for a free source with the same facts first, and cite only what you could read.',
  partial: 'Partly paywalled: some articles need a subscription. Cite only what you could read.',
};
const JOURNAL_NOTE = 'Many papers need a subscription; abstracts are free. Look for an open copy (PubMed Central, the authors\' preprint) and cite only what you could read.';
const JOURNALS = new Set(['nature.com', 'science.org', 'thelancet.com']);

const host = (url) => new URL(url).hostname.replace(/^www\./, '');

const LNC = {
  url: 'https://www.lnc.nc/',
  kind: 'online news outlet',
  reason: 'The print daily was placed in liquidation in March 2023; the title was relaunched as a free, online-only news site.',
};

function markOf(url) {
  const h = host(url);
  for (const [kind, hosts] of Object.entries(PAYWALL)) if (hosts.includes(h)) return kind;
  return null;
}

const METHOD = ' A "paywall" field (2026-12-15, tools/coverage/paywall_notes.mjs) marks sources added on 14 December 2026 whose articles mostly ("subscription") or sometimes ("partial") need a subscription; it comes from reviewer knowledge of each site, not a page-by-page check, and only tells desks to look for a free source first.';

export function apply(registry) {
  let changed = 0;
  if (!registry.method.includes(METHOD.trim())) {
    registry.method += METHOD;
    changed++;
  }
  const all = [...registry.places.flatMap((p) => p.outlets), ...(registry.subjects ?? []).flatMap((s) => s.sources)];
  for (const o of all) {
    if (o.added !== '2026-12-14') continue;
    const kind = markOf(o.url);
    if (kind && o.paywall !== kind) {
      o.paywall = kind;
      const note = JOURNALS.has(host(o.url)) ? JOURNAL_NOTE : NOTE[kind];
      if (!o.notes.includes(note)) o.notes = `${o.notes} ${note}`;
      changed++;
    }
    if (o.url === LNC.url && o.quality_kind !== LNC.kind) {
      o.quality_kind = LNC.kind;
      o.notes = o.notes.replace(/^Daily newspaper\. /, `${LNC.reason} `).replace('kind: national daily', `kind: ${LNC.kind}`);
      changed++;
    }
  }
  return changed;
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const registry = JSON.parse(readFileSync(registryPath, 'utf8'));
  const changed = apply(registry);
  writeFileSync(registryPath, `${JSON.stringify(registry, null, 1)}\n`);
  // The evidence file keeps the corrected row for Les Nouvelles Calédoniennes, so a fresh merge gives the same entry.
  const evidence = readFileSync(evidencePath, 'utf8');
  const fixed = evidence.replace(
    '["place:new-caledonia", "Les Nouvelles Calédoniennes", "https://www.lnc.nc/", "French", "no", "private", 2, "national daily", "a", "Daily newspaper."]',
    `["place:new-caledonia", "Les Nouvelles Calédoniennes", "https://www.lnc.nc/", "French", "no", "private", 2, "${LNC.kind}", "a", "${LNC.reason}"]`,
  );
  if (fixed !== evidence) writeFileSync(evidencePath, fixed);
  console.log(`changed ${changed} entries${fixed !== evidence ? '; evidence row for Les Nouvelles Calédoniennes corrected' : ''}`);
}
