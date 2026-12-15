// models.mjs - the model behind the runner's own agent loop. One call = one turn: the conversation so far and the tools
// in, the model's text and tool calls out, with the tokens it used. Errors carry a kind the loop reports in words the
// runner already understands (runner/linux/stage-output.mjs): 'sign-in' (key or sign-in refused), 'limit' (usage limit
// or quota), 'provider' (anything else).
//
// Nothing here was run against a real provider in this change (2026-12-14): the tests use a fake model and a fake
// endpoint (SIMULATION). docs/newsroom/AI-PROVIDERS.md says what is and is not tested.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';

// uncertain: the request may have been processed (and billed) without the runner learning its counts: an attempt that
// got no answer or a 5xx answer, before this error or as this error. The loop then reports the stage's counts as
// incomplete, and the runner charges the stage its whole share. A request the server answered with a refusal (a 4xx:
// nothing was generated) is not uncertain (review of PR 77, round 3).
export class ModelError extends Error {
  constructor(kind, message, { uncertain = false } = {}) { super(message); this.kind = kind; this.uncertain = uncertain; }
}

const toOpenAiTools = (tools) => tools.map((t) => ({ type: 'function', function: { name: t.name, description: t.description, parameters: t.parameters } }));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// A token count the caps may use: a whole number, not negative, below a sane ceiling. Anything else (missing, negative,
// fractional, text, huge) makes the whole turn's counts unusable, so the loop estimates the turn instead: a server can
// never lower the counted use (review of PR 77).
const MAX_COUNT = 1e9;
export const validCount = (v) => typeof v === 'number' && Number.isInteger(v) && v >= 0 && v < MAX_COUNT;
export const validUsage = (u) => !!u && validCount(u.input) && validCount(u.output);

// Any server that speaks the /chat/completions format with tool calls (OpenAI, Ollama, LM Studio, vLLM and others).
// maxTokens (from the loop: what is left of the stage's share) is sent as max_tokens, or as max_completion_tokens for a
// server that wants that name (openai_compatible.max_tokens_param).
export function openAiCompatible({ baseUrl, model, key = null, timeoutMs = 600000, fetchFn = globalThis.fetch, retryWaitsMs = [5000, 20000, 60000], maxTokensParam = 'max_tokens' }) {
  const url = `${String(baseUrl).replace(/\/+$/, '')}/chat/completions`;
  return {
    name: 'openai-compatible',
    async turn({ messages, tools, maxTokens }) {
      const limit = Number.isInteger(maxTokens) && maxTokens > 0 ? { [maxTokensParam === 'max_completion_tokens' ? 'max_completion_tokens' : 'max_tokens']: maxTokens } : {};
      const body = JSON.stringify({ model, messages, ...(tools.length ? { tools: toOpenAiTools(tools), tool_choice: 'auto' } : {}), ...limit });
      // A request that got no answer (time limit, lost connection) or a 5xx answer (a gateway may have passed it on) may
      // still have been processed and billed: such attempts are counted (uncertainAttempts), and every result or error
      // of this turn carries them, so the loop reports the stage's usage as incomplete (review of PR 77).
      let uncertainAttempts = 0;
      const fail = (kind, message, uncertain = false) => new ModelError(kind, message, { uncertain: uncertain || uncertainAttempts > 0 });
      for (let attempt = 0; ; attempt++) {
        let res; let text;
        try {
          res = await fetchFn(url, { method: 'POST', headers: { 'content-type': 'application/json', ...(key ? { authorization: `Bearer ${key}` } : {}) }, body, redirect: 'error', signal: AbortSignal.timeout(timeoutMs) });
          text = await res.text();
        } catch (e) {
          uncertainAttempts++;
          if (attempt < retryWaitsMs.length) { await sleep(retryWaitsMs[attempt]); continue; }
          throw fail('provider', `the model server did not answer (${e.name === 'TimeoutError' ? 'time limit' : e.cause?.code ?? e.message})`);
        }
        if (res.status === 401 || res.status === 403) throw fail('sign-in', `Failed to authenticate with the model server (HTTP ${res.status}): the key was refused`);
        if (res.status === 402 || (res.status === 429 && /quota|billing|credit|limit exceeded/i.test(text))) throw fail('limit', `usage limit reached at the model server (HTTP ${res.status})`);
        if (res.status >= 500) uncertainAttempts++;
        if ((res.status === 429 || res.status >= 500) && attempt < retryWaitsMs.length) { await sleep(retryWaitsMs[attempt]); continue; }
        if (!res.ok) throw fail('provider', `the model server answered HTTP ${res.status}`);
        // A 200 answer that cannot be read was processed: its use is unknown.
        let data;
        try { data = JSON.parse(text); } catch { throw fail('provider', 'the model server did not answer with JSON', true); }
        const msg = data?.choices?.[0]?.message;
        if (!msg) throw fail('provider', 'the model server\'s answer has no message', true);
        const toolCalls = (msg.tool_calls ?? []).map((c, i) => {
          let input = {};
          try { input = typeof c.function?.arguments === 'string' ? JSON.parse(c.function.arguments || '{}') : (c.function?.arguments ?? {}); } catch { input = { __unreadable: String(c.function?.arguments).slice(0, 200) }; }
          return { id: String(c.id ?? `call_${i}`), name: String(c.function?.name ?? ''), input };
        });
        // A server that gives no token counts returns usage null; the loop then estimates them (agent/loop.mjs), so a
        // cap is never fed zeros (security review of 2026-12-14).
        const u = data.usage ?? {};
        const counted = validCount(u.prompt_tokens) && u.prompt_tokens > 0 && validCount(u.completion_tokens);
        return {
          text: typeof msg.content === 'string' ? msg.content : '',
          toolCalls,
          raw: msg,
          uncertainAttempts,
          usage: counted ? { input: u.prompt_tokens, output: u.completion_tokens } : null,
        };
      }
    },
  };
}

// ---------------------------------------------------------------------------------------------------------------
// Codex CLI with the owner's own sign-in. Each turn is one `codex exec`, in an empty folder, read-only sandbox, no user
// config, no rules, no session file, with its own shell, file-change, image, app and browser tools switched off. It
// must answer with one JSON object (--output-schema) naming the newsroom tools it wants; the loop runs them through the
// guard. A turn in which Codex nevertheless ran a tool of its own (any event item other than its message, reasoning
// or to-do list) is refused, so the guard's limits hold for this provider too.

const CODEX_SCHEMA = {
  type: 'object', additionalProperties: false, required: ['final', 'text', 'tool_calls'],
  properties: {
    final: { type: 'boolean' },
    text: { type: 'string' },
    tool_calls: { type: 'array', items: { type: 'object', additionalProperties: false, required: ['name', 'input_json'], properties: { name: { type: 'string' }, input_json: { type: 'string' } } } },
  },
};
export const CODEX_OWN_TOOLS_OFF = ['shell_tool', 'unified_exec', 'view_image', 'apps', 'browser_use', 'computer_use'];
const CODEX_ITEMS_OK = new Set(['agent_message', 'reasoning', 'todo_list']);

export function codexArgv({ dir, schemaFile, outFile, model }) {
  return ['exec', '--json', '--ephemeral', '--skip-git-repo-check', '--ignore-user-config', '--ignore-rules', '--sandbox', 'read-only',
    '-C', dir, '--output-schema', schemaFile, '-o', outFile, ...CODEX_OWN_TOOLS_OFF.flatMap((f) => ['--disable', f]),
    ...(model ? ['-m', model] : []), '-'];
}

export function renderTranscript(messages, tools) {
  const lines = ['You are one step of an automated newsroom. You cannot run commands or open files yourself: you act only by',
    'asking for the newsroom tools below in your JSON answer. Answer with exactly one JSON object:',
    '{"final": false, "text": "", "tool_calls": [{"name": "<tool>", "input_json": "<the tool input as a JSON string>"}]} to use tools, or',
    '{"final": true, "text": "<your final report>", "tool_calls": []} when the task is done.', '', 'Tools:'];
  for (const t of tools) lines.push(`- ${t.name}: ${t.description} Input: ${JSON.stringify(t.parameters.properties)}`);
  lines.push('', '=== Conversation so far ===');
  for (const m of messages) {
    if (m.role === 'tool') lines.push(`[result of tool call ${m.tool_call_id}]\n${m.content}`);
    else if (m.role === 'assistant') lines.push(`[you]\n${m.content ?? ''}${(m.tool_calls ?? []).map((c) => `\n(tool call ${c.id}: ${c.function.name} ${c.function.arguments})`).join('')}`);
    else lines.push(`[${m.role}]\n${m.content}`);
  }
  return lines.join('\n');
}

function runCodex(cmd, argv, { env, input, timeoutMs }) {
  const parts = Array.isArray(cmd) ? cmd : [cmd];
  return new Promise((resolve) => {
    let child;
    try { child = spawn(parts[0], [...parts.slice(1), ...argv], { env, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true }); } catch (e) { resolve({ code: 127, out: '', err: e.message }); return; }
    let out = ''; let err = '';
    child.stdout.on('data', (b) => { if (out.length < 8e6) out += b; });
    child.stderr.on('data', (b) => { if (err.length < 1e6) err += b; });
    const t = setTimeout(() => child.kill('SIGKILL'), timeoutMs);
    child.on('error', (e) => { clearTimeout(t); resolve({ code: 127, out, err: e.message }); });
    child.on('close', (code) => { clearTimeout(t); resolve({ code: code ?? 1, out, err }); });
    child.stdin.end(input);
  });
}

export function codexModel({ model = null, codexCmd = ['codex'], env = {}, timeoutMs = 900000, run = runCodex }) {
  return {
    name: 'codex-cli',
    async turn({ messages, tools }) {
      const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'nm-codex-'));
      try {
        const schemaFile = path.join(dir, '.schema.json');
        const outFile = path.join(dir, '.answer.json');
        fs.writeFileSync(schemaFile, JSON.stringify(CODEX_SCHEMA));
        const work = path.join(dir, 'empty');
        fs.mkdirSync(work);
        const r = await run(codexCmd, codexArgv({ dir: work, schemaFile, outFile, model }), { env, input: renderTranscript(messages, tools), timeoutMs });
        const events = r.out.split(/\r?\n/).filter(Boolean).map((l) => { try { return JSON.parse(l); } catch { return null; } }).filter(Boolean);
        const own = events.find((e) => /^item\./.test(String(e.type)) && e.item && !CODEX_ITEMS_OK.has(String(e.item.type)));
        if (own) throw new ModelError('provider', `Codex used a tool of its own (${String(own.item.type).slice(0, 40)}); refused, only the newsroom tools are allowed`, { uncertain: true });
        const failure = events.find((e) => e.type === 'error' || e.type === 'turn.failed');
        const why = `${failure?.message ?? failure?.error?.message ?? ''}\n${r.err}`;
        if (/not logged in|login|unauthori[sz]ed|401|sign in/i.test(why) && (r.code !== 0 || failure)) throw new ModelError('sign-in', 'Failed to authenticate: Codex is not signed in (the owner runs codex login)');
        if (/usage limit|rate limit|quota/i.test(why) && (r.code !== 0 || failure)) throw new ModelError('limit', 'usage limit reached on the owner\'s Codex plan');
        if (r.code !== 0 || failure) throw new ModelError('provider', `codex exec failed (exit ${r.code})`, { uncertain: true });
        let answer;
        try { answer = JSON.parse(fs.readFileSync(outFile, 'utf8')); } catch { throw new ModelError('provider', 'Codex did not give a JSON answer', { uncertain: true }); }
        const done = events.filter((e) => e.type === 'turn.completed' && e.usage).map((e) => e.usage);
        const usage = done.length && done.every((u) => validCount(u.input_tokens) && validCount(u.output_tokens))
          ? done.reduce((a, u) => ({ input: a.input + u.input_tokens, output: a.output + u.output_tokens }), { input: 0, output: 0 }) : null;
        const toolCalls = answer.final ? [] : (answer.tool_calls ?? []).map((c, i) => {
          let input = {};
          try { input = JSON.parse(c.input_json || '{}'); } catch { input = { __unreadable: String(c.input_json).slice(0, 200) }; }
          return { id: `codex_${Date.now().toString(36)}_${i}`, name: String(c.name), input };
        });
        return { text: String(answer.text ?? ''), toolCalls, usage };
      } finally {
        fs.rmSync(dir, { recursive: true, force: true });
      }
    },
  };
}
