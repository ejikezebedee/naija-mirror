# newsroom.ps1 (v2) - daily run of The Naija Mirror automated newsroom through the scoped newsroom API.
# Replaces the v1 script that ran with --dangerously-skip-permissions and root SSH. Activate only after the
# newsroom API is live and tokens exist (docs/newsroom/OPERATIONS.md).
#
# Safety: no --dangerously-skip-permissions; "dontAsk" mode denies anything not in run-settings.json;
# only this plugin's hooks and settings plus the desk folder's project settings load (no user plugins, no MCP servers);
# the guard hook blocks server access, credentials and system changes.
param(
  [string]$Desk = $PSScriptRoot,
  [string]$Plugin = (Join-Path $PSScriptRoot "..\newsroom-plugin"),
  [string]$ApiBase = "https://thenaijamirror.com/api/newsroom/v1"
)
Set-Location $Desk
$Plugin = (Resolve-Path $Plugin).Path
$log = Join-Path $Desk "newsroom-runs.log"
$env:NM_API = Join-Path $Plugin "bin\nm-api.mjs"
$env:NM_SELFCHECK = Join-Path $Plugin "bin\nm-selfcheck.mjs"
$env:NM_API_BASE = $ApiBase

$prompt = "Run /naija-mirror-newsroom:run for today. Read NEWSROOM.md first for the owner's standing editorial instructions."
Add-Content $log "`n==== $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') newsroom v2 run started"
$output = claude -p $prompt `
  --plugin-dir $Plugin `
  --settings (Join-Path $Plugin "runner\run-settings.json") `
  --setting-sources project `
  --strict-mcp-config `
  --permission-mode dontAsk 2>&1 | Out-String
$code = $LASTEXITCODE
Add-Content $log $output
if ($output -match 'Failed to authenticate|claude auth login|authentication_failed') {
  Add-Content $log "!!!! SIGN-IN PROBLEM: open a terminal and run 'claude auth login', then run the task again."
  $code = 2
}
Add-Content $log "==== $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') newsroom v2 run ended (exit $code)"
exit $code
