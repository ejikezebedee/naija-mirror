// config.mjs - which AI provider the newsroom's AI stages use, and the caps on their use (owner brief of 2026-12-14:
// "remove unnecessary dependence on Claude-specific infrastructure ... support configurable providers, including
// OpenAI-compatible ones, through a secure adapter". See docs/newsroom/AI-PROVIDERS.md).
//
// The settings live in providers.json in the runner's config folder (the root-only, read-only /etc/newsroom-runner in
// the container). No file means today's set-up exactly: Claude Code with the owner's subscription, no caps.
//
//   {
//     "provider": "claude-code" | "openai-compatible" | "codex-cli",
//     "openai_compatible": { "enabled": false, "base_url": "http://127.0.0.1:11434/v1", "model": "qwen3:32b",
//                            "billing": "local" | "metered", "key_file": "openai_compatible.key",
//                            "price_usd_per_million_tokens": { "input": 0, "output": 0 },
//                            "max_turns": 80, "request_timeout_seconds": 600, "fetch_max_chars": 40000 },
//     "codex_cli": { "enabled": false, "model": null, "codex_home": null, "command": null, "max_turns": 80 },
//     "caps": { "run_tokens": null, "day_tokens": null, "run_usd": null, "day_usd": null }
//   }
//
// Two switches for any provider but claude-code: it must be chosen ("provider") AND switched on ("enabled": true), so a
// half-edited file never changes provider. Every provider but claude-code must have token caps for the run and the
// day; a provider that may bill ("billing": "metered") must also have money caps and its prices. A remote address is
// never taken for "local": billing a local model costs nothing, a remote one may.
import fs from 'node:fs';
import path from 'node:path';

export const PROVIDERS = ['claude-code', 'openai-compatible', 'codex-cli'];

// codex-cli cannot be switched on yet (security review of 2026-12-14). Codex runs its own tools (shell, files, web)
// inside `codex exec` before the runner sees the turn, so refusing such a turn afterwards is too late; the flags that
// should turn those tools off have not been shown to work in a real run. The code stays, so a later change can unlock
// it after that real check (docs/newsroom/AI-PROVIDERS.md, "Codex CLI").
export const CODEX_CLI_LOCKED = true;
export const DEFAULT_PROVIDER = 'claude-code';
export const CONFIG_FILE = 'providers.json';
// The secrets-folder file of an OpenAI-compatible key, when the endpoint needs one. Its name must not look like an
// Anthropic API key file (newsroom-run.mjs PAID_FILE refuses "api_key" and "auth_token" names).
export const DEFAULT_KEY_FILE = 'openai_compatible.key';
export const KEY_ENV = 'NM_OPENAI_COMPATIBLE_KEY';
const CAP_KEYS = ['run_tokens', 'day_tokens', 'run_usd', 'day_usd'];

// Addresses on the machine itself or the local network (Ollama, LM Studio, a model server in the same Docker network).
// Anything else may be a paid service, whatever it calls itself.
const LOCAL_HOST = /^(localhost|127\.\d+\.\d+\.\d+|\[::1\]|::1|10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(1[6-9]|2\d|3[01])\.\d+\.\d+|host\.docker\.internal|[a-z0-9-]+\.local)$/i;
export function isLocalUrl(raw) {
  try { return LOCAL_HOST.test(new URL(raw).hostname); } catch { return false; }
}

const posNum = (v) => typeof v === 'number' && Number.isFinite(v) && v > 0;
const posInt = (v) => Number.isInteger(v) && v > 0;

// Reads providers.json (never through a link). Returns { config, errors, source }: config is always usable when errors
// is empty; with errors, the runner starts nothing.
export function loadProviderConfig(configDir) {
  const file = configDir ? path.join(configDir, CONFIG_FILE) : null;
  if (!file) return { config: defaults(), errors: [], source: 'built-in' };
  let st;
  try { st = fs.lstatSync(file); } catch { return { config: defaults(), errors: [], source: 'built-in' }; }
  if (!st.isFile()) return { config: defaults(), errors: [`${file} is not a plain file`], source: file };
  if (st.size > 64 * 1024) return { config: defaults(), errors: [`${file} is too large`], source: file };
  let raw;
  try { raw = JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) { return { config: defaults(), errors: [`${file} is not valid JSON (${e.message})`], source: file }; }
  const { config, errors } = validateProviderConfig(raw);
  return { config, errors, source: file };
}

export function defaults() {
  return {
    provider: DEFAULT_PROVIDER,
    openai_compatible: { enabled: false, base_url: null, model: null, billing: 'local', key_file: null, price_usd_per_million_tokens: null, max_turns: 80, request_timeout_seconds: 600, fetch_max_chars: 40000, max_tokens_param: 'max_tokens', max_output_tokens: 8192 },
    codex_cli: { enabled: false, model: null, codex_home: null, max_turns: 80 },
    caps: { run_tokens: null, day_tokens: null, run_usd: null, day_usd: null },
  };
}

export function validateProviderConfig(raw) {
  const errors = [];
  const config = defaults();
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return { config, errors: ['providers.json must hold one JSON object'] };
  const known = new Set(['provider', 'openai_compatible', 'codex_cli', 'caps', 'notes']);
  for (const k of Object.keys(raw)) if (!known.has(k)) errors.push(`unknown setting "${k}" in providers.json`);
  if (raw.provider !== undefined) {
    if (!PROVIDERS.includes(raw.provider)) errors.push(`provider must be one of ${PROVIDERS.join(', ')}`);
    else config.provider = raw.provider;
  }
  // Only known settings are taken: a typo (max_turn, enable) or an extra (extra_headers) is refused, never ignored (PR77-7).
  const section = (name, extra = []) => {
    const v = raw[name] ?? {};
    if (typeof v !== 'object' || v === null || Array.isArray(v)) { errors.push(`${name} must be an object`); return; }
    const allowed = new Set([...Object.keys(config[name]), ...extra]);
    for (const k of Object.keys(v)) {
      if (!allowed.has(k)) errors.push(`unknown setting "${name}.${k}" in providers.json (allowed: ${[...allowed].join(', ')})`);
      else config[name][k] = v[k];
    }
  };
  // Only the chosen provider's section is read and checked: an unused section changes nothing, so a typo there never
  // stops a run (the default Claude path above all; review of PR 77, round 3).
  if (config.provider === 'openai-compatible') section('openai_compatible');
  if (config.provider === 'codex-cli') section('codex_cli', ['command']);
  const caps = raw.caps ?? {};
  if (typeof caps !== 'object' || Array.isArray(caps)) errors.push('caps must be an object');
  else {
    for (const k of Object.keys(caps)) {
      if (!CAP_KEYS.includes(k)) { errors.push(`unknown cap "${k}" (allowed: ${CAP_KEYS.join(', ')})`); continue; }
      if (caps[k] === null) continue;
      if (!posNum(caps[k])) errors.push(`cap ${k} must be a positive number or null`);
      else config.caps[k] = caps[k];
    }
  }

  // The chosen provider must be switched on and complete. Settings of a provider that is not chosen are not checked
  // further: they do nothing.
  if (config.provider === 'openai-compatible') {
    const p = config.openai_compatible;
    if (p.enabled !== true) errors.push('provider openai-compatible is chosen but not switched on (openai_compatible.enabled must be true)');
    let url = null;
    try { url = new URL(String(p.base_url)); } catch { errors.push('openai_compatible.base_url must be a full web address, for example http://127.0.0.1:11434/v1'); }
    if (url && url.protocol !== 'https:' && url.protocol !== 'http:') errors.push('openai_compatible.base_url must be http or https');
    if (url && (url.username || url.password)) errors.push('openai_compatible.base_url must not carry a user name or password; put a key in the key file');
    if (url && url.protocol === 'http:' && !isLocalUrl(p.base_url)) errors.push('openai_compatible.base_url: plain http is allowed only for a model on this machine or the local network; use https');
    if (typeof p.model !== 'string' || !/^[\w.:/@+-]{1,200}$/.test(p.model)) errors.push('openai_compatible.model must name the model (letters, digits and . : / @ + - _)');
    if (!['local', 'metered'].includes(p.billing)) errors.push('openai_compatible.billing must be "local" or "metered"');
    if (p.billing === 'local' && url && !isLocalUrl(p.base_url)) errors.push(`openai_compatible.billing is "local" but ${url.hostname} is not on this machine or the local network; a remote service may bill per use: set "billing": "metered" with money caps (only with the owner's written approval of the spending)`);
    // A name ending in .key, so it can never be a newsroom key file (research.token ...) or the Claude token
    // (claude_oauth_token) of the same folder (PR77-4); the value is checked again when it is read (providers/index.mjs).
    if (p.key_file !== null && p.key_file !== undefined && (typeof p.key_file !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9_-]{0,71}\.key$/.test(p.key_file) || /api[_-]?key|auth[_-]?token|token/i.test(p.key_file))) {
      errors.push('openai_compatible.key_file must be a plain file name ending in .key in the secrets folder, for example openai_compatible.key (never a .token file or the Claude token)');
    }
    if (!posInt(p.max_output_tokens) || p.max_output_tokens > 1000000) errors.push('openai_compatible.max_output_tokens must be a whole number from 1 to 1000000 (the most the model may write in one answer; default 8192)');
    if (!['max_tokens', 'max_completion_tokens'].includes(p.max_tokens_param)) errors.push('openai_compatible.max_tokens_param must be "max_tokens" (most servers) or "max_completion_tokens" (OpenAI\'s newer models)');
    if (!posInt(p.max_turns) || p.max_turns > 400) errors.push('openai_compatible.max_turns must be a whole number from 1 to 400');
    if (!posInt(p.request_timeout_seconds) || p.request_timeout_seconds > 3600) errors.push('openai_compatible.request_timeout_seconds must be a whole number from 1 to 3600');
    if (!posInt(p.fetch_max_chars) || p.fetch_max_chars > 400000) errors.push('openai_compatible.fetch_max_chars must be a whole number from 1 to 400000');
    if (p.billing === 'metered') {
      const pr = p.price_usd_per_million_tokens;
      if (!pr || typeof pr !== 'object' || !(typeof pr.input === 'number' && pr.input >= 0) || !(typeof pr.output === 'number' && pr.output >= 0)) {
        errors.push('a metered provider needs price_usd_per_million_tokens { input, output } so the money caps can be counted');
      }
      if (!posNum(config.caps.run_usd) || !posNum(config.caps.day_usd)) errors.push('a metered provider needs the money caps caps.run_usd and caps.day_usd');
    }
  }
  if (config.provider === 'codex-cli') {
    const p = config.codex_cli;
    if (CODEX_CLI_LOCKED) errors.push('provider codex-cli is locked: Codex can run its own shell and file tools before the runner checks a turn, and no real test has shown they stay off (docs/newsroom/AI-PROVIDERS.md)');
    if (p.enabled !== true) errors.push('provider codex-cli is chosen but not switched on (codex_cli.enabled must be true)');
    if (p.model !== null && p.model !== undefined && (typeof p.model !== 'string' || !/^[\w.:/@+-]{1,200}$/.test(p.model))) errors.push('codex_cli.model must be null or a model name');
    if (p.codex_home !== null && p.codex_home !== undefined && (typeof p.codex_home !== 'string' || !path.isAbsolute(p.codex_home))) errors.push('codex_cli.codex_home must be null or an absolute folder');
    if (p.command !== null && p.command !== undefined && (!Array.isArray(p.command) || p.command.length < 1 || p.command.length > 4 || !p.command.every((x) => typeof x === 'string' && x.length > 0 && x.length < 400))) {
      errors.push('codex_cli.command must be null or a list of 1 to 4 parts, for example ["node", "C:/Users/<you>/AppData/Roaming/npm/node_modules/@openai/codex/bin/codex.js"]');
    }
    if (!posInt(p.max_turns) || p.max_turns > 400) errors.push('codex_cli.max_turns must be a whole number from 1 to 400');
  }
  if (config.provider !== 'claude-code' && (!posNum(config.caps.run_tokens) || !posNum(config.caps.day_tokens))) {
    errors.push(`provider ${config.provider} needs token caps for the run and the day (caps.run_tokens, caps.day_tokens)`);
  }
  return { config, errors };
}

// One line for logs and the self-test: never a key, only names and addresses the owner wrote.
export function describe(config) {
  if (config.provider === 'openai-compatible') {
    const p = config.openai_compatible;
    let host = '?';
    try { host = new URL(p.base_url).host; } catch { /* reported by validate */ }
    return `openai-compatible (${p.model} at ${host}, billing ${p.billing})`;
  }
  if (config.provider === 'codex-cli') return `codex-cli (${config.codex_cli.model ?? 'its default model'}, the owner's own Codex sign-in)`;
  return 'claude-code (the owner\'s Claude subscription)';
}
