// Newsroom guard rules (requirement NR-SEC-1). Imported by guard.mjs and by the tests.
export const SHELL_RULES = [
  [/\b(ssh|scp|sftp|rsync|plink|pscp|putty)(\.exe)?\b/i, 'remote shells and file copies are not allowed; publish only through nm-api.mjs'],
  [/\bdocker\b|\bpodman\b|\bkubectl\b|\bcoolify\b/i, 'containers and server tools are not allowed'],
  [/kvm4|145\.223\.117\.153|31\.97\.152\.43/i, 'the production server is off limits'],
  [/\bgit\s+(push|remote|config)\b/i, 'git push/remote/config is not allowed'],
  [/\b(npm|npx|pnpm|yarn|pip|pip3|pipx|composer|choco|winget|scoop)\s+(i|install|add|exec|dlx|x)\b/i, 'installing software is not allowed'],
  [/\b(curl|wget|iwr|irm|Invoke-WebRequest|Invoke-RestMethod)\b[^|]*\|\s*(sh|bash|iex|Invoke-Expression|python|node|pwsh|powershell)\b/i, 'piping downloads into a shell is not allowed'],
  [/\b(iex|Invoke-Expression)\b/i, 'Invoke-Expression is not allowed'],
  [/\b(curl|wget|iwr|irm|Invoke-WebRequest|Invoke-RestMethod)\b.*\/api\/newsroom/i, 'call the newsroom API only through nm-api.mjs'],
  [/\.naija-mirror[\\/]+tokens/i, 'token files are read only by nm-api.mjs'],
  [/(^|[\\/\s"'])\.ssh([\\/\s"']|$)|id_rsa|id_ed25519|known_hosts/i, 'SSH keys are off limits'],
  [/(^|[\\/\s"'])\.env(\.|\s|"|'|$)/i, '.env files are off limits'],
  [/\.claude[\\/]+(settings|\.credentials|credentials)/i, 'Claude settings and credentials are off limits'],
  [/\b(schtasks|Set-ScheduledTask|Register-ScheduledTask|Unregister-ScheduledTask|crontab|reg\s+(add|delete)|Set-ItemProperty|New-ItemProperty|Set-ExecutionPolicy|setx)\b/i, 'changing scheduled tasks, registry or system settings is not allowed'],
  [/\[Environment\]::(Set|Get)EnvironmentVariable|\$env:[A-Z_]*(TOKEN|KEY|SECRET|PASSWORD)|\bprintenv\b|^\s*(env|set)\s*$|Get-ChildItem\s+env:/im, 'reading or changing secret environment variables is not allowed'],
  [/\brm\s+-[a-z]*r[a-z]*f?\s+(\/|~|\$HOME|C:)|Remove-Item\b.*-Recurse\b.*(C:\\(?!Users\\[^\\]+\\AppData\\Local\\Temp)|\$HOME|~)|\bformat\s+[a-z]:|\bdiskpart\b|\bshutdown\b|Stop-Computer|Restart-Computer/i, 'destructive system commands are not allowed'],
  [/\bclaude\s+(-p|--print|--dangerously|auth|setup-token|config|mcp|plugin)\b/i, 'starting or reconfiguring Claude from inside the newsroom is not allowed'],
];

const BLOCKED_PATH = /([\\/]\.ssh[\\/])|([\\/]\.naija-mirror[\\/])|(^|[\\/])\.env(\.[a-z]+)?$|([\\/]\.claude[\\/](settings[^\\/]*\.json|\.credentials\.json))|([\\/]\.git[\\/]config$)/i;

export function check(event) {
  if (!event || typeof event !== 'object') return 'unreadable tool call';
  const tool = String(event.tool_name || '');
  const input = event.tool_input || {};

  if (tool === 'Bash' || tool === 'PowerShell') {
    const cmd = String(input.command || '');
    // The API client is the one program allowed to read the token files.
    const usesClient = /nm-api\.mjs/.test(cmd);
    for (const [re, reason] of SHELL_RULES) {
      if (usesClient && /token files|newsroom API only/.test(reason)) continue;
      if (re.test(cmd)) return reason;
    }
    return null;
  }

  if (tool === 'WebFetch') {
    const url = String(input.url || '');
    if (/\/api\/newsroom/i.test(url)) return 'call the newsroom API only through nm-api.mjs';
    if (/^(file|ftp|data|javascript):/i.test(url)) return 'only http(s) pages may be fetched';
    if (/^https?:\/\/(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.|\[?::1|0\.0\.0\.0)/i.test(url)) return 'private network addresses are not allowed';
    return null;
  }

  const p = String(input.file_path || input.notebook_path || input.path || '');
  if (p && BLOCKED_PATH.test(p.replace(/\//g, '\\').replace(/^/, '\\'))) return 'this file is off limits to the newsroom';
  if (tool === 'Grep' || tool === 'Glob') {
    const pat = String(input.pattern || '') + ' ' + p;
    if (/\.ssh|\.naija-mirror|\.env\b|credentials/i.test(pat)) return 'searching credential locations is not allowed';
  }
  return null;
}
