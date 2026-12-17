// Igbo desk (owner's request of 2026-12-12): the Igbo beat registry, its generated page, the discovery editor's block and
// the runner keeping a package's `also_in`. Reads files only: no Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadBeat, renderIgboBeat, pages, REFERENCES } from '../bin/nm-coverage.mjs';
import { serverShape } from '../bin/nm-run.mjs';
import { checkUrl } from '../hooks/guard-rules.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const beat = loadBeat();
const igboConfig = fs.readFileSync(path.join(repo, 'config', 'igbo.php'), 'utf8');
const serverSlugs = ['igbo', ...[...igboConfig.matchAll(/^ {8}'([a-z-]+)' => \[$/gm)].map((m) => m[1])];

test('the beat covers every topic of the owner\'s Google Alerts', () => {
  const alerts = beat.watch_topics.filter((t) => t.alert).map((t) => t.searches.join(' | ')).join('\n');
  for (const topic of ['Nnamdi Kanu Court of Appeal', 'Nnamdi Kanu Supreme Court', 'Igbo-Ukwu', 'Lejja iron smelting', 'Nri Kingdom', 'Ohanaeze Ndigbo', 'Igbo festival']) {
    assert.ok(alerts.includes(topic), `alert topic ${topic}`);
  }
  assert.ok(beat.watch_topics.some((t) => t.subsection === 'south-east'), 'general South-East news');
  assert.equal(beat.daily, true);
  assert.equal(beat.freshness_hours, 72);
});

test('the beat uses only sections the server accepts', () => {
  assert.deepEqual(serverSlugs, ['igbo', 'igbo-politics', 'igbo-courts', 'igbo-heritage', 'igbo-culture', 'south-east', 'igbo-diaspora']);
  assert.deepEqual(['igbo', ...Object.keys(beat.subsections)], serverSlugs);
  for (const t of beat.watch_topics) assert.ok(serverSlugs.includes(t.subsection), `${t.topic}: ${t.subsection}`);
  const api = fs.readFileSync(path.join(repo, 'config', 'newsroom_api.php'), 'utf8');
  assert.match(api, /'allowed' => \[[^\]]*'igbo'/, 'the server lets the desk file in igbo');
});

test('the Kanu court topic follows the server\'s movement guard and the preferred outlets are https', () => {
  const kanu = beat.watch_topics.find((t) => t.topic.startsWith('Nnamdi Kanu'));
  assert.equal(kanu.subsection, 'igbo-courts');
  assert.equal(kanu.movement_watch, true);
  assert.match(kanu.note, /movements_open/);
  for (const name of ['Premium Times', 'The Whistler', 'Daily Post', 'Leadership', 'Vanguard', 'The Sun', 'Daily News Nigeria']) {
    const outlet = beat.outlets.find((o) => o.name === name);
    assert.ok(outlet, name);
    assert.equal(new URL(outlet.url).protocol, 'https:', name);
  }
});

test('the generated page is current and the discovery editor reads it daily', () => {
  assert.equal(fs.readFileSync(path.join(REFERENCES, 'igbo-beat.md'), 'utf8'), pages(JSON.parse(fs.readFileSync(path.join(REFERENCES, 'outlet-registry.json'), 'utf8')))['igbo-beat.md']);
  assert.match(renderIgboBeat(beat), /every day/);
  const editor = fs.readFileSync(path.join(plugin, 'agents', 'discovery-editor.md'), 'utf8');
  assert.match(editor, /<!-- igbo-desk: begin[\s\S]*igbo-beat\.md[\s\S]*72 hours[\s\S]*<!-- igbo-desk: end -->/);
});

test('owner requests of 2026-12-13: Google News for discovery, Igbo cultural activities, Eastern Nigeria local outlets', () => {
  const gn = beat.google_news;
  assert.ok(gn, 'google_news block');
  assert.match(gn.feed, /^https:\/\/news\.google\.com\/rss\/search\?q=\{query\}/);
  assert.match(gn.note, /never cite a news\.google\.com address/);
  assert.match(gn.note, /outlet's own article page/);
  for (const q of ['Igbo', 'Anambra', 'Enugu', 'Imo State', 'Abia State', 'Ebonyi', 'Igbo culture']) assert.ok(gn.queries.includes(q), q);
  const page = renderIgboBeat(beat);
  assert.match(page, /## Google News \(discovery only\)/);
  assert.ok(page.includes('https://news.google.com/rss/search?q=Imo+State+when:3d&hl=en-NG&gl=NG&ceid=NG:en'), 'feed address with the query filled in');
  assert.match(page, /The owner added on 2026-12-13: "go to google news too/);
  const culture = beat.watch_topics.find((t) => t.topic === 'Igbo cultural activities');
  assert.equal(culture.subsection, 'igbo-culture');
  for (const s of ['Ofala festival', 'New Yam festival', 'Igbo Day', 'Ahiajoku lecture']) assert.ok(culture.searches.includes(s), s);
  for (const name of ['Imo Trumpeta', 'The Trumpet', 'Anambra People', 'Anambra State Government', 'Enugu State Government', 'Imo State Government']) {
    const o = beat.outlets.find((x) => x.name === name);
    assert.ok(o, name);
    assert.equal(new URL(o.url).protocol, 'https:', name);
  }
  assert.equal(beat.outlets.find((o) => o.name === 'Daily News Nigeria').url, 'https://dailynewsngr.com.ng');
  assert.equal(new Set(beat.outlets.map((o) => o.url)).size, beat.outlets.length, 'no duplicate outlets');
  const editor = fs.readFileSync(path.join(plugin, 'agents', 'discovery-editor.md'), 'utf8');
  assert.match(editor, /Google News search feeds[\s\S]*never cite news\.google\.com/);
  assert.match(editor, /Igbo cultural activities/);
});

test('the runner keeps a package\'s also_in for the server', () => {
  const shaped = serverShape({ headline: 'h', section: 'politics', also_in: ['igbo-politics'], stray: 1 });
  assert.deepEqual(shaped.also_in, ['igbo-politics']);
  assert.equal(shaped.stray, undefined);
});

test('owner request of 2026-12-17: every Google Alert of his digest is a daily feed, with the Arusi junk filtered out', () => {
  const gn = beat.google_news;
  const alerts = gn.alerts.map((a) => a.alert);
  for (const a of ['Arusi', 'Igbo festival', 'Igbo event', 'Ohanaeze Ndigbo', 'Igbo pre-colonial', '"Nnamdi Kanu" AND "Sokoto Correctional" OR "Sokoto Prison"', '"Nnamdi Kanu" AND "Court of Appeal" OR "Supreme Court"', 'Igbo-Ukwu']) {
    assert.ok(alerts.includes(a), `alert ${a}`);
  }
  for (const a of gn.alerts) {
    assert.ok(serverSlugs.includes(a.subsection), `${a.alert}: ${a.subsection}`);
    assert.ok(!/\bAND\b/.test(a.query), `${a.alert}: Google News search has no AND operator`);
    // The Kanu alerts fall under the server's movement guard, like the watch topics.
    assert.equal(Boolean(a.movement_watch), /Nnamdi Kanu/.test(a.alert), `${a.alert}: movement watch`);
  }
  const arusi = gn.alerts.find((a) => a.alert === 'Arusi');
  assert.match(arusi.query, /^Arusi Igbo OR shrine OR deity /, 'Arusi results must mention Igbo, a shrine or a deity');
  assert.match(arusi.query, /-Аруся/, 'drops the Russian YouTube channel');
  assert.match(arusi.note, /keep a result only when it is about Igbo arusi/i);
  assert.match(gn.alerts_note, /older than 48 hours/);
  assert.match(gn.alerts_note, /email is never read/);
  // The guard hook must let the desk fetch every alert feed.
  const feed = (q) => gn.feed.replace('{query}', encodeURIComponent(q).replace(/%20/g, '+'));
  for (const a of gn.alerts) assert.equal(checkUrl(feed(a.query)), null, `${a.alert}: the guard allows its feed`);
  const page = renderIgboBeat(beat);
  assert.match(page, /### The owner's Google Alerts \(fetch every day\)/);
  assert.ok(page.includes('https://news.google.com/rss/search?q=%22Nnamdi+Kanu%22+%22Sokoto+Correctional%22+OR+%22Sokoto+Prison%22+when:3d&hl=en-NG&gl=NG&ceid=NG:en'));
  assert.ok(page.includes('-%D0%90%D1%80%D1%83%D1%81%D1%8F'), 'Cyrillic exclusion is URL-encoded');
  const sokoto = beat.watch_topics.find((t) => /Sokoto/.test(t.topic));
  assert.equal(sokoto.movement_watch, true);
  assert.match(sokoto.note, /movements_open/);
  for (const topic of ['Igbo events', 'Igbo pre-colonial history', 'Arusi (Igbo deities and shrines)']) {
    assert.equal(beat.watch_topics.find((t) => t.topic === topic)?.alert, true, topic);
  }
  assert.match(beat.watch_topics.find((t) => t.topic === 'Igbo pre-colonial history').note, /opinion/);
});

test('renderIgboBeat leaves out the alerts table when the registry has no alerts', () => {
  const { alerts, ...rest } = beat.google_news;
  assert.ok(alerts.length);
  assert.doesNotMatch(renderIgboBeat({ ...beat, google_news: rest }), /owner's Google Alerts \(fetch/);
});
