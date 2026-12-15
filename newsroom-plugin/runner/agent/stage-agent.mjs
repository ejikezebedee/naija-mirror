#!/usr/bin/env node
// stage-agent.mjs - one AI stage with a provider other than claude-code (docs/newsroom/AI-PROVIDERS.md). Started by the
// runner (newsroom-run.mjs) as the AI stage user, in place of `claude -p`, with the same cleaned environment:
//
//   node stage-agent.mjs <command> <args...>
//
// Environment (set by the runner only): NM_DESK, NM_PLUGIN_ROOT, NM_WRITE_ROOT, NM_READ_ROOTS (the guard's roots),
// NM_PROVIDER, NM_PROVIDER_BASE_URL, NM_PROVIDER_MODEL, NM_PROVIDER_MAX_TURNS, NM_PROVIDER_TIMEOUT_S,
// NM_FETCH_MAX_CHARS, NM_STAGE_TOKEN_BUDGET, NM_STAGE_USD_BUDGET, NM_PRICE_IN, NM_PRICE_OUT, and the provider key
// (NM_OPENAI_COMPATIBLE_KEY) or the Codex sign-in folder (CODEX_HOME).
//
// It prints exactly one JSON object, in the shape of `claude -p --output-format json`, so the runner reads it the same
// way (runner/linux/stage-output.mjs): { type: "result", subtype, is_error, result, num_turns, usage, total_cost_usd }.
// An error's text is the runner's own wording, never the model's (review R2-24): "Failed to authenticate ..." for a
// refused key, "usage limit reached ..." for a quota, so the runner raises the same alerts as for Claude.
import { rootsFromEnv } from '../../hooks/guard-rules.mjs';
import { runStage, BudgetReached, TurnLimitReached } from './loop.mjs';
import { openAiCompatible, codexModel, ModelError } from './models.mjs';
import { KEY_ENV } from '../providers/config.mjs';

process.removeAllListeners('warning');

const num = (v) => (v !== undefined && v !== '' && Number.isFinite(Number(v)) ? Number(v) : null);

export function modelFromEnv(env = process.env) {
  if (env.NM_PROVIDER === 'openai-compatible') {
    return openAiCompatible({ baseUrl: env.NM_PROVIDER_BASE_URL, model: env.NM_PROVIDER_MODEL, key: env[KEY_ENV] || null, timeoutMs: (num(env.NM_PROVIDER_TIMEOUT_S) ?? 600) * 1000, maxTokensParam: env.NM_PROVIDER_MAX_TOKENS_PARAM === 'max_completion_tokens' ? 'max_completion_tokens' : 'max_tokens' });
  }
  if (env.NM_PROVIDER === 'codex-cli') {
    let cmd = ['codex'];
    try { if (env.NM_CODEX_CMD) cmd = JSON.parse(env.NM_CODEX_CMD); } catch { /* default */ }
    const codexEnv = {};
    for (const k of ['PATH', 'HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'SystemRoot', 'SYSTEMROOT', 'TEMP', 'TMP', 'TMPDIR', 'LANG', 'CODEX_HOME']) if (env[k] !== undefined) codexEnv[k] = env[k];
    // A command of several parts (node and codex.js on Windows, where codex.cmd cannot be started without a shell).
    return codexModel({ model: env.NM_PROVIDER_MODEL || null, codexCmd: Array.isArray(cmd) && cmd.every((x) => typeof x === 'string') ? cmd : ['codex'], env: codexEnv });
  }
  throw new ModelError('provider', `unknown provider ${env.NM_PROVIDER}`);
}

export async function main(argv = process.argv.slice(2), env = process.env, { model = null, print = (t) => process.stdout.write(t + '\n') } = {}) {
  const [command, ...rest] = argv;
  const roots = rootsFromEnv(env);
  const started = Date.now();
  const result = (subtype, isError, text, extra = {}) => {
    print(JSON.stringify({ type: 'result', subtype, is_error: isError, result: text, duration_ms: Date.now() - started, provider: env.NM_PROVIDER, ...extra }));
    return isError ? 1 : 0;
  };
  if (!command || !roots.desk || !roots.plugin || !roots.write) return result('error_setup', true, 'stage-agent: the runner did not give the stage its folders');
  const prices = num(env.NM_PRICE_IN) !== null && num(env.NM_PRICE_OUT) !== null ? { input: num(env.NM_PRICE_IN), output: num(env.NM_PRICE_OUT) } : null;
  const secrets = [env[KEY_ENV]].filter(Boolean);
  let usage = { input: 0, output: 0, tokens: 0, usd: 0 };
  const shape = () => ({ usage: { input_tokens: usage.input, output_tokens: usage.output }, total_cost_usd: usage.usd, ...(usage.estimated ? { usage_estimated: true } : {}), ...(usage.incomplete ? { usage_incomplete: true } : {}) });
  try {
    const r = await runStage({
      command, args: rest.join(' '), plugin: roots.plugin, roots, model: model ?? modelFromEnv(env),
      maxTurns: num(env.NM_PROVIDER_MAX_TURNS) ?? 80,
      maxOutput: num(env.NM_PROVIDER_MAX_OUTPUT_TOKENS) ?? 8192,
      budget: { tokens: num(env.NM_STAGE_TOKEN_BUDGET), usd: num(env.NM_STAGE_USD_BUDGET) },
      prices, secrets, fetchOpts: { maxChars: num(env.NM_FETCH_MAX_CHARS) ?? 40000 },
      onUsage: (u) => { usage = u; },
    });
    usage = r.usage;
    return result('success', false, r.text, { num_turns: Object.values(r.tools).reduce((a, b) => a + b, 0), tools: r.tools, ...shape() });
  } catch (e) {
    if (e instanceof BudgetReached) return result('error_budget', true, `stage stopped: ${e.message}`, shape());
    if (e instanceof TurnLimitReached) return result('error_max_turns', true, `stage ${e.message}`, shape());
    if (e instanceof ModelError) return result(e.kind === 'sign-in' ? 'error_sign_in' : e.kind === 'limit' ? 'error_limit' : 'error_provider', true, e.message, shape());
    return result('error_during_execution', true, `stage-agent error: ${String(e?.message).slice(0, 300)}`, shape());
  }
}

if (process.argv[1] && /stage-agent\.mjs$/.test(process.argv[1])) {
  main().then((code) => process.exit(code), () => process.exit(1));
}
