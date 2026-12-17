// Static checks that the reporters' writing rules (newsroom-package "Numbers ...", "Sources: at most 8 entries",
// copyright-guard) say what the server's gates really do (config/newsroom_api.php, app/Services/Newsroom/TextChecks.php),
// and that the outlet-reachability list is wired in. Reads files only: no Claude, no network, no server.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const repo = path.join(plugin, '..');
const read = (...p) => fs.readFileSync(path.join(...p), 'utf8');
const frontmatter = (text) => /^---\r?\n([\s\S]*?)\r?\n---/.exec(text)?.[1] ?? '';

const config = read(repo, 'config', 'newsroom_api.php');
const gate = (key) => Number(new RegExp(`'${key}'\\s*=>\\s*(\\d+)`).exec(config)?.[1]);
const textChecks = read(repo, 'app', 'Services', 'Newsroom', 'TextChecks.php');
const phpList = (name) => {
  const body = new RegExp(`const ${name} = \\[([\\s\\S]*?)\\];`).exec(textChecks)?.[1];
  assert.ok(body, `TextChecks::${name} found`);
  return [...body.matchAll(/'([^']+)'/g)].map((m) => m[1]);
};
const pkg = read(plugin, 'skills', 'newsroom-package', 'SKILL.md');
const section = (text, heading) => {
  const start = text.indexOf(`## ${heading}`);
  assert.ok(start >= 0, `section "${heading}" exists`);
  const next = text.indexOf('\n## ', start + 3);
  return text.slice(start, next < 0 ? undefined : next);
};

test('the vague quantity words in newsroom-package are exactly the server\'s list (TextChecks::VAGUE)', () => {
  const numbers = section(pkg, 'Numbers, number words and quantities (G4)');
  const line = /\*\*Vague quantity words\*\*[^:]*: ([^.]+)\./.exec(numbers)?.[1];
  assert.ok(line, 'the vague-word list is written out');
  assert.deepEqual(line.split(',').map((w) => w.trim()), phpList('VAGUE'));
});

test('the "one" exceptions in newsroom-package are exactly the server\'s (pronoun lists in TextChecks)', () => {
  const numbers = section(pkg, 'Numbers, number words and quantities (G4)');
  const one = /\*\*"one"\*\*[^\n]*/.exec(numbers)[0];
  const italics = (label) => new RegExp(`${label} \\*([^*]+)\\*`).exec(one)?.[1].split(',').map((w) => w.trim());
  assert.deepEqual(italics('after'), phpList('PRONOUN_ONE_AFTER'));
  assert.deepEqual(italics('before'), phpList('PRONOUN_ONE_BEFORE'));
  // The server reads the word after "one-" ("one-on-one" is the compound "on").
  assert.deepEqual(italics('and in').map((w) => w.replace(/^one-/, '').split('-')[0]), phpList('PRONOUN_ONE_COMPOUND'));
});

test('the source count, excerpt length and copy limits in the skills match config/newsroom_api.php', () => {
  const max = gate('max_sources');
  const copyRun = gate('copy_run_words');
  const excerptMax = gate('excerpt_max_words');
  assert.equal(max, 8);
  assert.match(section(pkg, 'Sources: at most 8 entries'), new RegExp(`more than ${max} entries`));
  assert.match(pkg, new RegExp(`${gate('min_sources')} to ${max} entries in \`sources\``), 'self-check G1 uses the server limits');
  assert.match(section(pkg, 'Your own words (G5)'), new RegExp(`${copyRun} or more consecutive words`));
  assert.match(pkg, new RegExp(`the server allows ${excerptMax}\\)`));
  assert.match(pkg, new RegExp(`1 to ${excerptMax} words`));
  // The writing margin stays below the gate, and the 120-character quote fits inside WebFetch's 125-character quotes.
  const margin = Number(/at most (\d+) consecutive words\*\*/.exec(pkg)?.[1]);
  assert.ok(margin > 0 && margin < copyRun, 'copy margin below the gate');
  assert.match(read(plugin, 'skills', 'copyright-guard', 'SKILL.md'), new RegExp(`at most ${margin} consecutive words`));
  assert.match(pkg, /120 characters or fewer/);
});

test('the WebFetch quote method and the self-check reach the reporter, the revise stage and the verifier', () => {
  for (const heading of ['Getting exact excerpts and headlines with WebFetch', 'Self-check before you write the file', 'Reaching 150 words honestly']) section(pkg, heading);
  assert.match(pkg, /never by itself a reason to drop/);
  assert.match(pkg, /only from inside the quotation marks/);
  for (const gateName of ['G1', 'G2', 'G3', 'G4', 'G5', 'G7']) assert.match(section(pkg, 'Self-check before you write the file'), new RegExp(`\\*\\*${gateName}\\*\\*`));
  const reporter = read(plugin, 'agents', 'reporter.md');
  assert.match(reporter, /targeted quote requests/);
  assert.match(reporter, /server-reachability\.md/);
  assert.match(reporter, /whole \*\*self-check\*\*/);
  assert.match(reporter, /first\*\* unsupported figure/);
  assert.match(frontmatter(reporter), /naija-mirror-newsroom:newsroom-package/, 'the skill holding the method is preloaded');
  const revise = read(plugin, 'commands', 'revise.md');
  assert.match(revise, /whole self-check/);
  assert.match(revise, /too_many_sources/);
  assert.match(read(plugin, 'agents', 'verifier.md'), /targeted question/);
});

test('the outlet-reachability list exists, is summarised in source-intelligence and does not contradict itself', () => {
  const ref = read(plugin, 'skills', 'source-intelligence', 'references', 'server-reachability.md');
  const table = (heading) => [...section(ref, heading).matchAll(/^\| ([a-z0-9.-]+\.[a-z]+) \|/gm)].map((m) => m[1]);
  const webfetch = table('Refused to WebFetch');
  const server = table('Refused to the server');
  assert.ok(webfetch.includes('channelstv.com') && server.includes('dawn.com'));
  const summary = section(read(plugin, 'skills', 'source-intelligence', 'SKILL.md'), 'Outlets that refuse fetches');
  for (const d of [...webfetch, ...server]) {
    assert.ok(summary.includes(d), `${d} named in source-intelligence`);
    assert.ok(!section(ref, 'Seen working on the server').includes(d), `${d} is not also listed as working`);
  }
});

test('the photo desk can list the run\'s other photo files (Glob in its tools, allowed by the guard and the run settings)', () => {
  const tools = /^tools:\s*(.+)$/m.exec(frontmatter(read(plugin, 'agents', 'image-rights.md')))[1].split(',').map((t) => t.trim());
  assert.ok(tools.includes('Glob'));
  assert.match(read(plugin, 'hooks', 'guard-rules.mjs'), /'Glob'/);
  assert.ok(JSON.parse(read(plugin, 'runner', 'run-settings.json')).permissions.allow.includes('Glob'));
});

test('the reporter rules do not contradict each other or verification-protocol (review of 2026-12-12)', () => {
  const protocol = read(plugin, 'skills', 'verification-protocol', 'SKILL.md');
  const reporter = read(plugin, 'agents', 'reporter.md');
  const honest = section(pkg, 'Reaching 150 words honestly');
  const selfCheck = section(pkg, 'Self-check before you write the file');
  // Traceability: the old "every source ... proves it" wording is reconciled with the excerpt rule both skills give.
  assert.match(section(protocol, '4. Traceability'), /cited page itself/);
  assert.match(honest, /verification-protocol` section 4/);
  // Conflicting figures: attribute each (protocol section 3) or leave out; never a comment that reports differ.
  assert.match(protocol, /report the range and attribute each/);
  assert.match(honest, /verification-protocol` section 3/);
  assert.doesNotMatch(honest, /say that reports differ/);
  assert.doesNotMatch(reporter, /a disputed figure is left out, never/);
  // A rewritten press release is the same source as the release itself (protocol section 1).
  assert.match(protocol, /same press release count as ONE source/);
  assert.match(section(read(plugin, 'skills', 'source-intelligence', 'SKILL.md'), 'Finding the second source'), /even rewritten in the outlet's own words/);
  // Self-check: the movement single-statement exception and the server's quotation exemption from the copy margin.
  assert.match(selfCheck, /\*\*G1\*\*[^\n]*movement statement alone/);
  assert.match(selfCheck, /\*\*G5\*\*[^\n]*outside declared quotations/);
  assert.match(textChecks, /outside quotations attributed to a\s+\*?\s*speaker/, 'the server exempts attributed quotations');
  // G4: a vague quantity is backed or removed, never reworded; a relative day sets event_date only for the main event.
  const numbers = section(pkg, 'Numbers, number words and quantities (G4)');
  assert.match(numbers, /leave the quantity out/);
  assert.doesNotMatch(numbers, /Write around them/);
  assert.match(pkg, /only when that day is the day of the story's main event/);
  assert.match(numbers, /Never publish such a fact unattributed/);
});

test('G5 lists every copied run: the skill, the reporter and the revise stage say so, with the server cap', () => {
  const listed = gate('copy_runs_listed');
  assert.ok(listed >= 2, 'the server lists more than one copied run');
  const g5 = section(pkg, 'Your own words (G5)');
  assert.match(g5, new RegExp(`lists every such run it finds \\(up to ${listed},`));
  assert.doesNotMatch(g5, /names only the first run/);
  // A revision that adds or replaces an excerpt is told to check it against the text (the losses of 2026-12-16/17).
  assert.match(g5, /compare every excerpt you add or replace/);
  const gates = read(repo, 'app', 'Services', 'Newsroom', 'EditorialGates.php');
  assert.match(gates, /self::copyReasons\(\$texts, \$byId\)/, 'g5Rights lists every run');
  for (const file of [read(plugin, 'agents', 'reporter.md'), read(plugin, 'commands', 'revise.md')]) {
    assert.doesNotMatch(file, /\*\*first\*\* copied run/);
    assert.match(file, /lists every copied run/);
  }
  assert.match(read(plugin, 'commands', 'revise.md'), new RegExp(`lists every copied run, each with its source and the text it is in, up to ${listed}\\)`));
});
