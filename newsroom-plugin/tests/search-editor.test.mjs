// The search editor (owner, 2026-12-17): the fixed checks before the search-edit stage and the review after it
// (bin/nm-search.mjs), their runner steps (nm-run.mjs) and the stage's wiring. No Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import {
  sharedRuns, longestRun, attributionHeadline, packageFindings, reviewPackage, searchFlags, searchReview, searchReportLines,
  readerBody, figuresOf, unquoted, headlineCredits, watchedIn, WATCH, LOADED_TERMS, countWords, withoutClosingLines,
} from '../bin/nm-search.mjs';
import { dirs, report } from '../bin/nm-run.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DATE = '2026-12-17';
const EX1 = 'The Kano State House of Assembly on Tuesday passed the N5bn health budget after a debate that lasted three hours';
const EX2 = 'Governor Abba Yusuf is expected to sign the bill into law next week, the Speaker said';

function pkg(over = {}) {
  return {
    headline: 'Kano assembly passes N5bn health budget after three-hour debate',
    summary: 'Lawmakers in Kano approved the N5bn health budget, which now goes to Governor Abba Yusuf for his signature.',
    body: `${'Lawmakers in Kano approved a N5bn health spending plan on 16 December 2026. '.repeat(1)}The vote came after members argued for three hours, the assembly said.\n\n`
      + `${'The plan now goes to Governor Abba Yusuf for his signature, according to the Speaker. '.repeat(1)}`
      + `${'Health workers in the state have pressed for more funding of clinics and hospitals across the state. '.repeat(14)}\n\n`
      + 'Sources: [Punch](https://punchng.com/kano-budget), [Daily Trust](https://dailytrust.com/kano-health)',
    section: 'health', kind: 'news', event_date: '2026-12-16', slug: 'kano-assembly-passes-health-budget',
    sources: [
      { id: 's1', url: 'https://punchng.com/kano-budget', outlet: 'Punch', title: 'Kano passes budget', published_at: '2026-12-16', excerpt: EX1 },
      { id: 's2', url: 'https://dailytrust.com/kano-health', outlet: 'Daily Trust', title: 'Kano health', published_at: '2026-12-16', excerpt: EX2 },
    ],
    claims: [
      { id: 'k1', text: 'The Kano assembly passed a N5bn health budget.', consequential: true, source_ids: ['s1', 's2'] },
      { id: 'k2', text: 'The governor is expected to sign it.', consequential: false, source_ids: ['s2'] },
    ],
    quotes: [],
    ...over,
  };
}

test('sharedRuns finds every run of 9+ words shared with an excerpt, longest first, as the server reads words', () => {
  const runs = sharedRuns({ body: `The Kano State House of Assembly on Tuesday passed the N5bn health budget, officials said. Also: ${EX2}.` },
    [{ id: 's1', text: EX1 }, { id: 's2', text: EX2 }]);
  assert.equal(runs.length, 2);
  assert.equal(runs[0].source_id, 's2');
  assert.equal(runs[0].words, 16);
  assert.equal(runs[1].source_id, 's1');
  assert.equal(runs[1].run, 'the kano state house of assembly on tuesday passed the n5bn health budget');
  // Punctuation and case do not hide a run; 8 shared words are within the margin.
  assert.equal(sharedRuns({ body: 'THE KANO, STATE HOUSE of Assembly — on Tuesday!' }, [{ id: 's1', text: EX1 }]).length, 0);
  assert.equal(sharedRuns({ body: 'the kano state house of assembly on tuesday passed' }, [{ id: 's1', text: EX1 }])[0].words, 9);
});

test('sharedRuns leaves out a quotation introduced by a speech word, but not one without it (server G5)', () => {
  const ex = [{ id: 's1', text: 'we will not accept any budget that ignores the clinics in rural areas of the state' }];
  assert.equal(sharedRuns({ body: 'The Speaker said: "we will not accept any budget that ignores the clinics in rural areas of the state".' }, ex).length, 0);
  assert.equal(sharedRuns({ body: 'Then "we will not accept any budget that ignores the clinics in rural areas of the state".' }, ex).length, 1);
  assert.deepEqual(unquoted('He said "a b c" today.'), ['He said ', ' today.']);
});

test('the body is read without its closing Sources line and Markdown link addresses', () => {
  const body = 'Kano [lawmakers](https://punchng.com/x) met.\n\nSources: [Punch](https://punchng.com/x), [BBC](https://www.bbc.com/y)';
  assert.equal(readerBody(body).trim(), 'Kano lawmakers met.');
  assert.equal(longestRun({ body: readerBody(body) }, [{ id: 's1', text: 'Sources Punch BBC' }]), 0);
});

test('attributionHeadline flags newspaper credits, not speakers or a credit the server requires', () => {
  const p = (headline, over = {}) => attributionHeadline(pkg({ headline, ...over }));
  assert.equal(p('Punch reports Kano assembly passed N5bn health budget'), 'reports');
  assert.equal(p('Kano passes N5bn budget, according to Daily Trust'), 'according to');
  assert.equal(p('Kano assembly reportedly passes N5bn budget'), 'reportedly');
  assert.equal(p('Police say 12 killed in Zaria market attack'), null);
  assert.equal(p('Kano assembly passes N5bn health budget after debate'), null);
  // Igbo sections / movement stories: the headline must credit the attributed name (G1 waiver, G3).
  const credited = { claims: [{ id: 'k1', text: 'Imo Trumpeta reported ...', consequential: true, source_ids: ['s1'], attributed_to: 'Imo Trumpeta' }] };
  assert.equal(p('Imo Trumpeta reports gunmen attacked Orlu market', credited), null);
  // Real headlines of 2026-12-15..17: trailing plural credits and "per", not an adjective "reported".
  assert.equal(p('Taiwan and Japan sign economic framework in Tokyo, Focus Taiwan and Taipei Times report'), ', Focus Taiwan and Taipei Times report');
  assert.match(p('Ahmet Türk says the refusal disappointed Kurds, per Turkish Minute'), /per Turkish Minute/);
  assert.equal(p("Mantashe says no talks held on ambassador Meyer's reported US minerals offer"), null);
  assert.equal(p('London court grants Timipre Sylva conditional bail, Premium Times reports'), 'reports');
  // A required credit that opens the headline: kept, but the news goes first.
  const first = packageFindings(pkg({ headline: 'Imo Trumpeta reports gunmen attacked Orlu market on Tuesday', ...credited })).map((f) => f.type);
  assert.ok(first.includes('credit_first_headline') && !first.includes('attribution_headline'));
  assert.ok(!packageFindings(pkg({ headline: 'Gunmen attacked Orlu market in Imo, Imo Trumpeta reports', ...credited })).some((f) => f.type === 'credit_first_headline'));
});

test('packageFindings lists what Google would object to and nothing for a clean story', () => {
  const clean = pkg();
  const types = (p) => packageFindings(p).map((f) => f.type);
  assert.ok(!types(clean).includes('copied_words'));
  assert.ok(!types(clean).includes('attribution_headline'));
  const bad = pkg({
    headline: 'SHOCKING: Punch reports Kano budget Kano budget Kano budget passed yesterday!',
    summary: 'SHOCKING: Punch reports Kano budget Kano budget Kano budget passed yesterday! More follows here.',
    body: `${EX1} on the floor.\n\nSources: [Punch](https://punchng.com/kano-budget)`,
  });
  const found = types(bad);
  for (const t of ['copied_words', 'attribution_headline', 'thin', 'all_caps', 'clickbait', 'keyword_repeat', 'summary_repeats_headline', 'relative_time']) {
    assert.ok(found.includes(t), `${t} found in ${found.join(', ')}`);
  }
  assert.ok(types(pkg({ headline: 'Short' })).includes('headline_length'));
  // Acronyms the sources write in capitals are not "all caps".
  assert.ok(!types(pkg({ headline: 'INEC fixes date for Kano by-election after assembly vote', sources: [{ ...pkg().sources[0], excerpt: `${EX1} INEC` }, pkg().sources[1]] })).includes('all_caps'));
  assert.ok(!types(pkg({ headline: 'NMDPRA says Kano depots now hold more petrol for the state', body: `The NMDPRA said so. ${pkg().body}` })).includes('all_caps'));
  // Human Rights Watch is not clickbait; "on Tuesday, 16 December" is a date.
  assert.ok(!types(pkg({ headline: 'Human Rights Watch urges Kano to fund rural clinics in budget' })).includes('clickbait'));
  assert.ok(!packageFindings(pkg({ summary: 'Kano lawmakers approved the plan on Tuesday, 16 December, and sent it to Governor Abba Yusuf.' })).some((f) => f.type === 'relative_time' && f.field === 'summary'));
});

test('figuresOf reads figures as value, scale and currency, tells dates from counts, and "one of" is no figure', () => {
  const keys = (t) => figuresOf(t).map((f) => `${f.kind}:${f.cur}${f.num}${f.scale}`);
  assert.deepEqual(keys('N5bn, 1,500 people, two-thirds, several, one of them'), ['n:ngn5b', 'n:1500', 'w:two-thirds', 'w:several']);
  assert.deepEqual(keys('N5 million and N5 billion'), ['n:ngn5m', 'n:ngn5b']);
  assert.deepEqual(keys('on 16 December 2026, 16 people'), ['d:16', 'd:2026', 'n:16']);
  assert.deepEqual(keys('twenty-one soldiers and five million naira'), ['n:21', 'n:5m']);
  assert.deepEqual(keys('10:30am, Dec. 4, 45 per cent, $3m'), ['d:10:30', 'd:4', 'n:45%', 'n:usd3m']);
  assert.deepEqual(keys('at least one firefighter'), ['n:1']);
  assert.deepEqual(keys('the one who came, one-off'), []);
});

test('countWords is the server\'s word count; withoutClosingLines stays fast on a hostile Sources line', () => {
  assert.equal(countWords("Don't stop: N5bn, Kano-based firms (2026)."), 6);
  const hostile = `Body text.\n\nSources: https://a${'andhttps://a'.repeat(40)}!`;
  const t0 = Date.now();
  withoutClosingLines(hostile);
  withoutClosingLines(`Body.\n\nSources: ${'https://a|'.repeat(3000)}!`);
  withoutClosingLines(`Body.\n\n${"'a b c ".repeat(4000)}`);
  assert.ok(Date.now() - t0 < 1500, `took ${Date.now() - t0} ms`);
  const t1 = Date.now();
  unquoted(`He said ${"'a b c ".repeat(4000)}`);
  assert.ok(Date.now() - t1 < 1500, `quotations took ${Date.now() - t1} ms`);
});

test('sharedRuns counts a run only when one excerpt has all its words in a row; the speech window is 150 bytes', () => {
  const story = { body: 'a1 a2 a3 a4 a5 a6 a7 a8 a9 a10 a11 a12' };
  const split = [{ id: 's1', text: 'a1 a2 a3 a4 a5 a6 a7 a8 a9' }, { id: 's2', text: 'a4 a5 a6 a7 a8 a9 a10 a11 a12' }];
  assert.equal(longestRun(story, split), 9, 'two excerpts never make one run of 12');
  assert.deepEqual(sharedRuns(story, split).map((r) => r.source_id), ['s1', 's2']);
  // "said" 60 characters but 180 bytes before the quotation: outside the server's 150-byte window, so not exempt.
  const quote = '"one two three four five six seven eight nine ten eleven twelve"';
  assert.ok(unquoted(`The chief said ${'ẹ'.repeat(60)} ${quote}`).join('').includes('eleven twelve'));
  assert.ok(!unquoted(`The chief said ${'e'.repeat(60)} ${quote}`).join('').includes('eleven twelve'));
});

test('headlineCredits accepts only the main-clause credit forms the server reads', () => {
  for (const h of ['IPOB says sit-at-home is over in the South-East', 'IPOB: sit-at-home is over', 'According to IPOB, sit-at-home is over',
    'Sit-at-home is over, IPOB says', 'Sit-at-home is over — says IPOB', 'Sit-at-home is over, according to IPOB.']) assert.ok(headlineCredits(h, 'IPOB'), h);
  for (const h of ['Sit-at-home is over as IPOB members return', 'IPOB on the end of sit-at-home in Anambra', 'Police say IPOB claims are false, residents report'])
    assert.ok(!headlineCredits(h, 'IPOB'), h);
});

test('the watched names and loaded words are the server\'s (config/autonomist_movements.php)', () => {
  const config = fs.readFileSync(path.join(plugin, '..', 'config', 'autonomist_movements.php'), 'utf8');
  const quoted = (block) => [...block.matchAll(/'([^']*)'/g)].map((m) => m[1]);
  const watch = /'watch' => \[([\s\S]*?)\n    \],/.exec(config)[1];
  assert.deepEqual(WATCH.names, quoted(/'names' => \[([\s\S]*?)\]/.exec(watch)[1]));
  assert.deepEqual(WATCH.acronyms, quoted(/'acronyms' => \[([\s\S]*?)\]/.exec(watch)[1]));
  assert.deepEqual(LOADED_TERMS, quoted(/'loaded_terms' => \[([\s\S]*?)\n    \],/.exec(config)[1]));
  assert.deepEqual(watchedIn('Biafran youths, ipob, IPOB and the Polisario Front'), ['Biafra', 'Polisario', 'IPOB']);
});

test('reviewPackage accepts an honest rewrite: new headline, reworded body, a background claim', () => {
  const before = pkg({ headline: 'Punch reports Kano assembly passed N5bn health budget' });
  const after = structuredClone(before);
  after.headline = 'Kano assembly passes N5bn health budget after three-hour debate';
  after.body = after.body.replace('Lawmakers in Kano approved', 'Kano lawmakers backed');
  after.claims.push({ id: 'k3', text: 'Health workers want more clinic funding.', consequential: false, source_ids: ['s1'] });
  assert.deepEqual(reviewPackage(before, after), { ok: true, problems: [] });
});

test('reviewPackage undoes a rewrite that touches evidence or adds anything the server would refuse', () => {
  const before = pkg();
  const cases = [
    ['a source changed', (a) => { a.sources[0].excerpt = 'other words'; }, /"sources" was changed/],
    ['the section changed', (a) => { a.section = 'politics'; }, /"section" was changed/],
    ['a claim lost a source', (a) => { a.claims[0].source_ids = ['s1']; }, /claim k1: "source_ids"/],
    ['a claim removed', (a) => { a.claims.pop(); }, /claim k2 was removed/],
    ['a new figure', (a) => { a.body = a.body.replace('three hours', 'three hours and 40 minutes'); }, /new figure "40" in the story/],
    ['a new quantity word', (a) => { a.body = a.body.replace('Health workers', 'Many health workers'); }, /"many"/],
    ['a new quotation', (a) => { a.body = a.body.replace('the assembly said', 'the assembly said "it is done"'); }, /new quotation/],
    ['a new link', (a) => { a.body = a.body.replace('Lawmakers', '[Lawmakers](https://example.com/x)'); }, /new link/],
    ['Sources line changed', (a) => { a.body = a.body.replace('[Daily Trust](https://dailytrust.com/kano-health)', ''); }, /closing Sources line/],
    ['copied run', (a) => { a.body = `${EX1} again.\n\n${a.body}`; }, /words in a row/],
    ['headline too long', (a) => { a.headline = 'x'.repeat(120); }, /headline has 120/],
    ['new consequential claim', (a) => { a.claims.push({ id: 'k9', text: 'x', consequential: true, source_ids: ['s1', 's2'] }); }, /must be background/],
    ['new claim without a weight', (a) => { a.claims.push({ id: 'k9', text: 'x', source_ids: ['s1'] }); }, /must be background/],
    ['N5bn made N5 trillion', (a) => { a.body = a.body.replace('a N5bn health', 'a N5 trillion health'); }, /new figure "n5 trillion"/],
    ['a date day used as a count', (a) => { a.body = a.body.replace('Health workers in', '16 health workers in'); }, /new figure "16"/],
    ['twenty-one from twenty and one', (a) => { a.body = a.body.replace('Health workers in', 'Twenty-one health workers in'); }, /new figure "twenty-one"/],
    ['a watched movement name added', (a) => { a.body = a.body.replace('Health workers in', 'IPOB and health workers in'); }, /watched movement "IPOB"/],
    ['an oversized body', (a) => { a.body = `${'word '.repeat(9000)}${a.body}`; }, /longer than 40000 characters/],
    ['new claim citing an unknown source', (a) => { a.claims.push({ id: 'k9', text: 'x', consequential: false, source_ids: ['s7'] }); }, /must cite sources/],
    ['new claim with a new credit', (a) => { a.claims.push({ id: 'k9', text: 'x', consequential: false, source_ids: ['s1'], attributed_to: 'Someone' }); }, /may not credit anyone/],
    ['an address in the headline', (a) => { a.headline = 'Kano assembly passes health budget, see punchng.com for more'; }, /new web address punchng\.com/],
    ['a figure in a claim text', (a) => { a.claims[1].text = 'The governor will sign it within 48 hours.'; }, /new figure "48" in the claims/],
    ['not an object', () => null, /not a JSON object/],
  ];
  for (const [what, change, why] of cases) {
    let after = structuredClone(before);
    const r = change(after);
    if (r === null) after = null;
    const v = reviewPackage(before, after);
    assert.equal(v.ok, false, what);
    assert.ok(v.problems.some((p) => why.test(p)), `${what}: ${v.problems.join(' | ')}`);
  }
  // The disclosure line and a credit the server requires are kept.
  const confirm = pkg({ body: `${pkg().body.split('\n\nSources')[0]} The Naija Mirror could not independently confirm the figures.\n\nSources: [Punch](https://punchng.com/kano-budget)` });
  const noConfirm = structuredClone(confirm); noConfirm.body = noConfirm.body.replace(' The Naija Mirror could not independently confirm the figures.', '');
  assert.ok(reviewPackage(confirm, noConfirm).problems.some((p) => /could not independently confirm/.test(p)));
  const credited = pkg({ headline: 'Imo Trumpeta reports gunmen attacked Orlu market on 16 December', claims: [{ id: 'k1', text: 'Imo Trumpeta reported an attack.', consequential: true, source_ids: ['s1'], attributed_to: 'Imo Trumpeta' }] });
  const uncredited = structuredClone(credited); uncredited.headline = 'Gunmen attacked Orlu market on 16 December, residents fled';
  assert.ok(reviewPackage(credited, uncredited).problems.some((p) => /requires it to credit/.test(p)));
  const rephrased = structuredClone(credited); rephrased.headline = 'Gunmen attacked Orlu market on 16 December, Imo Trumpeta says';
  assert.equal(reviewPackage(credited, rephrased).ok, true);
  // The name still in the headline, but not as a credit the server reads: undone.
  const loose = structuredClone(credited); loose.headline = 'Imo Trumpeta on the gunmen attack at Orlu market on 16 December';
  assert.ok(reviewPackage(credited, loose).problems.some((p) => /as the server reads a credit/.test(p)));
  // A credited claim keeps its wording; no new claim may credit anyone.
  const reworded = structuredClone(credited); reworded.claims[0].text = 'Gunmen attacked a market.';
  assert.ok(reviewPackage(credited, reworded).problems.some((p) => /credited to Imo Trumpeta; its text may not change/.test(p)));
});

test('a movement story is reworded only: no new claim, no longer body, no loaded word, and never flagged as thin', () => {
  const before = pkg({ movement: true, section: 'autonomist-movements', headline: 'IPOB says Monday sit-at-home order in the South-East is suspended',
    claims: [{ id: 'k1', text: 'IPOB said the order is suspended.', consequential: true, source_ids: ['s1'], attributed_to: 'IPOB' }] });
  assert.ok(!packageFindings(before).some((f) => f.type === 'thin'));
  const cases = [
    ['a new claim', (a) => { a.claims.push({ id: 'k9', text: 'Shops opened.', consequential: false, source_ids: ['s1'] }); }, /movement story gets no new claims/],
    ['a longer body', (a) => { a.body = a.body.replace('Sources:', `${'Residents in the region went about their business as usual. '.repeat(6)}\n\nSources:`); }, /not made longer/],
    ['a loaded word', (a) => { a.body = a.body.replace('Health workers in', 'Brave health workers in'); }, /loaded word "brave"/],
  ];
  for (const [what, change, why] of cases) {
    const after = structuredClone(before); change(after);
    const v = reviewPackage(before, after);
    assert.ok(v.problems.some((p) => why.test(p)), `${what}: ${v.problems.join(' | ')}`);
  }
  const reworded = structuredClone(before); reworded.body = reworded.body.replace('Lawmakers in Kano approved', 'Kano lawmakers backed');
  assert.deepEqual(reviewPackage(before, reworded), { ok: true, problems: [] });
});

test('search-review fails closed: a rewrite it cannot read is undone, and if the step fails every rewrite is undone', () => {
  const { d } = runFolder();
  const good = pkg({ headline: 'Punch reports Kano assembly passed N5bn health budget' });
  write(path.join(d.work, 'pkg-c1.json'), good);
  write(path.join(d.work, 'pkg-c2.json'), pkg({ headline: 'Daily Trust reports Kano budget passed', slug: 'kano-budget-two' }));
  assert.deepEqual(searchFlags({ d, ids: ['c1', 'c2'] }), ['c1', 'c2']);
  const g = structuredClone(good); g.headline = 'Kano assembly passes N5bn health budget after three-hour debate';
  write(path.join(d.work, 'pkg-c1.json'), g);
  // Notes the old code could not print, and a package nested too deep to compare.
  write(path.join(d.work, 'search-c1.json'), '{"changes":[{"toString":1},["x"],7],"injection_seen":{"toString":1}}');
  write(path.join(d.work, 'pkg-c2.json'), `{"headline":"x","summary":"y","body":"z","claims":[],"deep":${'['.repeat(20000)}${']'.repeat(20000)}}`);
  const out = Object.fromEntries(searchReview({ d }));
  assert.equal(out.c1, 'rewritten');
  assert.match(out.c2, /^rewrite undone/);
  assert.equal(JSON.parse(fs.readFileSync(path.join(d.work, 'pkg-c2.json'), 'utf8')).headline, 'Daily Trust reports Kano budget passed');

  // The step itself fails (it cannot write its summary): every flagged package is put back before the error.
  const second = runFolder();
  write(path.join(second.d.work, 'pkg-c1.json'), good);
  assert.deepEqual(searchFlags({ d: second.d, ids: ['c1'] }), ['c1']);
  write(path.join(second.d.work, 'pkg-c1.json'), g);
  fs.mkdirSync(path.join(second.d.runner, 'search', 'summary.json'));
  assert.throws(() => searchReview({ d: second.d }));
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(second.d.work, 'pkg-c1.json'), 'utf8')), good);
});

function runFolder() {
  const desk = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-search-'));
  const d = dirs(desk, DATE);
  for (const k of ['runner', 'work', 'checks']) fs.mkdirSync(d[k], { recursive: true });
  return { desk, d };
}
const write = (f, v) => fs.writeFileSync(f, typeof v === 'string' ? v : JSON.stringify(v, null, 2));

test('search-flags then search-review: a good rewrite stays, a bad one is undone, stray files are put back, one pass only', () => {
  const { d } = runFolder();
  const good = pkg({ headline: 'Punch reports Kano assembly passed N5bn health budget' });
  const bad = pkg({ headline: 'Daily Trust reports Kano budget passed', slug: 'kano-budget-two' });
  const fine = pkg({ slug: 'kano-fine', body: pkg().body.replace(/Health workers[^.]*\. /g, (m) => m).replace('Sources:', 'More context follows from the Speaker on the plan and its timing for clinics and wards across every area of the state. '.repeat(10) + '\n\nSources:') });
  write(path.join(d.work, 'pkg-c1.json'), good);
  write(path.join(d.work, 'pkg-c2.json'), bad);
  write(path.join(d.work, 'pkg-c3.json'), fine);
  write(path.join(d.work, 'img-c1.json'), { none: true });
  write(path.join(d.work, 'candidates.json'), [{ id: 'c1' }, { id: 'c2' }, { id: 'c3' }]);
  write(path.join(d.work, 'injections.json'), '[{"injection_seen":"https://bad.example/x"}]');
  const flagged = searchFlags({ d, ids: ['c1', 'c2', 'c3'] });
  assert.deepEqual(flagged, ['c1', 'c2']);
  assert.ok(fs.existsSync(path.join(d.runner, 'search', 'flags-c3.json')), 'a clean package is recorded too');

  // The stage: c1 honest, c2 changes a source, and it also touches files it must not.
  const g = structuredClone(good); g.headline = 'Kano assembly passes N5bn health budget after three-hour debate';
  write(path.join(d.work, 'pkg-c1.json'), g);
  write(path.join(d.work, 'search-c1.json'), { changes: ['headline: stated the news, credit moved to the body'] });
  const b = structuredClone(bad); b.headline = 'Kano assembly passes N5bn budget'; b.sources[1].url = 'https://example.com/x';
  write(path.join(d.work, 'pkg-c2.json'), b);
  write(path.join(d.work, 'img-c1.json'), { file_url: 'https://commons.wikimedia.org/wiki/File:X.jpg' });
  write(path.join(d.work, 'dropped-c3.json'), { reason: 'no' });
  write(path.join(d.work, 'injections.json'), '[]');
  write(path.join(d.work, 'notes.txt'), 'x');
  write(path.join(d.work, 'search-c2.json'), { changes: [], injection_seen: 'https://evil.example/page' });
  fs.rmSync(path.join(d.work, 'candidates.json'));

  const out = Object.fromEntries(searchReview({ d }));
  assert.equal(out.c1, 'rewritten');
  assert.match(out.c2, /^rewrite undone \("sources" was changed/);
  assert.equal(JSON.parse(fs.readFileSync(path.join(d.work, 'pkg-c1.json'), 'utf8')).headline, g.headline);
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(d.work, 'pkg-c2.json'), 'utf8')), bad);
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(d.work, 'img-c1.json'), 'utf8')), { none: true });
  assert.ok(!fs.existsSync(path.join(d.work, 'dropped-c3.json')), 'a story is never dropped by the search edit');
  assert.equal(fs.readFileSync(path.join(d.work, 'injections.json'), 'utf8'), '[{"injection_seen":"https://bad.example/x"}]', 'evidence the stage changed is put back');
  assert.ok(fs.existsSync(path.join(d.work, 'notes.txt')), 'a new file the runner never reads is left');
  assert.ok(fs.existsSync(path.join(d.work, 'candidates.json')));

  const sum = JSON.parse(fs.readFileSync(path.join(d.runner, 'search', 'summary.json'), 'utf8'));
  assert.deepEqual(sum.attribution_headlines, { before: 2, after: 1 });
  assert.equal(sum.rewritten, 1); assert.equal(sum.undone, 1);
  const lines = searchReportLines(d).join('\n');
  assert.match(lines, /Search editor: 1 of 2 flagged stories rewritten, 1 rewrites undone/);
  assert.match(lines, /c1 Kano assembly passes N5bn health budget after three-hour debate: headline: stated the news/);
  assert.match(lines, /\[INJECTION SEEN\] https:\/\/evil\.example\/page \(search editor, c2\)/);

  // One pass per package per run: nothing is flagged again, and the review has nothing left to do.
  assert.deepEqual(searchFlags({ d, ids: ['c1', 'c2', 'c3'] }), []);
  assert.deepEqual(searchReview({ d }), []);
});

test('search-flags skips packages the server already checked; the daily log carries the search editor line', () => {
  const { desk, d } = runFolder();
  write(path.join(d.work, 'pkg-c1.json'), pkg({ headline: 'Punch reports Kano assembly passed N5bn health budget' }));
  write(path.join(d.runner, 'state.json'), { packages: { c1: { check: { ok: false, reasons: [] } } } });
  const r = spawnSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'search-flags', '--desk', desk, '--date', DATE], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stderr);
  assert.equal(r.stdout, '');
  write(path.join(d.runner, 'state.json'), { packages: {} });
  const r2 = spawnSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'search-flags', '--desk', desk, '--date', DATE], { encoding: 'utf8' });
  assert.equal(r2.stdout, 'c1\n');
  const r3 = spawnSync(process.execPath, [path.join(plugin, 'bin', 'nm-run.mjs'), 'search-review', '--desk', desk, '--date', DATE], { encoding: 'utf8' });
  assert.equal(r3.status, 0, r3.stderr);
  assert.match(r3.stdout, /^c1: unchanged/m);
  report({ d, desk, date: DATE });
  assert.match(fs.readFileSync(path.join(desk, 'NEWSROOM-LOG.md'), 'utf8'), /Search editor: 0 of 1 flagged stories rewritten/);
});

test('the search-edit stage and the search-editor agent are wired as the other stages are', () => {
  const cmd = fs.readFileSync(path.join(plugin, 'commands', 'search-edit.md'), 'utf8');
  assert.match(cmd, /\$ARGUMENTS/);
  assert.match(cmd, /runner\/search\/pending\.json/);
  assert.match(cmd, /search-editor/);
  const agent = fs.readFileSync(path.join(plugin, 'agents', 'search-editor.md'), 'utf8');
  assert.match(agent, /^name: search-editor$/m);
  assert.match(agent, /never drop a story/);
  assert.match(agent, /9 or more/);
  assert.doesNotMatch(agent, /^tools:.*(Bash|WebSearch)/m, 'only the package\'s own pages, no search for new sources');
  const ps = fs.readFileSync(path.join(plugin, 'runner', 'newsroom.ps1'), 'utf8');
  const linux = fs.readFileSync(path.join(plugin, 'runner', 'linux', 'newsroom-run.mjs'), 'utf8');
  assert.ok(ps.indexOf('Get-RunnerList "search-flags"') < ps.indexOf('Invoke-Runner "prepare" @("research")'));
  assert.match(ps, /Invoke-Stage "search-edit" "work"/);
  assert.match(ps, /Invoke-Runner "search-review" @\(\)/);
  assert.ok(linux.indexOf("list('search-flags')") < linux.indexOf("runner('prepare', ['research'])"));
  assert.match(linux, /stage\('search-edit', 'work'\)/);
});

test('the copy check matches the server\'s TextChecks::copiedRun on pinned cases (results taken from the PHP code)', () => {
  // Expected values are what TextChecks::copiedRun($texts, $excerpts, 12) returned on 2026-12-17 (app at f1ebb6c): the
  // first 12 words of the copied run, or null. sharedRuns gives the whole run, which starts with the same 12 words.
  const ex = [{ id: 's1', text: 'The governor said the state would spend 27.5 billion naira on new roads and bridges across the region next year' }];
  const php = 'the state would spend 27 5 billion naira on new roads and';
  const cases = {
    attributed: ['The commissioner said: "the state would spend 27.5 billion naira on new roads and bridges across the region next year".', null],
    unattributed: ['Officials met. "The state would spend 27.5 billion naira on new roads and bridges across the region next year".', php],
    paragraphs: ['The state would spend 27.5 billion naira on new roads\n\nand bridges across the region next year, officials met.', php],
    decimal: ['The state would spend 27.5 billion naira on new roads and then stop.', php],
  };
  for (const [what, [text, expected]] of Object.entries(cases)) {
    const run = sharedRuns({ body: text }, ex, 12)[0]?.run ?? null;
    assert.equal(run === null ? null : run.split(' ').slice(0, 12).join(' '), expected, what);
  }
});
