// Opens each candidate outlet's home page once (GET, 20 s, following redirects) and records the answer, the final
// address and the page's title and site name. "confirmed" when the page answered (2xx) and its title or og:site_name
// (never its address) contains the outlet's name, or every distinctive word of it.
// Usage: node check_homepages.mjs <candidates.json> <out.json>
import fs from 'node:fs';
import { pathToFileURL } from 'node:url';

const fold = (s) => s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
const STOP = new Set(['the', 'of', 'and', 'news', 'daily', 'de', 'la', 'le', 'el', 'du', 'des', 'online', 'times', 'post', 'tv', 'radio']);
const words = (name) => fold(name.replace(/\(.*?\)/g, ' ')).split(/[^a-z0-9]+/).filter((w) => w.length > 1 && !STOP.has(w));
const decode = (s) => s.replace(/&amp;/g, '&').replace(/&#0?39;|&apos;|&#x27;/g, "'").replace(/&quot;/g, '"').replace(/&#8211;|&ndash;/g, '-').replace(/\s+/g, ' ').trim();
// Whether the page's title or site name names the outlet: its whole name, or every distinctive word of it.
export function names(name, title, site) {
  const shown = fold(`${title} ${site}`).trim();
  if (shown === '') return false;
  const w = words(name);
  return shown.includes(fold(name)) || (w.length > 0 && w.every((x) => shown.includes(x)));
}
const results = {};
let cands = [];
let i = 0;
async function worker() {
  while (i < cands.length) {
    const c = cands[i++];
    const ctl = new AbortController(); const t = setTimeout(() => ctl.abort(), 20000);
    try {
      const r = await fetch(c.url, { signal: ctl.signal, redirect: 'follow', headers: { 'User-Agent': 'Mozilla/5.0 (newsroom source check)', Accept: 'text/html' } });
      const html = r.ok ? (await r.text()).slice(0, 400000) : '';
      if (!r.ok) { try { await r.body?.cancel(); } catch {} }
      const title = decode((/<title[^>]*>([\s\S]*?)<\/title>/i.exec(html) || [])[1] || '');
      const site = decode((/<meta[^>]+property=["']og:site_name["'][^>]+content=["']([^"']*)["']/i.exec(html) || /<meta[^>]+content=["']([^"']*)["'][^>]+property=["']og:site_name["']/i.exec(html) || [])[1] || '');
      // Only what the page itself says counts: its title and og:site_name, never the address (an address can contain
      // the name without the page being the outlet's). No title and no site name: not confirmed.
      results[c.url] = { status: r.status, final: r.url, title: title.slice(0, 160), site: site.slice(0, 120), confirmed: r.ok && names(c.name, title, site) };
    } catch (e) {
      results[c.url] = { status: 0, error: String(e.cause?.code || e.name || e.message).slice(0, 60) };
    }
    clearTimeout(t);
  }
}
if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  cands = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  await Promise.all(Array.from({ length: 12 }, worker));
  fs.writeFileSync(process.argv[3], JSON.stringify(results, null, 1) + '\n');
  const v = Object.values(results);
  console.log(v.length, 'checked;', v.filter((r) => r.confirmed).length, 'confirmed;', v.filter((r) => r.status === 403).length, 'refused (403);', v.filter((r) => r.status === 0).length, 'no answer');
}
