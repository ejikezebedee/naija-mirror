// index.mjs - the provider adapters: how one AI stage is started for each provider (docs/newsroom/AI-PROVIDERS.md).
//
// Every provider gets the same stage: the same folders (NM_DESK, NM_PLUGIN_ROOT, NM_WRITE_ROOT, NM_READ_ROOTS), the same
// user (the AI stage user, who cannot read the key folder), no newsroom key, no shell, and the same guard
// (hooks/guard-rules.mjs). The runner (newsroom-run.mjs) builds the environment from nothing and adds only what the
// adapter returns here.
//
//  * claude-code (default): `claude -p` with the plugin, exactly as before this file existed. The guard runs as the
//    plugin's PreToolUse hook. Credential: the owner's subscription token (claude_oauth_token).
//  * openai-compatible: the runner's own agent loop (runner/agent/stage-agent.mjs) against any /chat/completions
//    endpoint (Ollama, LM Studio, OpenAI and others). The loop calls the guard's check() before every tool call and
//    has no shell tool at all. Credential: none for a local model, or a key file of the secrets folder.
//  * codex-cli: the same agent loop, with the owner's own `codex` sign-in as the model; Codex's own shell, file and web
//    tools are switched off and a turn in which Codex used one anyway is refused (see runner/agent/models.mjs).
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { DEFAULT_KEY_FILE, KEY_ENV, describe } from './config.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
export const AGENT_JS = path.resolve(HERE, '..', 'agent', 'stage-agent.mjs');

// The exact `claude -p` command line the runner has always used (newsroom.ps1 and newsroom-run.mjs before 2026-12-14).
export function claudeArgv(claude, { command, args, plugin, settings }) {
  const prompt = `/naija-mirror-newsroom:${command} ${args}`;
  return [...claude.slice(1), '-p', prompt, '--output-format', 'json', '--plugin-dir', plugin, '--settings', settings,
    '--setting-sources', 'project', '--strict-mcp-config', '--permission-mode', 'dontAsk'];
}

// read: { claudeToken(), secret(name) } from the runner (root-only files, never printed); env: the runner's own
// environment (for a key given there on a PC without a secrets folder).
export function makeProvider(config, { plugin, settings, claudeCmd = ['claude'], nodeCmd = process.execPath } = {}) {
  const name = config.provider;
  if (name === 'claude-code') {
    return {
      name,
      label: describe(config),
      usesClaude: true,
      credential(read) {
        const t = read.claudeToken();
        return { kind: t.kind, env: { [t.env]: t.value }, secretValues: [t.value] };
      },
      invocation({ command, args }) {
        return { cmd: claudeCmd[0], argv: claudeArgv(claudeCmd, { command, args, plugin, settings }), env: {} };
      },
      version() { return { cmd: claudeCmd[0], argv: [...claudeCmd.slice(1), '--version'], what: 'Claude Code' }; },
    };
  }
  const agentEnv = (budget) => ({
    NM_PROVIDER: name,
    ...(budget?.tokens !== null && budget?.tokens !== undefined ? { NM_STAGE_TOKEN_BUDGET: String(Math.floor(budget.tokens)) } : {}),
    ...(budget?.usd !== null && budget?.usd !== undefined ? { NM_STAGE_USD_BUDGET: String(budget.usd) } : {}),
  });
  if (name === 'openai-compatible') {
    const p = config.openai_compatible;
    return {
      name,
      label: describe(config),
      usesClaude: false,
      credential(read, env = {}) {
        const file = p.key_file ?? null;
        let key = file ? read.secret(file) : null;
        if (file && key === null) throw new Error(`the key file ${file} named in providers.json is not in the secrets folder`);
        if (!file && read.secret(DEFAULT_KEY_FILE) !== null) key = read.secret(DEFAULT_KEY_FILE);
        if (key === null && env[KEY_ENV]) key = String(env[KEY_ENV]).trim();
        if (key !== null && !/^[\x21-\x7e]{8,1000}$/.test(key)) throw new Error('the OpenAI-compatible key is not one line of printable characters');
        if (key !== null && /^sk-ant-/i.test(key)) throw new Error('the OpenAI-compatible key file holds an Anthropic key; this provider never uses one');
        // Never a newsroom key (PR77-4): by its prefix (app/Models/NewsroomToken.php PREFIX), and by its value against the
        // keys installed in the same secrets folder (read.newsroomKeys, from the runner).
        if (key !== null && (/^nmr_/i.test(key) || (read.newsroomKeys?.() ?? []).includes(key))) throw new Error('the OpenAI-compatible key is a newsroom key; a newsroom key is never given to an AI provider');
        return { kind: key ? 'openai-compatible-key' : 'openai-compatible-none', env: key ? { [KEY_ENV]: key } : {}, secretValues: key ? [key] : [] };
      },
      invocation({ command, args, budget }) {
        return {
          cmd: nodeCmd,
          argv: [AGENT_JS, command, ...String(args).split(' ').filter(Boolean)],
          env: {
            ...agentEnv(budget),
            NM_PROVIDER_BASE_URL: p.base_url,
            NM_PROVIDER_MODEL: p.model,
            NM_PROVIDER_MAX_TURNS: String(p.max_turns),
            NM_PROVIDER_TIMEOUT_S: String(p.request_timeout_seconds),
            NM_FETCH_MAX_CHARS: String(p.fetch_max_chars),
            NM_PROVIDER_MAX_TOKENS_PARAM: p.max_tokens_param ?? 'max_tokens',
            NM_PROVIDER_MAX_OUTPUT_TOKENS: String(p.max_output_tokens ?? 8192),
            ...(p.billing === 'metered' ? { NM_PRICE_IN: String(p.price_usd_per_million_tokens.input), NM_PRICE_OUT: String(p.price_usd_per_million_tokens.output) } : {}),
          },
        };
      },
      version() { return null; },
    };
  }
  if (name === 'codex-cli') {
    const p = config.codex_cli;
    return {
      name,
      label: describe(config),
      usesClaude: false,
      credential() { return { kind: 'codex-sign-in', env: p.codex_home ? { CODEX_HOME: p.codex_home } : {}, secretValues: [] }; },
      invocation({ command, args, budget }) {
        return {
          cmd: nodeCmd,
          argv: [AGENT_JS, command, ...String(args).split(' ').filter(Boolean)],
          env: { ...agentEnv(budget), NM_PROVIDER_MAX_TURNS: String(p.max_turns), NM_FETCH_MAX_CHARS: '40000', ...(p.model ? { NM_PROVIDER_MODEL: p.model } : {}), ...(p.command ? { NM_CODEX_CMD: JSON.stringify(p.command) } : {}) },
        };
      },
      version() { const c = p.command ?? ['codex']; return { cmd: c[0], argv: [...c.slice(1), '--version'], what: 'Codex CLI' }; },
    };
  }
  throw new Error(`unknown provider ${name}`);
}
