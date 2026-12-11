#!/usr/bin/env node
// nm-selfcheck.mjs — local pre-check of a newsroom package (gates G1 shape, G2, G3, G4, G5 text, G7).
// The server's checks are final; this only saves effort. Usage: node nm-selfcheck.mjs <pkg.json> [--now=YYYY-MM-DD]
// Output: JSON { ok, local_hash, failures: [{gate, message}] }. Exit 0 when ok, 1 when not, 2 on bad input.
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';

export const SECTIONS = ['politics', 'business', 'technology', 'africa', 'world', 'education', 'science', 'health', 'culture', 'entertainment', 'sports', 'opinion', 'accountability'];
export const KINDS = ['news', 'analysis', 'opinion', 'explainer'];
const NEUTRALITY_SECTIONS = ['politics', 'accountability', 'opinion'];

export function words(text) {
  return String(text ?? '').toLowerCase().normalize('NFKC').replace(/[‘’]/g, "'").match(/[\p{L}\p{N}]+(?:'[\p{L}]+)?/gu) ?? [];
}

export function sharedRun(a, b, n = 12) {
  const wa = words(a);
  const wb = words(b);
  if (wa.length < n || wb.length < n) return null;
  const grams = new Set();
  for (let i = 0; i + n <= wb.length; i++) grams.add(wb.slice(i, i + n).join(' '));
  for (let i = 0; i + n <= wa.length; i++) {
    const g = wa.slice(i, i + n).join(' ');
    if (grams.has(g)) return g;
  }
  return null;
}

export function registrableDomain(url) {
  let host;
  try { host = new URL(url).hostname.toLowerCase(); } catch { return null; }
  host = host.replace(/^www\./, '');
  const parts = host.split('.');
  const twoLevel = /^(com|gov|org|edu|net|co|ac|sch|mil|ng)\.[a-z]{2}$/;
  const lastTwo = parts.slice(-2).join('.');
  return parts.length > 2 && twoLevel.test(lastTwo) ? parts.slice(-3).join('.') : lastTwo;
}

// Numbers (incl. 66.46, 1,200, 30%) and four-digit years that appear in the body must appear in some excerpt.
export function figures(text) {
  const out = new Set();
  for (const m of String(text ?? '').matchAll(/(?<![\d.])\d[\d,]*(?:\.\d+)?/gu)) {
    const v = m[0].replace(/,/g, '');
    if (v.length >= 2 || Number(v) >= 10) out.add(v);
  }
  return out;
}

export function check(pkg, now = new Date()) {
  const fail = [];
  const f = (gate, message) => fail.push({ gate, message });
  const s = (v) => (typeof v === 'string' ? v.trim() : '');

  // G7 metadata
  const headline = s(pkg.headline);
  if (headline.length < 30 || headline.length > 110) f('G7', `headline must be 30-110 characters (is ${headline.length})`);
  if (/\?$|!$|\.\.\.$|…$/.test(headline) || headline === headline.toUpperCase()) f('G7', 'headline must be a plain complete sentence (no ?, !, ..., all caps)');
  const summary = s(pkg.summary);
  if (summary.length < 70 || summary.length > 200) f('G7', `summary must be 70-200 characters (is ${summary.length})`);
  if (!SECTIONS.includes(pkg.section)) f('G7', `unknown section "${pkg.section}"`);
  if (!KINDS.includes(pkg.kind)) f('G7', `unknown kind "${pkg.kind}"`);
  if (pkg.slug !== undefined && !/^[a-z0-9]+(?:-[a-z0-9]+){2,}$/.test(pkg.slug ?? '') ) f('G7', 'slug must be 3+ lowercase words joined by hyphens');
  if ((pkg.slug ?? '').length > 60) f('G7', 'slug must be at most 60 characters');
  if (pkg.kind === 'opinion' && !/^Editorial:/.test(headline)) f('G7', 'opinion headlines start with "Editorial:"');

  // G2 dates
  const ev = /^\d{4}-\d{2}-\d{2}$/.test(pkg.event_date ?? '') ? new Date(pkg.event_date + 'T23:59:59Z') : null;
  if (!ev || Number.isNaN(ev.getTime())) f('G2', 'event_date must be YYYY-MM-DD');
  else {
    if (ev.getTime() - 86400000 > now.getTime()) f('G2', 'event_date is in the future');
    if (pkg.kind === 'news' && now.getTime() - ev.getTime() > 72 * 3600 * 1000) f('G2', 'news older than 72 hours: use analysis/explainer or drop it');
  }

  // G1 shape (reachability is checked by the verifier and the server)
  const sources = Array.isArray(pkg.sources) ? pkg.sources : [];
  const ids = new Map(sources.map((x) => [x?.id, x]));
  if (sources.length < 2) f('G1', 'at least 2 sources are required');
  const domains = new Set();
  for (const src of sources) {
    let u;
    try { u = new URL(src?.url); } catch { f('G1', `source ${src?.id}: invalid URL`); continue; }
    if (u.protocol !== 'https:') f('G1', `source ${src.id}: https only`);
    if (/^\d+\.\d+\.\d+\.\d+$|^\[|localhost/i.test(u.hostname)) f('G1', `source ${src.id}: IP or local addresses are not sources`);
    domains.add(registrableDomain(src.url));
    if (!s(src.outlet)) f('G1', `source ${src.id}: outlet name missing`);
    const ex = words(src.excerpt);
    if (ex.length === 0) f('G4', `source ${src.id}: excerpt missing`);
    if (ex.length > 25) f('G4', `source ${src.id}: excerpt over 25 words`);
  }
  if (sources.length >= 2 && domains.size < 2) f('G1', 'sources must come from at least 2 different organisations/domains');

  // G3 / G4 claims
  const claims = Array.isArray(pkg.claims) ? pkg.claims : [];
  if (claims.length === 0) f('G4', 'claim map is empty');
  for (const c of claims) {
    const sids = Array.isArray(c?.source_ids) ? c.source_ids : [];
    if (sids.length === 0) f('G4', `claim ${c?.id}: no source ids`);
    for (const id of sids) if (!ids.has(id)) f('G4', `claim ${c?.id}: unknown source id ${id}`);
    if (c?.consequential) {
      const d = new Set(sids.filter((id) => ids.has(id)).map((id) => registrableDomain(ids.get(id).url)));
      if (d.size < 2) f('G3', `consequential claim ${c.id} needs 2 sources from different domains`);
    }
  }
  const body = s(pkg.body).replace(/^Sources:.*$/gim, '').replace(/\]\([^)]*\)/g, ']');
  const excerptFigures = new Set();
  for (const src of sources) for (const v of figures(src?.excerpt)) excerptFigures.add(v);
  for (const v of figures(body)) if (!excerptFigures.has(v)) f('G4', `figure or date "${v}" in the body is not in any excerpt`);

  // G5 copying and quotes
  for (const src of sources) {
    const run = sharedRun(body, src?.excerpt ?? '');
    if (run) f('G5', `body repeats 12+ words of source ${src.id}: "${run}"`);
  }
  const quotes = Array.isArray(pkg.quotes) ? pkg.quotes : [];
  const perSource = new Map();
  for (const q of quotes) {
    if (words(q?.text).length >= 15) f('G5', 'quotes must be under 15 words');
    perSource.set(q?.source_id, (perSource.get(q?.source_id) ?? 0) + 1);
  }
  for (const [sid, n] of perSource) if (n > 1) f('G5', `more than one quote from source ${sid}`);
  if (!/This report was prepared with AI assistance/.test(s(pkg.body))) f('G6', 'AI disclosure line missing from the body');
  if (!/^Sources:/im.test(s(pkg.body))) f('G6', 'Sources line missing from the body');

  if (NEUTRALITY_SECTIONS.includes(pkg.section) || pkg.kind === 'opinion') {
    const n = pkg.neutrality;
    if (!n || n.each_side_given_response === undefined || n.loaded_words_checked !== true) f('G6', 'neutrality checklist required for politics, accountability and opinion');
  }

  const canonical = JSON.stringify([headline, summary, s(pkg.body), pkg.section, pkg.kind, pkg.event_date, sources, claims]);
  const local_hash = createHash('sha256').update(canonical).digest('hex');
  return { ok: fail.length === 0, local_hash, failures: fail };
}

if (process.argv[1] && /nm-selfcheck\.mjs$/.test(process.argv[1])) {
  const file = process.argv[2];
  const nowArg = process.argv.find((a) => a.startsWith('--now='));
  try {
    const pkg = JSON.parse(readFileSync(file, 'utf8'));
    const res = check(pkg, nowArg ? new Date(nowArg.slice(6) + 'T12:00:00Z') : new Date());
    process.stdout.write(JSON.stringify(res, null, 2) + '\n');
    process.exit(res.ok ? 0 : 1);
  } catch (e) {
    process.stdout.write(JSON.stringify({ ok: false, failures: [{ gate: 'input', message: e.message }] }) + '\n');
    process.exit(2);
  }
}
