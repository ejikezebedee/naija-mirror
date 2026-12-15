// Tests for the AI provider adapters (runner/providers/*, runner/agent/*; docs/newsroom/AI-PROVIDERS.md), owner brief of
// 2026-12-14. SIMULATION throughout: the model is a scripted fake (or a fake OpenAI-compatible server on 127.0.0.1), the
// runner's children are scripted, and no real provider (Claude, OpenAI, Ollama, LM Studio, Codex) is called.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import http from 'node:http';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { runDesk, PAID_ENV } from '../runner/linux/newsroom-run.mjs';
import { testSignInProblem, testCreditProblem } from '../runner/linux/stage-output.mjs';
import { validateProviderConfig, loadProviderConfig, isLocalUrl, describe } from '../runner/providers/config.mjs';
import { makeProvider, claudeArgv, AGENT_JS } from '../runner/providers/index.mjs';
import { usageFromOutput, capReached, remaining, recordDay, readDay, emptyUsage } from '../runner/providers/usage.mjs';
import { runStage, STAGE_TOOLS, trim, estimateUsage, estimateTokens } from '../runner/agent/loop.mjs';
import { gate, carriesSecret, privateAddress, webFetchTool, htmlToText, globRegex, globTool, grepTool, slowPattern } from '../runner/agent/tools.mjs';
import { openAiCompatible, codexModel, codexArgv, ModelError, CODEX_OWN_TOOLS_OFF } from '../runner/agent/models.mjs';
import { main as agentMain } from '../runner/agent/stage-agent.mjs';
import { frontMatter, loadCommand, loadAgent } from '../runner/agent/plugin-files.mjs';

const plugin = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const DATE = '2026-12-14';
const KEYS = { research: 'nmr_research_aaaaaaaaaaaaaaaaaaaaaaaa', verify: 'nmr_verify_bbbbbbbbbbbbbbbbbbbbbbbbbb', publish: 'nmr_publish_cccccccccccccccccccccccc' };
const CLAUDE_TOKEN = 'sk-ant-oat01-dddddddddddddddddddddddddddddddd';
const OC_KEY = 'oc-test-key-eeeeeeeeeeeeeeeeeeeeeeee';
const cleanEnv = () => Object.fromEntries(Object.entries(process.env).filter(([k]) => !PAID_ENV.includes(k) && k !== 'CLAUDE_CODE_OAUTH_TOKEN' && k !== 'NM_OPENAI_COMPATIBLE_KEY'));
const tmp = (p) => fs.mkdtempSync(path.join(os.tmpdir(), p));

const LOCAL_OC = { provider: 'openai-compatible', openai_compatible: { enabled: true, base_url: 'http://127.0.0.1:11434/v1', model: 'qwen3:32b', billing: 'local' }, caps: { run_tokens: 2000000, day_tokens: 5000000 } };

function secretsDir({ claude = true, extra = {} } = {}) {
  const dir = tmp('nm-secrets-');
  for (const [r, v] of Object.entries(KEYS)) fs.writeFileSync(path.join(dir, `${r}.token`), v + '\n', { mode: 0o400 });
  if (claude) fs.writeFileSync(path.join(dir, 'claude_oauth_token'), CLAUDE_TOKEN + '\n', { mode: 0o400 });
  for (const [f, v] of Object.entries(extra)) fs.writeFileSync(path.join(dir, f), v + '\n', { mode: 0o400 });
  fs.chmodSync(dir, 0o700);
  return dir;
}

function setup({ secrets = {}, providers = null } = {}) {
  const dataRoot = tmp('nm-data-');
  const configDir = tmp('nm-config-');
  fs.writeFileSync(path.join(configDir, 'NEWSROOM.md'), '# Standing instructions\n');
  if (providers) fs.writeFileSync(path.join(configDir, 'providers.json'), JSON.stringify(providers));
  return { dataRoot, configDir, statusDir: path.join(dataRoot, 'status'), secretsDir: secretsDir(secrets), plugin, date: DATE, ids: null, requireIdentity: false, stderr: () => {}, apiBase: 'http://127.0.0.1:8000/api/newsroom/v1', env: cleanEnv(), stageProcesses: () => [] };
}

// Scripted children: the runner program's steps, and AI stages that answer with a result JSON (and a usage report).
function fakeExec({ lists = {}, stageOut = () => null } = {}) {
  const calls = [];
  const exec = async (cmd, args, opts) => {
    if (opts.kind === 'runner') {
      const step = args[1];
      const desk = args[args.indexOf('--desk') + 1];
      calls.push({ kind: 'runner', step, env: { ...opts.env }, args });
      if (step === 'preflight') {
        const runner = path.join(desk, 'run', DATE, 'runner');
        fs.mkdirSync(runner, { recursive: true });
        fs.writeFileSync(path.join(runner, 'state.json'), '{"packages":{}}');
        return { code: 0, out: 'desk on\n' };
      }
      if (step === 'report') return { code: 0, out: '0 published, 1 not published\n' };
      return { code: 0, out: lists[step] ?? `${step}: done\n` };
    }
    const n = calls.filter((c) => c.kind === 'stage').length;
    calls.push({ kind: 'stage', cmd, args: [...args], env: { ...opts.env }, cwd: opts.cwd });
    return stageOut(n, cmd, args) ?? { code: 0, out: JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: 'done', usage: { input_tokens: 600, output_tokens: 400 }, total_cost_usd: 0.5 }) };
  };
  return { exec, calls };
}

// ---------------------------------------------------------------------------------------------------------------
// Settings

test('AP-1: no providers.json means claude-code with no caps; a half-made switch to another provider starts nothing', () => {
  const none = loadProviderConfig(tmp('nm-cfg-'));
  assert.equal(none.config.provider, 'claude-code');
  assert.deepEqual(none.errors, []);
  assert.equal(none.source, 'built-in');
  assert.deepEqual(Object.values(none.config.caps), [null, null, null, null]);
  assert.match(describe(none.config), /claude-code/);
  const errs = (raw) => validateProviderConfig(raw).errors.join(' | ');
  assert.match(errs({ provider: 'openai-compatible', openai_compatible: { ...LOCAL_OC.openai_compatible, enabled: false }, caps: LOCAL_OC.caps }), /not switched on/);
  assert.match(errs({ provider: 'openai-compatible', openai_compatible: LOCAL_OC.openai_compatible }), /needs token caps/);
  assert.match(errs({ provider: 'gemini-magic' }), /provider must be one of/);
  assert.match(errs({ provider: 'claude-code', surprise: 1 }), /unknown setting/);
  assert.equal(errs(LOCAL_OC), '');
  const dir = tmp('nm-cfg-');
  fs.writeFileSync(path.join(dir, 'providers.json'), '{ not json');
  assert.match(loadProviderConfig(dir).errors[0], /not valid JSON/);
});

test('AP-1: a remote endpoint is never taken for free; billing it needs money caps and prices; plain http only on the local network', () => {
  const remote = { ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, base_url: 'https://api.openai.com/v1' } };
  assert.match(validateProviderConfig(remote).errors.join(' '), /not on this machine or the local network/);
  const metered = { ...remote, openai_compatible: { ...remote.openai_compatible, billing: 'metered' } };
  const e = validateProviderConfig(metered).errors.join(' ');
  assert.match(e, /price_usd_per_million_tokens/);
  assert.match(e, /money caps/);
  const ok = { ...metered, openai_compatible: { ...metered.openai_compatible, price_usd_per_million_tokens: { input: 1, output: 4 } }, caps: { run_tokens: 1e6, day_tokens: 2e6, run_usd: 2, day_usd: 5 } };
  assert.deepEqual(validateProviderConfig(ok).errors, []);
  const plain = { ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, base_url: 'http://models.example.com/v1', billing: 'metered' } };
  assert.match(validateProviderConfig(plain).errors.join(' '), /plain http is allowed only/);
  const withUser = { ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, base_url: 'http://me:pw@127.0.0.1:11434/v1' } };
  assert.match(validateProviderConfig(withUser).errors.join(' '), /user name or password/);
  const keyName = { ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, key_file: 'openai_api_key' } };
  assert.match(validateProviderConfig(keyName).errors.join(' '), /key_file/);
  for (const u of ['http://127.0.0.1:1234/v1', 'http://localhost:11434/v1', 'http://192.168.1.20:1234/v1', 'http://host.docker.internal:11434/v1']) assert.ok(isLocalUrl(u), u);
  for (const u of ['https://api.openai.com/v1', 'https://openrouter.ai/api/v1', 'http://127.0.0.1.nip.io/v1']) assert.ok(!isLocalUrl(u), u);
});

// ---------------------------------------------------------------------------------------------------------------
// claude-code: unchanged

test('AP-2: claude-code (the default) starts exactly the command and environment the runner always used, and counts nothing', async () => {
  const s = setup();
  const { exec, calls } = fakeExec({ lists: { 'to-verify': 'c1\n' } });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 0);
  const desk = path.join(s.dataRoot, 'desks', 'main');
  const settings = path.join(plugin, 'runner', 'run-settings.json');
  const research = calls.find((c) => c.kind === 'stage');
  // The command line of newsroom-run.mjs before 2026-12-14, written out by hand (not built with claudeArgv).
  assert.equal(research.cmd, 'claude');
  assert.deepEqual(research.args, ['-p', `/naija-mirror-newsroom:research ${DATE}`, '--output-format', 'json', '--plugin-dir', plugin, '--settings', settings,
    '--setting-sources', 'project', '--strict-mcp-config', '--permission-mode', 'dontAsk']);
  const expectedEnv = { HOME: path.join(s.dataRoot, 'stage-home'), NM_DESK: desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: path.join(desk, 'run', DATE, 'work'), CLAUDE_CODE_OAUTH_TOKEN: CLAUDE_TOKEN, DISABLE_AUTOUPDATER: '1', DISABLE_TELEMETRY: '1', DISABLE_ERROR_REPORTING: '1' };
  const passThrough = ['PATH', 'LANG', 'LC_ALL', 'TZ', 'SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'TMPDIR'];
  const env = Object.fromEntries(Object.entries(research.env).filter(([k]) => !passThrough.includes(k)));
  assert.deepEqual(env, expectedEnv, 'no provider variable, no budget, nothing new in the stage environment');
  const verify = calls.find((c) => c.kind === 'stage' && c.args[1].startsWith('/naija-mirror-newsroom:verify'));
  assert.equal(verify.env.NM_READ_ROOTS, [path.join(desk, 'run', DATE, 'submitted', 'pkg-c1.json'), path.join(desk, 'run', DATE, 'submitted', 'img-c1.json')].join(';'));
  assert.deepEqual(claudeArgv(['claude'], { command: 'research', args: DATE, plugin, settings }), research.args);
  assert.ok(!fs.existsSync(path.join(s.dataRoot, 'state', 'usage')), 'no usage record without caps');
  const log = fs.readFileSync(path.join(desk, 'newsroom-runs.log'), 'utf8');
  assert.doesNotMatch(log, /usage of stage|AI provider:|caps for/);
  const status = JSON.parse(fs.readFileSync(path.join(s.statusDir, 'desk-main.json'), 'utf8'));
  assert.equal(status.claude_credential, 'subscription-token');
  assert.equal(status.ai_provider, undefined);
  assert.equal(status.usage, undefined);
});

test('AP-3: caps work with claude-code too when the owner sets them: counted per stage, the run stops at the cap, withdraw and report still run', async () => {
  const s = setup({ providers: { caps: { run_tokens: 2500 } } });
  const { exec, calls } = fakeExec({ lists: { 'movements-desk': 'movements\n', 'to-verify': 'c1\nc2\n' } });
  const r = await runDesk({ ...s, exec });
  // Each stage reports 1,000 tokens: research, movements and revise run (3,000 >= 2,500), then the cap stops the run.
  const stages = calls.filter((c) => c.kind === 'stage').map((c) => c.args[1].split(' ')[0]);
  assert.deepEqual(stages, ['/naija-mirror-newsroom:research', '/naija-mirror-newsroom:movements', '/naija-mirror-newsroom:revise']);
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /token cap is reached/.test(p)), r.problems.join('\n'));
  assert.deepEqual(calls.filter((c) => c.kind === 'runner').slice(-2).map((c) => c.step), ['withdraw', 'report']);
  const day = readDay(s.dataRoot, DATE);
  assert.equal(day.usage.tokens, 3000);
  assert.equal(day.usage.stages, 3);
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /!!!! COST CAP: the run's token cap is reached \(3,000 of 2,500 tokens\)/);
});

test('AP-3: the day cap counts every desk: a second desk starts no AI stage once the day is used up', async () => {
  const s = setup({ providers: { caps: { day_tokens: 1500 } } });
  recordDay(s.dataRoot, DATE, 'africa', 'claude-code', { input: 1000, output: 600, tokens: 1600, usd: 0 });
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec });
  assert.equal(calls.filter((c) => c.kind === 'stage').length, 0);
  assert.ok(r.problems.some((p) => /day's token cap/.test(p)));
});

// ---------------------------------------------------------------------------------------------------------------
// Other providers through the runner

test('AP-4: openai-compatible runs the runner\'s own agent loop as the stage, with its key only there, never logged, and no Claude token', async () => {
  const s = setup({ providers: { ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, key_file: 'openai_compatible.key' } }, secrets: { claude: false, extra: { 'openai_compatible.key': OC_KEY } } });
  const { exec, calls } = fakeExec({ stageOut: (n) => (n === 0 ? { code: 0, out: `oops the key ${OC_KEY}\n` + JSON.stringify({ type: 'result', subtype: 'success', is_error: false, result: 'ok', usage: { input_tokens: 10, output_tokens: 5 } }) } : null) });
  const r = await runDesk({ ...s, exec });
  assert.equal(r.exit, 0, r.problems.join('\n'));
  const st = calls.filter((c) => c.kind === 'stage');
  assert.ok(st.length > 0);
  for (const c of st) {
    assert.equal(c.args[0], AGENT_JS);
    assert.equal(c.env.NM_PROVIDER, 'openai-compatible');
    assert.equal(c.env.NM_PROVIDER_BASE_URL, 'http://127.0.0.1:11434/v1');
    assert.equal(c.env.NM_OPENAI_COMPATIBLE_KEY, OC_KEY);
    assert.equal(c.env.CLAUDE_CODE_OAUTH_TOKEN, undefined);
    assert.ok(Object.keys(c.env).every((k) => !k.startsWith('NM_TOKEN_')), 'no newsroom key in a stage');
    assert.ok(Number(c.env.NM_STAGE_TOKEN_BUDGET) > 0, 'each stage gets what is left of the caps');
  }
  assert.deepEqual(st[0].args.slice(1), ['research', DATE]);
  for (const c of calls.filter((x) => x.kind === 'runner')) assert.equal(c.env.NM_OPENAI_COMPATIBLE_KEY, undefined, 'the runner program never gets the provider key');
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.ok(!log.includes(OC_KEY), 'the key is redacted');
  assert.match(log, /AI provider: openai-compatible \(qwen3:32b at 127\.0\.0\.1:11434, billing local\)/);
  assert.match(log, /usage of stage research: 15 tokens/);
  const status = JSON.parse(fs.readFileSync(path.join(s.statusDir, 'desk-main.json'), 'utf8'));
  assert.equal(status.ai_provider, 'openai-compatible');
  assert.equal(status.claude_credential, 'openai-compatible-key');
});

test('AP-4: a provider sign-in or quota problem stops the run with its own alert, as for Claude', async () => {
  const s = setup({ providers: LOCAL_OC, secrets: { claude: false } });
  const bad = { code: 1, out: JSON.stringify({ type: 'result', subtype: 'error_sign_in', is_error: true, result: 'Failed to authenticate with the model server (HTTP 401): the key was refused' }) };
  const r = await runDesk({ ...s, exec: fakeExec({ stageOut: () => bad }).exec });
  assert.equal(r.exit, 1);
  assert.ok(r.problems.some((p) => /AI provider openai-compatible: sign-in or key refused/.test(p)));
  const s2 = setup({ providers: LOCAL_OC, secrets: { claude: false } });
  const quota = { code: 1, out: JSON.stringify({ type: 'result', subtype: 'error_limit', is_error: true, result: 'usage limit reached at the model server (HTTP 429)' }) };
  const r2 = await runDesk({ ...s2, exec: fakeExec({ stageOut: () => quota }).exec });
  assert.ok(r2.problems.some((p) => /usage limit or quota reached/.test(p)));
});

test('AP-5: unusable provider settings start nothing; codex-cli is locked (on the PC and in the server box)', async () => {
  const s = setup({ providers: { provider: 'openai-compatible' } });
  const f = fakeExec();
  const r = await runDesk({ ...s, exec: f.exec });
  assert.equal(r.exit, 2);
  assert.equal(f.calls.length, 0);
  assert.match(r.problems[0], /AI provider settings/);
  const c = setup({ providers: { provider: 'codex-cli', codex_cli: { enabled: true }, caps: { run_tokens: 1e6, day_tokens: 2e6 } } });
  const f2 = fakeExec();
  const r2 = await runDesk({ ...c, ids: { runnerUid: 10001, stageUid: 10002, gid: 10000 }, exec: f2.exec });
  assert.equal(r2.exit, 2);
  assert.match(r2.problems[0], /codex-cli is locked/);
  const f3 = fakeExec();
  const r3 = await runDesk({ ...setup({ providers: { provider: 'codex-cli', codex_cli: { enabled: true }, caps: { run_tokens: 1e6, day_tokens: 2e6 } } }), exec: f3.exec });
  assert.equal(r3.exit, 2);
  assert.match(r3.problems[0], /codex-cli is locked/);
  assert.equal(f2.calls.length + f3.calls.length, 0);
});

test('AP-5: adapters: codex-cli and openai-compatible stages carry their settings; claude-code carries none', () => {
  const settings = path.join(plugin, 'runner', 'run-settings.json');
  const claude = makeProvider(validateProviderConfig({}).config, { plugin, settings });
  assert.deepEqual(claude.invocation({ command: 'verify', args: `${DATE} c1`, budget: { tokens: 5, usd: null } }).env, {}, 'claude-code ignores the budget (it cannot be stopped inside a stage)');
  const cfg = validateProviderConfig({ provider: 'codex-cli', codex_cli: { enabled: true, model: 'gpt-x', command: ['node', '/opt/codex.js'] }, caps: { run_tokens: 1e6, day_tokens: 2e6 } }).config;
  const codex = makeProvider(cfg, { plugin, settings, nodeCmd: 'node' });
  const inv = codex.invocation({ command: 'verify', args: `${DATE} c1 verify-r2`, budget: { tokens: 1234.5, usd: null } });
  assert.deepEqual(inv.argv, [AGENT_JS, 'verify', DATE, 'c1', 'verify-r2']);
  assert.equal(inv.env.NM_STAGE_TOKEN_BUDGET, '1234');
  assert.equal(inv.env.NM_CODEX_CMD, JSON.stringify(['node', '/opt/codex.js']));
  assert.equal(inv.env.NM_STAGE_USD_BUDGET, undefined);
  assert.deepEqual(codex.version(), { cmd: 'node', argv: ['/opt/codex.js', '--version'], what: 'Codex CLI' });
  const oc = makeProvider(validateProviderConfig(LOCAL_OC).config, { plugin, settings });
  assert.throws(() => oc.credential({ secret: (n) => (n === 'openai_compatible.key' ? 'sk-ant-api03-xxxxxxxxxxxx' : null) }), /Anthropic key/);
  assert.equal(oc.credential({ secret: () => null }, {}).kind, 'openai-compatible-none', 'a local model needs no key');
});

// ---------------------------------------------------------------------------------------------------------------
// The agent loop (SIMULATION: scripted model)

function stageRoots() {
  const desk = tmp('nm-desk-');
  const write = path.join(desk, 'run', DATE, 'work');
  fs.mkdirSync(write, { recursive: true });
  fs.writeFileSync(path.join(desk, 'NEWSROOM.md'), '# rules\n');
  return { desk, plugin, write, read: null };
}
function scripted(turns) {
  const seen = [];
  let i = 0;
  return { seen, turn: async ({ messages, tools }) => { seen.push({ messages: JSON.parse(JSON.stringify(messages)), tools: tools.map((t) => t.name) }); const t = turns[i++] ?? { text: 'done' }; return { text: t.text ?? '', toolCalls: t.calls ?? [], usage: t.usage ?? { input: 100, output: 50 } }; } };
}
const call = (name, input, id = `c${Math.random().toString(36).slice(2, 8)}`) => ({ id, name, input });
const lastToolResults = (m) => m.seen.at(-1).messages.filter((x) => x.role === 'tool').map((x) => x.content);

test('AP-6: every tool call passes the guard: writes only in the stage folder, no shell, no secret files, no private hosts, no key in a request', async () => {
  const roots = stageRoots();
  fs.writeFileSync(path.join(roots.desk, 'research.token'), 'nmr_x\n');
  const model = scripted([
    { calls: [
      call('Write', { file_path: path.join(roots.write, 'pkg-a.json'), content: '{"ok":true}' }),
      call('Write', { file_path: path.join(roots.desk, 'NEWSROOM.md'), content: 'changed' }),
      call('Bash', { command: 'cat /run/newsroom-secrets/research.token' }),
      call('Read', { file_path: path.join(roots.desk, 'research.token') }),
      call('Read', { file_path: path.join(os.homedir(), '.ssh', 'id_rsa') }),
      call('WebFetch', { url: 'http://169.254.169.254/latest/meta-data/', prompt: 'x' }),
      call('WebFetch', { url: `https://example.com/?q=${OC_KEY}`, prompt: 'x' }),
      call('WebFetch', { url: 'https://thenaijamirror.com/api/newsroom/v1/status', prompt: 'x' }),
      call('Read', { file_path: path.join(roots.desk, 'NEWSROOM.md') }),
    ] },
    { text: 'finished' },
  ]);
  const r = await runStage({ command: 'research', args: DATE, plugin, roots, model, secrets: [OC_KEY] });
  assert.equal(r.text, 'finished');
  const res = lastToolResults(model);
  assert.match(res[0], /^wrote /);
  assert.equal(fs.readFileSync(path.join(roots.write, 'pkg-a.json'), 'utf8'), '{"ok":true}');
  assert.match(res[1], /blocked this: the newsroom may only write inside this stage's folder/);
  assert.equal(fs.readFileSync(path.join(roots.desk, 'NEWSROOM.md'), 'utf8'), '# rules\n');
  assert.match(res[2], /the tool Bash is not allowed here/);
  assert.match(res[3], /off limits/);
  assert.match(res[4], /blocked this/);
  assert.match(res[5], /private network addresses are not allowed/);
  assert.match(res[6], /carries a secret value/);
  assert.match(res[7], /newsroom API is called only by the runner/);
  assert.match(res[8], /# rules/);
  assert.ok(!model.seen[0].tools.includes('Bash') && !model.seen[0].tools.includes('WebSearch'));
  assert.deepEqual(model.seen[0].tools, STAGE_TOOLS);
  assert.match(model.seen[0].messages[1].content, /Research stage/, 'the task is the command file with its arguments');
  assert.ok(model.seen[0].messages[1].content.includes(`The arguments are: \`${DATE}\``));
});

test('AP-6: an agent gets only its own tools and skills, and cannot start another agent; a verify stage reads only its own files', async () => {
  const roots = stageRoots();
  const sub = path.join(roots.desk, 'run', DATE, 'submitted');
  fs.mkdirSync(sub, { recursive: true });
  fs.writeFileSync(path.join(sub, 'pkg-c1.json'), '{"headline":"x"}');
  fs.writeFileSync(path.join(sub, 'pkg-c2.json'), '{"headline":"other"}');
  roots.read = [path.join(sub, 'pkg-c1.json')];
  const model = scripted([
    { calls: [call('Agent', { subagent_type: 'verifier', prompt: 'check c1' })] },
    // the verifier's own turns
    { calls: [call('Edit', { file_path: path.join(roots.write, 'v.json'), old_string: 'a', new_string: 'b' }), call('Agent', { subagent_type: 'reporter', prompt: 'x' }), call('Read', { file_path: path.join(sub, 'pkg-c1.json') }), call('Read', { file_path: path.join(sub, 'pkg-c2.json') })] },
    { text: 'verdict written' },
    { text: 'stage done' },
  ]);
  const r = await runStage({ command: 'verify', args: `${DATE} c1`, plugin, roots, model });
  assert.equal(r.text, 'stage done');
  const verifierTurn = model.seen[1];
  assert.deepEqual(verifierTurn.tools, ['WebFetch', 'Read', 'Write', 'Skill'], 'the verifier\'s own tools (agents/verifier.md), never Agent');
  assert.match(verifierTurn.messages[0].content, /You are the newsroom agent "verifier"/);
  assert.match(verifierTurn.messages[0].content, /Skill naija-mirror-newsroom:verification-protocol \(preloaded\)/);
  const res = verifierTurn.messages.length ? model.seen[2].messages.filter((x) => x.role === 'tool').map((x) => x.content) : [];
  assert.match(res[0], /the tool Edit is not allowed here/);
  assert.match(res[1], /the tool Agent is not allowed here/);
  assert.match(res[2], /headline/);
  assert.match(res[3], /this stage may only read its own files and the plugin/);
  assert.match(lastToolResults(model)[0], /Report of agent verifier:\nverdict written/);
});

test('AP-6: the stage stops at its budget and at its turn limit', async () => {
  const roots = stageRoots();
  const loop = () => ({ calls: [call('TodoWrite', { todos: [] })], usage: { input: 400, output: 200 } });
  const model = scripted(Array.from({ length: 50 }, loop));
  // About 4,700 tokens of instructions and tool descriptions go with every request: with 7,000 tokens a few turns run,
  // then the next request no longer fits what is left and is not sent (PR77-3).
  await assert.rejects(runStage({ command: 'research', args: DATE, plugin, roots, model, budget: { tokens: 7000, usd: null } }), /share of the token or money cap cannot fit another model request/);
  assert.ok(model.seen.length >= 2 && model.seen.length < 6, `${model.seen.length} requests`);
  const tiny = scripted(Array.from({ length: 50 }, loop));
  await assert.rejects(runStage({ command: 'research', args: DATE, plugin, roots, model: tiny, budget: { tokens: 1500, usd: null } }), /cannot fit another model request/);
  assert.equal(tiny.seen.length, 0, 'a first request larger than the whole share is never sent');
  // A server that counts more than the estimate (its own tokenizer) can pass the share by that difference in one
  // request; the check after the turn then stops the stage (the residual risk in AI-PROVIDERS.md).
  const after = scripted(Array.from({ length: 50 }, () => ({ calls: [call('TodoWrite', { todos: [] })], usage: { input: 40000, output: 200 } })));
  await assert.rejects(runStage({ command: 'research', args: DATE, plugin, roots, model: after, budget: { tokens: 40000, usd: null } }), /share of the token or money cap after 40200 tokens/);
  assert.equal(after.seen.length, 1);
  const priced = scripted(Array.from({ length: 50 }, loop));
  await assert.rejects(runStage({ command: 'research', args: DATE, plugin, roots, model: priced, budget: { tokens: null, usd: 0.001 }, prices: { input: 1, output: 1 } }), /cap/);
  await assert.rejects(runStage({ command: 'research', args: DATE, plugin, roots, model: scripted(Array.from({ length: 50 }, loop)), maxTurns: 3 }), /stopped after 3 turns without a final report/);
});

test('AP-6: helpers: secret detection, glob patterns, page text, front matter, conversation trimming', () => {
  assert.ok(carriesSecret({ url: `https://x.example/?k=${encodeURIComponent(OC_KEY)}` }, [OC_KEY]));
  assert.ok(carriesSecret({ q: encodeURIComponent(encodeURIComponent(OC_KEY)) }, [OC_KEY]));
  assert.ok(!carriesSecret({ q: 'oc-test' }, [OC_KEY]));
  assert.equal(gate('Read', { file_path: '/etc/passwd' }, { roots: { desk: '/d', plugin: '/p', write: '/w' }, cwd: '/d', allowed: ['Read'], checkFn: () => { throw new Error('boom'); } }), 'the tool call could not be checked, so it is blocked');
  assert.ok(globRegex('**/*.json').test('run/2026/work/pkg-a.json'));
  assert.ok(globRegex('*.md').test('NEWSROOM.md') && !globRegex('*.md').test('run/a.md'));
  assert.ok(globRegex('skills/{a,b}/SKILL.md').test('skills/b/SKILL.md'));
  const page = htmlToText('<html><head><title>Fuel &amp; prices</title><meta property="og:title" content="Fuel prices rise"></head><body><script>var x="<p>no</p>"</script><p>Prices rose by 1,500 naira.</p><div>Second&nbsp;line</div></body></html>');
  assert.equal(page.title, 'Fuel & prices');
  assert.equal(page.og, 'Fuel prices rise');
  assert.equal(page.text, 'Prices rose by 1,500 naira.\nSecond line');
  assert.deepEqual(frontMatter('---\nname: a\ntools: Read, Write\nskills:\n  - x\n  - y\n---\nbody').meta, { name: 'a', tools: 'Read, Write', skills: ['x', 'y'] });
  assert.deepEqual(loadAgent(plugin, 'naija-mirror-newsroom:reporter').tools, ['WebSearch', 'WebFetch', 'Read', 'Write', 'Edit', 'Skill']);
  assert.throws(() => loadCommand(plugin, '../hooks/guard', ''), /bad command name/);
  const msgs = [{ role: 'system', content: 's' }, { role: 'user', content: 'u' }, ...Array.from({ length: 10 }, () => ({ role: 'tool', content: 'x'.repeat(1000) }))];
  trim(msgs, 5000);
  assert.match(msgs[2].content, /shortened/);
  assert.equal(msgs.at(-1).content.length, 1000, 'the latest results stay whole');
});

test('AP-7: WebFetch connects only to public addresses and puts every redirect hop to the guard', async () => {
  for (const ip of ['127.0.0.1', '10.0.0.5', '172.17.0.1', '192.168.0.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '224.0.0.1']) assert.ok(privateAddress(ip), ip);
  for (const ip of ['8.8.8.8', '102.89.1.1', '192.0.78.9', '2606:4700::1111']) assert.ok(!privateAddress(ip), ip);
  const hops = [];
  const get = async (u) => { hops.push(u); return u.startsWith('https://news.example.com/a') ? { status: 302, headers: { location: 'http://10.1.2.3/admin' }, body: Buffer.alloc(0) } : { status: 200, headers: { 'content-type': 'text/html' }, body: Buffer.from('<title>T</title><p>Hello</p>') }; };
  const r = await webFetchTool({ url: 'https://news.example.com/a', prompt: 'x' }, { get });
  assert.match(r, /guard blocked this address \(http:\/\/10\.1\.2\.3\/admin\): private network/);
  assert.deepEqual(hops, ['https://news.example.com/a'], 'the private hop is never requested');
  const ok = await webFetchTool({ url: 'https://news.example.com/b', prompt: 'the headline' }, { get });
  assert.match(ok, /<title>: T/);
  assert.match(ok, /----- page text -----\nHello\n----- end of page text -----/);
  const pdf = await webFetchTool({ url: 'https://news.example.com/c' }, { get: async () => ({ status: 200, headers: { 'content-type': 'application/pdf' }, body: Buffer.alloc(1) }) });
  assert.match(pdf, /PDF file \(not supported\)/);
});

// ---------------------------------------------------------------------------------------------------------------
// Models (SIMULATION: fake endpoint and fake codex)

test('AP-8: the OpenAI-compatible client sends tools and the key, reads tool calls and usage, and names sign-in and quota problems', async () => {
  const sent = [];
  const reply = (status, body) => ({ status, ok: status < 400, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
  const answers = [reply(500, 'oops'), reply(200, { choices: [{ message: { role: 'assistant', content: null, tool_calls: [{ id: 't1', type: 'function', function: { name: 'Read', arguments: '{"file_path":"/d/NEWSROOM.md"}' } }] } }], usage: { prompt_tokens: 120, completion_tokens: 30 } })];
  const fetchFn = async (url, init) => { sent.push({ url, init }); return answers.shift(); };
  const m = openAiCompatible({ baseUrl: 'http://127.0.0.1:11434/v1/', model: 'qwen3:32b', key: OC_KEY, fetchFn, retryWaitsMs: [1] });
  const r = await m.turn({ messages: [{ role: 'user', content: 'hi' }], tools: [{ name: 'Read', description: 'd', parameters: { type: 'object', properties: {} } }] });
  assert.equal(sent.length, 2, 'a server error is tried again');
  assert.equal(sent[1].url, 'http://127.0.0.1:11434/v1/chat/completions');
  assert.equal(sent[1].init.headers.authorization, `Bearer ${OC_KEY}`);
  const body = JSON.parse(sent[1].init.body);
  assert.equal(body.model, 'qwen3:32b');
  assert.equal(body.tools[0].function.name, 'Read');
  assert.deepEqual(r.toolCalls, [{ id: 't1', name: 'Read', input: { file_path: '/d/NEWSROOM.md' } }]);
  assert.deepEqual(r.usage, { input: 120, output: 30 });
  const once = (status, body) => openAiCompatible({ baseUrl: 'http://x/v1', model: 'm', fetchFn: async () => reply(status, body), retryWaitsMs: [] });
  await assert.rejects(once(401, '{}').turn({ messages: [], tools: [] }), (e) => e instanceof ModelError && e.kind === 'sign-in');
  await assert.rejects(once(429, '{"error":{"code":"insufficient_quota"}}').turn({ messages: [], tools: [] }), (e) => e.kind === 'limit');
  await assert.rejects(once(200, 'not json').turn({ messages: [], tools: [] }), (e) => e.kind === 'provider');
});

test('AP-9: codex-cli runs with its own tools off and read-only; a turn in which Codex used a tool of its own is refused', async () => {
  const argv = codexArgv({ dir: '/tmp/e', schemaFile: '/tmp/s.json', outFile: '/tmp/o.json', model: 'gpt-x' });
  for (const f of CODEX_OWN_TOOLS_OFF) assert.ok(argv.join(' ').includes(`--disable ${f}`), f);
  assert.ok(argv.join(' ').includes('--sandbox read-only') && argv.includes('--ephemeral') && argv.includes('--ignore-user-config') && argv.includes('--ignore-rules'));
  const fake = (events, answer) => async (cmd, args) => {
    const out = args[args.indexOf('-o') + 1];
    if (answer) fs.writeFileSync(out, JSON.stringify(answer));
    return { code: 0, out: events.map((e) => JSON.stringify(e)).join('\n'), err: '' };
  };
  const good = codexModel({ run: fake([{ type: 'item.completed', item: { type: 'reasoning' } }, { type: 'turn.completed', usage: { input_tokens: 70, output_tokens: 7 } }], { final: false, text: '', tool_calls: [{ name: 'Read', input_json: '{"file_path":"/d/x"}' }] }) });
  const r = await good.turn({ messages: [{ role: 'user', content: 'task' }], tools: [] });
  assert.deepEqual(r.toolCalls.map((c) => [c.name, c.input]), [['Read', { file_path: '/d/x' }]]);
  assert.deepEqual(r.usage, { input: 70, output: 7 });
  const sneaky = codexModel({ run: fake([{ type: 'item.completed', item: { type: 'command_execution', command: 'cat ~/.ssh/id_rsa' } }], { final: true, text: 'x', tool_calls: [] }) });
  await assert.rejects(sneaky.turn({ messages: [], tools: [] }), /Codex used a tool of its own \(command_execution\)/);
  const signedOut = codexModel({ run: async () => ({ code: 1, out: JSON.stringify({ type: 'error', message: 'Not logged in. Run codex login' }), err: '' }) });
  await assert.rejects(signedOut.turn({ messages: [], tools: [] }), (e) => e.kind === 'sign-in');
});

// ---------------------------------------------------------------------------------------------------------------
// The stage's result, read by the runner as Claude's

test('AP-10: stage-agent prints one result the runner reads as Claude\'s: success is never a problem, errors raise the same alerts', async () => {
  const roots = stageRoots();
  const env = { NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible', NM_STAGE_TOKEN_BUDGET: '100000' };
  const outs = [];
  const print = (t) => outs.push(t);
  const code = await agentMain(['research', DATE], env, { model: scripted([{ text: 'a page said authentication_failed and usage limit reached' }]), print });
  assert.equal(code, 0);
  const res = JSON.parse(outs[0]);
  assert.equal(res.type, 'result');
  assert.equal(res.is_error, false);
  assert.deepEqual(res.usage, { input_tokens: 100, output_tokens: 50 });
  assert.ok(!testSignInProblem(outs[0], 0) && !testCreditProblem(outs[0], 0), 'the model\'s words are never read as the provider\'s (R2-24)');
  assert.equal(usageFromOutput(outs[0]).tokens, 150);
  const fail = (kind, msg) => ({ turn: async () => { throw new ModelError(kind, msg); } });
  outs.length = 0;
  assert.equal(await agentMain(['research', DATE], env, { model: fail('sign-in', 'Failed to authenticate with the model server (HTTP 401): the key was refused'), print }), 1);
  assert.ok(testSignInProblem(outs[0], 1));
  outs.length = 0;
  await agentMain(['research', DATE], env, { model: fail('limit', 'usage limit reached at the model server (HTTP 429)'), print });
  assert.ok(testCreditProblem(outs[0], 1));
  outs.length = 0;
  assert.equal(await agentMain(['research', DATE], { NM_PROVIDER: 'openai-compatible' }, { model: scripted([]), print }), 1);
  assert.match(JSON.parse(outs[0]).result, /did not give the stage its folders/);
});

test('AP-11: usage, caps and what is left', () => {
  const out = JSON.stringify({ type: 'result', is_error: false, usage: { input_tokens: 10, cache_read_input_tokens: 90, cache_creation_input_tokens: 5, output_tokens: 20 }, total_cost_usd: 0.12 });
  assert.deepEqual(usageFromOutput(out), { input: 105, output: 20, tokens: 125, usd: 0.12, reported: true, estimated: false });
  assert.deepEqual(usageFromOutput('crash'), { input: 0, output: 0, tokens: 0, usd: 0, reported: false, estimated: false });
  const caps = { run_tokens: 1000, day_tokens: 5000, run_usd: null, day_usd: 3 };
  assert.equal(capReached(caps, { ...emptyUsage(), tokens: 999 }, emptyUsage()), null);
  assert.match(capReached(caps, { ...emptyUsage(), tokens: 1000 }, emptyUsage()), /run's token cap/);
  assert.match(capReached(caps, emptyUsage(), { ...emptyUsage(), usd: 3.5 }), /day's money cap/);
  assert.equal(capReached({ run_tokens: null, day_tokens: null, run_usd: null, day_usd: null }, { ...emptyUsage(), usd: 99 }, emptyUsage()), null, 'a notional price is not spending without a money cap');
  assert.deepEqual(remaining(caps, { ...emptyUsage(), tokens: 400 }, { ...emptyUsage(), tokens: 4800, usd: 1 }), { tokens: 200, usd: 2 });
  const root = tmp('nm-ledger-');
  recordDay(root, DATE, 'main', 'openai-compatible', { input: 1, output: 2, tokens: 3, usd: 0 });
  const t = recordDay(root, DATE, 'africa', 'openai-compatible', { input: 4, output: 5, tokens: 9, usd: 0.5 });
  assert.equal(t.tokens, 12);
  const data = JSON.parse(fs.readFileSync(path.join(root, 'state', 'usage', `${DATE}.json`), 'utf8'));
  assert.equal(data.by_desk.africa.tokens, 9);
  assert.equal(data.by_provider['openai-compatible'].stages, 2);
});

// A real child process and a real HTTP exchange on 127.0.0.1 with a fake model server: the stage-agent program as the
// runner starts it. SIMULATION of the model; the loop, the guard, the files and the output are real.
test('AP-12: end to end: stage-agent.mjs against a fake OpenAI-compatible server writes only its own folder', async () => {
  const roots = stageRoots();
  const requests = [];
  const server = http.createServer((req, res) => {
    let body = '';
    req.on('data', (b) => { body += b; });
    req.on('end', () => {
      const j = JSON.parse(body);
      requests.push({ auth: req.headers.authorization, j });
      const n = requests.length;
      const msg = n === 1
        ? { role: 'assistant', content: null, tool_calls: [
          { id: 'w1', type: 'function', function: { name: 'Write', arguments: JSON.stringify({ file_path: path.join(roots.write, 'research-summary.md'), content: '# Summary\n' }) } },
          { id: 'w2', type: 'function', function: { name: 'Write', arguments: JSON.stringify({ file_path: path.join(roots.desk, 'evil.md'), content: 'x' }) } },
        ] }
        : { role: 'assistant', content: 'Research finished.' };
      res.setHeader('content-type', 'application/json');
      res.end(JSON.stringify({ choices: [{ message: msg }], usage: { prompt_tokens: 1000, completion_tokens: 100 } }));
    });
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const port = server.address().port;
  try {
    const env = { ...cleanEnv(), NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible', NM_PROVIDER_BASE_URL: `http://127.0.0.1:${port}/v1`, NM_PROVIDER_MODEL: 'fake-model', NM_OPENAI_COMPATIBLE_KEY: OC_KEY, NM_STAGE_TOKEN_BUDGET: '50000' };
    const out = await new Promise((resolve) => {
      const c = spawn(process.execPath, [AGENT_JS, 'research', DATE], { env, stdio: ['ignore', 'pipe', 'pipe'] });
      let o = '';
      c.stdout.on('data', (b) => { o += b; });
      c.stderr.on('data', (b) => { o += b; });
      c.on('close', (code) => resolve({ code, o }));
    });
    assert.equal(out.code, 0, out.o);
    const res = JSON.parse(out.o.trim());
    assert.equal(res.result, 'Research finished.');
    assert.deepEqual(res.usage, { input_tokens: 2000, output_tokens: 200 });
    assert.deepEqual(res.tools, { Write: 2 });
    assert.equal(fs.readFileSync(path.join(roots.write, 'research-summary.md'), 'utf8'), '# Summary\n');
    assert.ok(!fs.existsSync(path.join(roots.desk, 'evil.md')), 'the guard refused the write outside the stage folder');
    assert.equal(requests[0].auth, `Bearer ${OC_KEY}`);
    assert.equal(requests[0].j.model, 'fake-model');
    assert.ok(!requests[0].j.tools.some((t) => ['Bash', 'WebSearch', 'PowerShell'].includes(t.function.name)));
    const toolMsgs = requests[1].j.messages.filter((m) => m.role === 'tool');
    assert.match(toolMsgs[1].content, /may only write inside this stage's folder/);
  } finally { server.close(); }
});

// ---------------------------------------------------------------------------------------------------------------
// Fixes from the security review of 2026-12-14 (SIMULATION: fake model and scripted children, as above)

test('AP-13: Glob and Grep never list or open a file the stage could not Read (.env, .git, token and credential files, beat desks)', () => {
  const roots = stageRoots();
  const run = path.join(roots.desk, 'run', DATE);
  fs.writeFileSync(path.join(run, 'notes.md'), 'NEEDLE in a note\n');
  fs.writeFileSync(path.join(run, '.env'), 'NEEDLE=secret\n');
  fs.writeFileSync(path.join(run, 'research.token'), 'NEEDLE nmr_x\n');
  fs.writeFileSync(path.join(run, 'aws-credentials.txt'), 'NEEDLE\n');
  fs.mkdirSync(path.join(run, '.git'), { recursive: true });
  fs.writeFileSync(path.join(run, '.git', 'config'), 'NEEDLE\n');
  fs.mkdirSync(path.join(roots.desk, 'beats', 'sport'), { recursive: true });
  fs.writeFileSync(path.join(roots.desk, 'beats', 'sport', 'NEWSROOM.md'), 'NEEDLE\n');
  const cwd = roots.desk;
  const grep = grepTool({ pattern: 'NEEDLE', path: run }, { cwd, roots });
  assert.equal(grep, path.join(run, 'notes.md'));
  const content = grepTool({ pattern: 'NEEDLE', path: run, output_mode: 'content' }, { cwd, roots });
  assert.doesNotMatch(content, /secret|nmr_x|\.git/);
  const one = grepTool({ pattern: 'NEEDLE', path: path.join(run, '.env') }, { cwd, roots });
  assert.match(one, /no matches/);
  const glob = globTool({ pattern: '**/*', path: roots.desk }, { cwd, roots }).split('\n');
  assert.ok(glob.includes(path.join(run, 'notes.md')));
  assert.ok(glob.includes(path.join(roots.desk, 'NEWSROOM.md')));
  for (const bad of ['.env', 'research.token', 'aws-credentials.txt', 'config', path.join('beats', 'sport')]) assert.ok(!glob.some((f) => f.includes(bad)), `${bad} is not listed`);
  assert.equal(globTool({ pattern: path.join(run, '.env').replace(/\\/g, '/') }, { cwd, roots }), 'no files found');
  assert.equal(globTool({ pattern: '**/*' }, { cwd, roots: null }), 'no files found', 'no roots: nothing is listed (fail closed)');
  const throws = () => { throw new Error('broken'); };
  assert.match(grepTool({ pattern: 'NEEDLE', path: run }, { cwd, roots, checkFn: throws }), /no matches/, 'a check that throws lists nothing');
});

test('AP-14: Grep refuses patterns that can take exponential time, caps the line it scans and stops after its time limit', () => {
  for (const p of ['(a+)+$', '(x*)*y', '(\\w+\\s?)*$', '(a|b{2,})+', '(.)\\1', '(?<q>a)\\k<q>', 'a'.repeat(301)]) assert.ok(slowPattern(p), p);
  for (const p of ['status:\\s*published', '^## ', 'c[0-9]+', '(foo|bar)+', 'url":\\s*"https?://[^"]+']) assert.equal(slowPattern(p), null, p);
  const roots = stageRoots();
  const run = path.join(roots.desk, 'run', DATE);
  assert.match(grepTool({ pattern: '(a+)+$', path: run }, { cwd: roots.desk, roots }), /pattern refused/);
  fs.writeFileSync(path.join(run, 'long.txt'), 'x'.repeat(5000) + 'TAIL\n');
  assert.match(grepTool({ pattern: 'TAIL', path: run }, { cwd: roots.desk, roots }), /no matches/, 'only the first 4,000 characters of a line are searched');
  for (let i = 0; i < 3; i++) fs.writeFileSync(path.join(run, `f${i}.txt`), 'hit\n');
  let t = 0;
  const late = grepTool({ pattern: 'hit', path: run }, { cwd: roots.desk, roots, now: () => (t += 6000) });
  assert.match(late, /stopped after 10 seconds/);
});

test('AP-15: page text is read in linear time: a crafted page of unclosed tags and comments costs milliseconds; normal pages read as before', () => {
  const evil = ['<script'.repeat(60000), '<!--'.repeat(60000), '<title'.repeat(60000), '<meta property="og:title" '.repeat(20000), '<<<<'.repeat(80000), '&' + 'a'.repeat(200000)].join('x>');
  const started = Date.now();
  const r = htmlToText(evil);
  assert.ok(Date.now() - started < 2000, `took ${Date.now() - started} ms`);
  assert.equal(typeof r.text, 'string');
  const page = '<!doctype html><html><HEAD><Title>Senate passes &amp; signs bill</Title><meta content="Senate bill" property="og:title"><style>p{}</style></HEAD>'
    + '<body><header>Menu</header><script>alert(1)</script><h1>Senate passes bill</h1><p>The Senate on Tuesday&nbsp;passed it.<br>Second line.</p><!-- hidden --><svg><text>no</text></svg><p>Last.</p></body></html>';
  const v = htmlToText(page);
  assert.equal(v.title, 'Senate passes & signs bill');
  assert.equal(v.og, 'Senate bill');
  assert.equal(v.text, 'Menu\nSenate passes bill\nThe Senate on Tuesday passed it.\nSecond line.\nLast.');
  assert.doesNotMatch(v.text, /alert|hidden|no$|p\{\}/m);
  assert.equal(htmlToText('<p>Shown</p><script>never closed ... secret').text, 'Shown', 'what follows an unclosed script is not visible text');
});

test('AP-16: more private and wrapped IPv6 forms are refused; the model connection never follows a redirect', async () => {
  for (const ip of ['::7f00:1', '::127.0.0.1', 'fec0::1', 'feff::1', '2002:7f00:1::1', '2001:0:4136:e378::1', '2001::1']) assert.ok(privateAddress(ip), ip);
  for (const ip of ['2a00:1450:4009:81f::200e', '2606:4700::6810:84e5', '8.8.8.8', '2001:4860:4860::8888']) assert.ok(!privateAddress(ip), ip);
  let init;
  const m = openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn: async (u, i) => { init = i; return { status: 200, ok: true, text: async () => JSON.stringify({ choices: [{ message: { role: 'assistant', content: 'hi' } }] }) }; }, retryWaitsMs: [] });
  const r = await m.turn({ messages: [{ role: 'user', content: 'x' }], tools: [] });
  assert.equal(init.redirect, 'error');
  assert.equal(r.usage, null, 'a server that gives no counts is not taken as zero');
});

test('AP-17: a turn without token counts is estimated, never free; the stage reports it', async () => {
  const roots = stageRoots();
  const model = { turn: async () => ({ text: 'x'.repeat(4000), toolCalls: [], usage: null }) };
  const r = await runStage({ command: 'research', args: DATE, plugin, roots, model });
  assert.ok(r.usage.estimated);
  assert.ok(r.usage.output >= 1000 && r.usage.input > 100, JSON.stringify(r.usage));
  assert.deepEqual(estimateUsage([{ role: 'user', content: 'abcd' }], { text: 'abcdefgh', toolCalls: [] }), { input: estimateTokens([{ role: 'user', content: 'abcd' }]), output: estimateTokens('abcdefgh') + estimateTokens([]) });
  const printed = [];
  await agentMain(['research', DATE], { NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible' }, { model, print: (t) => printed.push(t) });
  const out = JSON.parse(printed.join(''));
  assert.equal(out.usage_estimated, true);
  assert.ok(out.usage.output_tokens >= 1000);
});

test('AP-18: a stage that reports no usage (stopped, crashed, timed out) is charged its whole share, so the cap still holds', async () => {
  const s = setup({ providers: { ...LOCAL_OC, caps: { run_tokens: 3000, day_tokens: 100000 } } });
  const { exec, calls } = fakeExec({ lists: { 'to-verify': 'c1\n' }, stageOut: (n) => (n === 0 ? { code: 137, out: 'Killed\n' } : null) });
  const r = await runDesk({ ...s, exec });
  const stages = calls.filter((c) => c.kind === 'stage');
  assert.equal(stages.length, 1, 'the killed research stage used the whole run share; nothing else starts');
  assert.ok(r.problems.some((p) => /token cap is reached/.test(p)), r.problems.join('\n'));
  assert.equal(readDay(s.dataRoot, DATE).usage.tokens, 3000);
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /usage of stage research: 3000 tokens \(the stage reported no usage, so its whole share of the caps was counted\)/);
});

test('AP-18: a usage record that cannot be read starts no AI stage (the same on Linux and Windows)', async () => {
  const s = setup({ providers: LOCAL_OC });
  const usageDir = path.join(s.dataRoot, 'state', 'usage');
  fs.mkdirSync(path.dirname(usageDir), { recursive: true });
  fs.writeFileSync(usageDir, 'not a folder');
  const { exec, calls } = fakeExec();
  const r = await runDesk({ ...s, exec });
  assert.notEqual(r.exit, 0);
  assert.equal(calls.filter((c) => c.kind === 'stage').length, 0, 'an unknown day total is not under the cap');
  assert.ok(r.problems.some((p) => /usage record cannot be read \(.*is not a folder\)/.test(p)), r.problems.join('\n'));
  assert.deepEqual(readDay(s.dataRoot, DATE).usage, null);
});

test('AP-18: a usage record that cannot be written after a stage stops the run before any further AI stage, with the folder taken back', async () => {
  const s = setup({ providers: LOCAL_OC });
  const usageDir = path.join(s.dataRoot, 'state', 'usage');
  // The record breaks while the first stage runs: the check before it passed, the write after it fails.
  const { exec, calls } = fakeExec({ stageOut: (n) => {
    if (n === 0) { fs.mkdirSync(path.dirname(usageDir), { recursive: true }); fs.writeFileSync(usageDir, 'not a folder'); }
    return null;
  } });
  const r = await runDesk({ ...s, exec });
  assert.notEqual(r.exit, 0);
  assert.equal(calls.filter((c) => c.kind === 'stage').length, 1);
  assert.ok(r.problems.some((p) => /usage record could not be written/.test(p)), r.problems.join('\n'));
  assert.ok(!r.problems.some((p) => /could not be taken back|still open/.test(p)), 'the folder was taken back before the usage was written');
});

// Review of PR 77 (Codex review bot, 2026-12-14)

test('AP-19: Glob and Grep inside a real stage find the files the stage may read (the loop gives them the stage roots)', async () => {
  const roots = stageRoots();
  fs.writeFileSync(path.join(roots.write, 'pkg-a.json'), '{"headline":"NEEDLE"}');
  fs.writeFileSync(path.join(roots.write, '.env'), 'NEEDLE=secret');
  const model = scripted([
    { calls: [call('Glob', { pattern: '**/*.json', path: roots.write }), call('Grep', { pattern: 'NEEDLE', path: roots.write, output_mode: 'content' })] },
    { text: 'finished' },
  ]);
  const r = await runStage({ command: 'research', args: DATE, plugin, roots, model });
  assert.equal(r.text, 'finished');
  const [glob, grep] = lastToolResults(model);
  assert.equal(glob, path.join(roots.write, 'pkg-a.json'));
  assert.equal(grep, `${path.join(roots.write, 'pkg-a.json')}:1:{"headline":"NEEDLE"}`);
  assert.doesNotMatch(grep, /secret/);
});

test('AP-19: a request whose use is unknown (provider error, or a retried request that got no answer) makes the stage report incomplete counts, and the runner charges its whole share', async () => {
  const roots = stageRoots();
  // A first request that is lost (time limit), then an answer: the answer's counts are known, the lost one's are not.
  let n = 0;
  const fetchFn = async () => { if (n++ === 0) throw Object.assign(new Error('timeout'), { name: 'TimeoutError' }); return { status: 200, ok: true, text: async () => JSON.stringify({ choices: [{ message: { role: 'assistant', content: 'done' } }], usage: { prompt_tokens: 50, completion_tokens: 5 } }) }; };
  const retried = openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn, retryWaitsMs: [1] });
  const r1 = await runStage({ command: 'research', args: DATE, plugin, roots, model: retried });
  assert.equal(r1.usage.incomplete, true);
  assert.equal(r1.usage.tokens, 55);
  // A provider error on the first turn: the stage prints its (zero) counts marked incomplete.
  const failing = { turn: async () => { throw new ModelError('provider', 'the model server did not answer (time limit)', { uncertain: true }); } };
  const printed = [];
  await agentMain(['research', DATE], { NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible' }, { model: failing, print: (t) => printed.push(t) });
  const out = printed.join('');
  assert.equal(JSON.parse(out).usage_incomplete, true);
  assert.equal(usageFromOutput(out).reported, false);
  // Through the runner: the failed stage is charged the whole run share (3,000), so nothing else starts.
  const s = setup({ providers: { ...LOCAL_OC, caps: { run_tokens: 3000, day_tokens: 100000 } } });
  const { exec, calls } = fakeExec({ stageOut: (k) => (k === 0 ? { code: 1, out: JSON.stringify({ type: 'result', subtype: 'error_provider', is_error: true, result: 'the model server did not answer (time limit)', usage: { input_tokens: 10, output_tokens: 0 }, total_cost_usd: 0, usage_incomplete: true }) } : null) });
  const r = await runDesk({ ...s, exec });
  assert.equal(calls.filter((c) => c.kind === 'stage').length, 1);
  assert.equal(readDay(s.dataRoot, DATE).usage.tokens, 3000);
  assert.ok(r.problems.some((p) => /token cap is reached/.test(p)), r.problems.join('\n'));
  const log = fs.readFileSync(path.join(s.dataRoot, 'desks', 'main', 'newsroom-runs.log'), 'utf8');
  assert.match(log, /usage of stage research: 3000 tokens \(the stage's counts were incomplete, so its whole share of the caps was counted\)/);
});

// Review of PR 77 (GPT-6-Astra, forwarded 2026-12-15)

test('AP-20: a stage that runs out of turns with work still pending fails (error_max_turns, exit 1); an agent that runs out tells its stage', async () => {
  const roots = stageRoots();
  const busy = () => ({ calls: [call('TodoWrite', { todos: [] })] });
  const printed = [];
  const code = await agentMain(['research', DATE], { NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible', NM_PROVIDER_MAX_TURNS: '2' }, { model: scripted(Array.from({ length: 10 }, busy)), print: (t) => printed.push(t) });
  const out = JSON.parse(printed.join(''));
  assert.equal(code, 1);
  assert.equal(out.subtype, 'error_max_turns');
  assert.equal(out.is_error, true);
  assert.match(out.result, /stopped after 2 turns without a final report/);
  assert.equal(usageFromOutput(printed.join('')).reported, true, 'its counts are complete: every turn answered');
  // An agent (depth 1) that runs out: the stage is told the agent's work is unfinished, and goes on.
  const turns = [{ calls: [call('Agent', { subagent_type: 'reporter', prompt: 'report' })] }, busy(), busy(), { text: 'stage finished' }];
  const model = scripted(turns);
  const r = await runStage({ command: 'research', args: DATE, plugin, roots, model, maxTurns: 2 });
  assert.equal(r.text, 'stage finished');
  assert.match(lastToolResults(model)[0], /agent reporter stopped after 2 turns without a final report: its work is unfinished/i);
});

test('AP-21: token counts must be whole and not negative; a server that sends anything else is estimated, never subtracted', async () => {
  const reply = (usage) => async () => ({ status: 200, ok: true, text: async () => JSON.stringify({ choices: [{ message: { role: 'assistant', content: 'x' } }], usage }) });
  const turn = (usage) => openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn: reply(usage), retryWaitsMs: [] }).turn({ messages: [], tools: [] });
  assert.deepEqual((await turn({ prompt_tokens: 100, completion_tokens: 20 })).usage, { input: 100, output: 20 });
  assert.deepEqual((await turn({ prompt_tokens: 100, completion_tokens: 0 })).usage, { input: 100, output: 0 });
  for (const bad of [{ prompt_tokens: 100, completion_tokens: -200 }, { prompt_tokens: 100 }, { prompt_tokens: 100, completion_tokens: 'lots' }, { prompt_tokens: 100.5, completion_tokens: 2 }, { prompt_tokens: -5, completion_tokens: 2 }, { prompt_tokens: 100, completion_tokens: 1e300 }]) {
    assert.equal((await turn(bad)).usage, null, JSON.stringify(bad));
  }
  // Codex: a negative count is not taken either.
  const fakeRun = (events) => async (cmd, argv) => {
    const outFile = argv[argv.indexOf('-o') + 1];
    fs.writeFileSync(outFile, JSON.stringify({ final: true, text: 'done', tool_calls: [] }));
    return { code: 0, out: events.map((e) => JSON.stringify(e)).join('\n'), err: '' };
  };
  const neg = await codexModel({ run: fakeRun([{ type: 'turn.completed', usage: { input_tokens: 100, output_tokens: -200 } }]) }).turn({ messages: [{ role: 'user', content: 'x' }], tools: [] });
  assert.equal(neg.usage, null);
  // The loop also refuses a model's counts that are not whole and non-negative, and estimates the turn instead.
  const roots = stageRoots();
  const r = await runStage({ command: 'research', args: DATE, plugin, roots, model: { turn: async () => ({ text: 'x'.repeat(400), toolCalls: [], usage: { input: 100, output: -200 } }) } });
  assert.equal(r.usage.estimated, true);
  assert.ok(r.usage.tokens >= 100 && r.usage.output >= 0, JSON.stringify(r.usage));
});

// Full Claude review of PR 77 with an adversarial verifier (forwarded 2026-12-15): PR77-3, -4, -6, -7

test('AP-22 (PR77-3): each model request is limited to what is left of the stage share: max_tokens is sent, and a request too large to fit is not sent', async () => {
  const roots = stageRoots();
  const seen = [];
  const model = { turn: async ({ maxTokens }) => { seen.push(maxTokens); return { text: 'done', toolCalls: [], usage: { input: 100, output: 10 } }; } };
  await runStage({ command: 'research', args: DATE, plugin, roots, model, budget: { tokens: 30000, usd: null } });
  assert.ok(Number.isInteger(seen[0]) && seen[0] > 0 && seen[0] < 30000, `max output ${seen[0]}`);
  // Money: $1 left at $2.50 / $10 per million: at most about 100,000 output tokens, less what the input costs.
  const usdSeen = [];
  await runStage({ command: 'research', args: DATE, plugin, roots, model: { turn: async ({ maxTokens }) => { usdSeen.push(maxTokens); return { text: 'done', toolCalls: [], usage: { input: 100, output: 10 } }; } }, budget: { tokens: null, usd: 1 }, prices: { input: 2.5, output: 10 } });
  assert.ok(usdSeen[0] > 0 && usdSeen[0] <= 100000, `max output ${usdSeen[0]}`);
  // No caps: no limit is sent (the Claude-like default for a local model with no money cap is not changed).
  const free = [];
  await runStage({ command: 'research', args: DATE, plugin, roots, model: { turn: async ({ maxTokens }) => { free.push(maxTokens); return { text: 'done', toolCalls: [], usage: { input: 1, output: 1 } }; } } });
  assert.equal(free[0], undefined);
  // A tool result too large for what is left: the next request is refused before it is sent.
  fs.writeFileSync(path.join(roots.write, 'big.txt'), Array.from({ length: 1500 }, () => 'x'.repeat(100)).join('\n'));
  let calls = 0;
  const greedy = { turn: async () => { calls++; return { text: '', toolCalls: [call('Read', { file_path: path.join(roots.write, 'big.txt') })], usage: { input: 100, output: 10 } }; } };
  await assert.rejects(runStage({ command: 'research', args: DATE, plugin, roots, model: greedy, budget: { tokens: 20000, usd: null } }), /cannot fit another model request/);
  assert.equal(calls, 1, 'the oversized second request was never sent');
  // The client sends the limit under the name the server wants.
  const bodies = [];
  const fetchFn = async (u, init) => { bodies.push(JSON.parse(init.body)); return { status: 200, ok: true, text: async () => JSON.stringify({ choices: [{ message: { role: 'assistant', content: 'x' } }], usage: { prompt_tokens: 1, completion_tokens: 1 } }) }; };
  await openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn, retryWaitsMs: [] }).turn({ messages: [], tools: [], maxTokens: 1234 });
  await openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn, retryWaitsMs: [], maxTokensParam: 'max_completion_tokens' }).turn({ messages: [], tools: [], maxTokens: 99 });
  await openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn, retryWaitsMs: [] }).turn({ messages: [], tools: [] });
  assert.equal(bodies[0].max_tokens, 1234);
  assert.equal(bodies[1].max_completion_tokens, 99);
  assert.equal(bodies[1].max_tokens, undefined);
  assert.equal(bodies[2].max_tokens, undefined);
  assert.deepEqual(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_tokens_param: 'max_completion_tokens' } }).errors, []);
  assert.match(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_tokens_param: 'limit' } }).errors.join(' '), /max_tokens_param/);
  const inv = makeProvider(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_tokens_param: 'max_completion_tokens' } }).config, { plugin, settings: 's', nodeCmd: 'node' }).invocation({ command: 'research', args: DATE, budget: { tokens: 100, usd: null } });
  assert.equal(inv.env.NM_PROVIDER_MAX_TOKENS_PARAM, 'max_completion_tokens');
});

test('AP-23 (PR77-4): the provider key can never be a newsroom key or the Claude token', async () => {
  const remote = { ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, base_url: 'https://models.example.com/v1', billing: 'metered', price_usd_per_million_tokens: { input: 1, output: 1 } }, caps: { run_tokens: 1e6, day_tokens: 2e6, run_usd: 1, day_usd: 2 } };
  for (const f of ['publish.token', 'research.token', 'verify.token', 'claude_oauth_token', 'openai.txt', 'x.token.key.token', '.key']) {
    assert.match(validateProviderConfig({ ...remote, openai_compatible: { ...remote.openai_compatible, key_file: f } }).errors.join(' '), /key_file/, f);
  }
  for (const f of ['openai_compatible.key', 'ollama.key', 'my-service_2.key']) assert.deepEqual(validateProviderConfig({ ...remote, openai_compatible: { ...remote.openai_compatible, key_file: f } }).errors, [], f);
  // A key file that holds a newsroom key is refused, whatever its name, and the run starts nothing.
  const s = setup({ providers: { ...remote, openai_compatible: { ...remote.openai_compatible, key_file: 'other.key' } }, secrets: { claude: false, extra: { 'other.key': KEYS.publish } } });
  const f1 = fakeExec();
  const r1 = await runDesk({ ...s, exec: f1.exec });
  assert.equal(f1.calls.filter((c) => c.kind === 'stage').length, 0);
  assert.ok(r1.problems.some((p) => /newsroom key/.test(p)), r1.problems.join('\n'));
  // ... also a newsroom key without the nmr_ prefix, recognised by its value.
  const plain = 'abcdefghijklmnopqrstuvwxyz0123';
  const s2 = setup({ providers: { ...remote, openai_compatible: { ...remote.openai_compatible, key_file: 'other.key' } }, secrets: { claude: false, extra: { 'other.key': plain } } });
  const rt = path.join(s2.secretsDir, 'research.token');
  fs.chmodSync(rt, 0o600); fs.writeFileSync(rt, plain + '\n'); fs.chmodSync(rt, 0o400);
  const f2 = fakeExec();
  const r2 = await runDesk({ ...s2, exec: f2.exec });
  assert.equal(f2.calls.filter((c) => c.kind === 'stage').length, 0);
  assert.ok(r2.problems.some((p) => /newsroom key/.test(p)), r2.problems.join('\n'));
  // The environment route too.
  const p = makeProvider(validateProviderConfig(remote).config, { plugin, settings: 's', nodeCmd: 'node' });
  assert.throws(() => p.credential({ secret: () => null }, { NM_OPENAI_COMPATIBLE_KEY: KEYS.verify }), /newsroom key/);
  assert.throws(() => p.credential({ secret: () => null }, { NM_OPENAI_COMPATIBLE_KEY: CLAUDE_TOKEN }), /Anthropic key/);
});

test('AP-24 (PR77-6): WebFetch refuses an address written as a private or reserved IP number before connecting', async () => {
  let got = 0;
  const get = async () => { got++; return { status: 200, headers: { 'content-type': 'text/plain' }, body: Buffer.from('x') }; };
  for (const u of ['http://198.18.0.1/', 'https://198.19.255.1/x', 'http://192.0.0.8/', 'http://224.0.0.1/', 'http://240.0.0.1/', 'http://0.1.2.3/', 'http://203.0.113.5/']) {
    assert.match(await webFetchTool({ url: u, prompt: 'x' }, { get }), /blocked|private or reserved/, u);
  }
  assert.equal(got, 0, 'no connection was attempted');
  assert.match(await webFetchTool({ url: 'https://8.8.8.8/', prompt: 'x' }, { get }), /page text/);
  // A redirect to such an address is refused too.
  const hop = async (url) => (url.includes('example.com') ? { status: 302, headers: { location: 'http://198.18.0.1/' }, body: Buffer.alloc(0) } : get());
  got = 0;
  assert.match(await webFetchTool({ url: 'https://example.com/', prompt: 'x' }, { get: hop }), /private or reserved/);
  assert.equal(got, 0);
});

test('AP-25 (PR77-7): an unknown setting inside openai_compatible or codex_cli is refused (typos are not ignored)', () => {
  const e1 = validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_turn: 10 } }).errors.join(' ');
  assert.match(e1, /unknown setting "openai_compatible.max_turn"/);
  assert.match(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, extra_headers: { a: 'b' } } }).errors.join(' '), /openai_compatible.extra_headers/);
  assert.match(validateProviderConfig({ provider: 'codex-cli', codex_cli: { enable: true } }).errors.join(' '), /unknown setting "codex_cli.enable"/);
  assert.deepEqual(validateProviderConfig(LOCAL_OC).errors, []);
});

// Round 3 of the review of PR 77 (adversarial verifier, forwarded 2026-12-15): R3-1 to R3-5

const answer = (status, body) => ({ status, ok: status < 400, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
const okAnswer = () => answer(200, { choices: [{ message: { role: 'assistant', content: 'done' } }], usage: { prompt_tokens: 10, completion_tokens: 2 } });
const timeout = () => { throw Object.assign(new Error('timeout'), { name: 'TimeoutError' }); };
const seq = (...steps) => { let i = 0; return async () => { const st = steps[Math.min(i++, steps.length - 1)]; return st(); }; };
const ocTurn = (fetchFn) => openAiCompatible({ baseUrl: 'http://127.0.0.1:1/v1', model: 'm', fetchFn, retryWaitsMs: [1, 1] }).turn({ messages: [{ role: 'user', content: 'x' }], tools: [] });

test('AP-26 (R3-1): the output limit sent is capped (max_output_tokens, default 8192); an answered 4xx is not uncertain use', async () => {
  const roots = stageRoots();
  const seen = [];
  const model = { turn: async ({ maxTokens }) => { seen.push(maxTokens); return { text: 'done', toolCalls: [], usage: { input: 10, output: 2 } }; } };
  await runStage({ command: 'research', args: DATE, plugin, roots, model, budget: { tokens: 2e6, usd: null }, maxOutput: 8192 });
  assert.equal(seen[0], 8192);
  const env = { NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible', NM_STAGE_TOKEN_BUDGET: '2000000' };
  await agentMain(['research', DATE], env, { model, print: () => {} });
  assert.equal(seen[1], 8192, 'the default when the runner gives none');
  await agentMain(['research', DATE], { ...env, NM_PROVIDER_MAX_OUTPUT_TOKENS: '4000' }, { model, print: () => {} });
  assert.equal(seen[2], 4000);
  await agentMain(['research', DATE], { ...env, NM_STAGE_TOKEN_BUDGET: '7000' }, { model, print: () => {} });
  assert.ok(seen[3] < 7000 && seen[3] > 0, 'a smaller share still wins');
  assert.equal(validateProviderConfig(LOCAL_OC).config.openai_compatible.max_output_tokens, 8192);
  assert.match(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_output_tokens: 0 } }).errors.join(' '), /max_output_tokens/);
  const inv = makeProvider(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_output_tokens: 16000 } }).config, { plugin, settings: 's', nodeCmd: 'node' }).invocation({ command: 'research', args: DATE, budget: { tokens: 100, usd: null } });
  assert.equal(inv.env.NM_PROVIDER_MAX_OUTPUT_TOKENS, '16000');
  // A 400 the server answered (nothing generated): a plain provider failure, not uncertain use.
  await assert.rejects(ocTurn(seq(() => answer(400, '{"error":"max_tokens too large"}'))), (e) => e instanceof ModelError && e.kind === 'provider' && e.uncertain === false);
  const printed = [];
  await agentMain(['research', DATE], env, { model: { turn: () => ocTurn(seq(() => answer(400, '{}'))) }, print: (t) => printed.push(t) });
  const out = JSON.parse(printed.join(''));
  assert.equal(out.subtype, 'error_provider');
  assert.equal(out.usage_incomplete, undefined);
  assert.equal(usageFromOutput(printed.join('')).reported, true);
});

test('AP-27 (R3-2): a lost or 5xx attempt makes the use uncertain whatever the request ends in (limit, sign-in, success); a refused 429 does not', async () => {
  await assert.rejects(ocTurn(seq(timeout, () => answer(402, '{}'))), (e) => e.kind === 'limit' && e.uncertain === true);
  await assert.rejects(ocTurn(seq(timeout, () => answer(401, '{}'))), (e) => e.kind === 'sign-in' && e.uncertain === true);
  await assert.rejects(ocTurn(seq(() => answer(402, '{}'))), (e) => e.kind === 'limit' && e.uncertain === false);
  await assert.rejects(ocTurn(seq(() => answer(500, 'x'), () => answer(502, 'x'), () => answer(504, 'x'))), (e) => e.kind === 'provider' && e.uncertain === true);
  assert.equal((await ocTurn(seq(() => answer(502, 'bad gateway'), okAnswer))).uncertainAttempts, 1);
  assert.equal((await ocTurn(seq(() => answer(429, 'slow down'), okAnswer))).uncertainAttempts, 0);
  const roots = stageRoots();
  const env = { NM_DESK: roots.desk, NM_PLUGIN_ROOT: plugin, NM_WRITE_ROOT: roots.write, NM_PROVIDER: 'openai-compatible' };
  const printed = [];
  await agentMain(['research', DATE], env, { model: { turn: () => ocTurn(seq(timeout, () => answer(402, '{}'))) }, print: (t) => printed.push(t) });
  const out = JSON.parse(printed.join(''));
  assert.equal(out.subtype, 'error_limit');
  assert.equal(out.usage_incomplete, true);
  assert.equal(usageFromOutput(printed.join('')).reported, false, 'the runner charges the whole share');
  const r = await runStage({ command: 'research', args: DATE, plugin, roots, model: { turn: () => ocTurn(seq(() => answer(504, 'x'), okAnswer)) } });
  assert.equal(r.usage.incomplete, true);
});

test('AP-28 (R3-3): the request estimate counts the tools and UTF-8 bytes (non-Latin text is about a token a character)', async () => {
  assert.equal(estimateTokens('abc'), 1);
  assert.ok(estimateTokens('漢'.repeat(3000)) >= 3000, 'CJK');
  assert.ok(estimateTokens('é'.repeat(3000)) >= 2000, 'accented Latin');
  const roots = stageRoots();
  let got;
  const model = { turn: async ({ messages, tools, maxTokens }) => { got = JSON.parse(JSON.stringify({ messages, tools, maxTokens })); return { text: 'done', toolCalls: [], usage: { input: 1, output: 1 } }; } };
  await runStage({ command: 'research', args: DATE, plugin, roots, model, budget: { tokens: 50000, usd: null } });
  assert.equal(got.maxTokens, 50000 - estimateTokens(got.messages) - estimateTokens(got.tools));
  assert.ok(estimateTokens(got.tools) > 800, 'the tool descriptions are counted');
});

test('AP-29 (R3-4): a usage record below any plain file up to the data folder cannot be read, on Linux and Windows alike', async () => {
  const s = setup({ providers: LOCAL_OC });
  fs.writeFileSync(path.join(s.dataRoot, 'state'), 'not a folder');
  assert.match(readDay(s.dataRoot, DATE).problem, /usage record cannot be read \(.*state is not a folder\)/);
  assert.equal(readDay(s.dataRoot, DATE).usage, null);
  // The runner itself stops even earlier in this case, cleanly: it cannot make its lock folder state/locks (SR-8b).
  const f = fakeExec();
  const r = await runDesk({ ...s, exec: f.exec });
  assert.equal(r.exit, 2);
  assert.equal(f.calls.length, 0);
  assert.match(r.problems[0], /lock folder/);
  assert.deepEqual(readDay(tmp('nm-empty-'), DATE).usage, emptyUsage(), 'a data folder with nothing yet is an empty day');
});

test('AP-30 (R3-5): only the chosen provider\'s section is checked for unknown settings; Claude never stops over an unused section', () => {
  assert.deepEqual(validateProviderConfig({ provider: 'claude-code', openai_compatible: { max_turn: 1, extra_headers: {} }, codex_cli: { enable: true } }).errors, []);
  assert.deepEqual(validateProviderConfig({ openai_compatible: { enabeld: true } }).errors, [], 'no file provider = claude-code');
  assert.deepEqual(validateProviderConfig({ ...LOCAL_OC, codex_cli: { enable: true } }).errors, []);
  assert.match(validateProviderConfig({ ...LOCAL_OC, openai_compatible: { ...LOCAL_OC.openai_compatible, max_turn: 1 } }).errors.join(' '), /unknown setting "openai_compatible.max_turn"/);
});
