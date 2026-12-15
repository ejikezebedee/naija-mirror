// plugin-files.mjs - reads the newsroom plugin's commands, agents and skills for the runner's own agent loop, the way
// Claude Code reads them: a Markdown file with a small front matter (name, description, tools, skills). Only the
// plugin's own files are read; names are checked before any path is built.
import fs from 'node:fs';
import path from 'node:path';

export const PLUGIN_NAME = 'naija-mirror-newsroom';
const NAME = /^[a-z0-9][a-z0-9-]{0,63}$/;

// Front matter: "key: value" lines and "  - item" lists, between two "---" lines. Enough for the plugin's own files.
export function frontMatter(text) {
  const m = /^---\r?\n([\s\S]*?)\r?\n---\r?\n?/.exec(String(text));
  if (!m) return { meta: {}, body: String(text) };
  const meta = {};
  let list = null;
  for (const line of m[1].split(/\r?\n/)) {
    const item = /^\s+-\s+(.*)$/.exec(line);
    if (item && list) { meta[list].push(item[1].trim()); continue; }
    const kv = /^([A-Za-z_-]+):\s*(.*)$/.exec(line);
    if (!kv) continue;
    if (kv[2] === '') { meta[kv[1]] = []; list = kv[1]; } else { meta[kv[1]] = kv[2].trim(); list = null; }
  }
  return { meta, body: String(text).slice(m[0].length) };
}

function readPluginFile(plugin, ...parts) {
  const file = path.join(plugin, ...parts);
  const st = fs.lstatSync(file);
  if (!st.isFile() || st.size > 512 * 1024) throw new Error(`${parts.join('/')} is not a plugin file`);
  return fs.readFileSync(file, 'utf8');
}

// A stage's prompt: the command's text with $ARGUMENTS replaced, as Claude Code does for `/plugin:command args`.
export function loadCommand(plugin, command, args) {
  if (!NAME.test(command)) throw new Error(`bad command name ${command}`);
  const { meta, body } = frontMatter(readPluginFile(plugin, 'commands', `${command}.md`));
  return { description: meta.description ?? '', prompt: body.split('$ARGUMENTS').join(args) };
}

const bareName = (n) => String(n).replace(new RegExp(`^${PLUGIN_NAME}:`), '');

export function loadSkill(plugin, name) {
  const n = bareName(name);
  if (!NAME.test(n)) return null;
  try {
    const { meta, body } = frontMatter(readPluginFile(plugin, 'skills', n, 'SKILL.md'));
    return { name: n, description: meta.description ?? '', body, folder: path.join(plugin, 'skills', n) };
  } catch { return null; }
}

export function loadAgent(plugin, name) {
  const n = bareName(name);
  if (!NAME.test(n)) return null;
  try {
    const { meta, body } = frontMatter(readPluginFile(plugin, 'agents', `${n}.md`));
    const tools = String(meta.tools ?? '').split(',').map((t) => t.trim()).filter(Boolean);
    const skills = Array.isArray(meta.skills) ? meta.skills : [];
    return { name: n, description: meta.description ?? '', tools, skills, body };
  } catch { return null; }
}

function listMarkdown(dir) {
  try { return fs.readdirSync(dir).filter((f) => f.endsWith('.md')).map((f) => f.slice(0, -3)).filter((n) => NAME.test(n)).sort(); } catch { return []; }
}

export function listAgents(plugin) {
  return listMarkdown(path.join(plugin, 'agents')).map((n) => loadAgent(plugin, n)).filter(Boolean);
}

export function listSkills(plugin) {
  let names = [];
  try { names = fs.readdirSync(path.join(plugin, 'skills')).filter((n) => NAME.test(n)).sort(); } catch { /* none */ }
  return names.map((n) => loadSkill(plugin, n)).filter(Boolean);
}
