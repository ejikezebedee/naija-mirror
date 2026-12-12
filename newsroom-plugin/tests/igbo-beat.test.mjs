// Igbo desk (owner's request of 2026-12-12): the Igbo beat registry, its generated page, the discovery editor's block and
// the runner keeping a package's `also_in`. Reads files only: no Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadBeat, renderIgboBeat, pages, REFERENCES } from '../bin/nm-coverage.mjs';
import { serverShape } from '../bin/nm-run.mjs';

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

test('the runner keeps a package\'s also_in for the server', () => {
  const shaped = serverShape({ headline: 'h', section: 'politics', also_in: ['igbo-politics'], stray: 1 });
  assert.deepEqual(shaped.also_in, ['igbo-politics']);
  assert.equal(shaped.stray, undefined);
});
