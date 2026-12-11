# newsroom.ps1 (v2) - daily run of The Naija Mirror automated newsroom through the scoped newsroom API.
# Replaces v1 (which ran with --dangerously-skip-permissions and root SSH). See docs/newsroom/OPERATIONS.md.
#
# Who holds what:
#  * The three API tokens live on this PC only as DPAPI-encrypted files (readable only by this Windows user):
#    %USERPROFILE%\.naija-mirror\tokens\research.token.dpapi, verify.token.dpapi, publish.token.dpapi
#  * They are decrypted here and passed ONLY to the fixed runner program (nm-run.mjs), through environment
#    variables that exist just while that program runs.
#  * The AI stages (claude -p) run without tokens, without any shell, with an allowlist guard (hooks/guard.mjs),
#    and each can write only inside its own stage folder. Research, verification and corrections are separate
#    Claude processes, so a web page read during research cannot steer the verification.
param(
  [string]$Desk = (Join-Path $env:USERPROFILE "NaijaMirrorNewsroom"),
  [string]$Plugin = (Join-Path $PSScriptRoot ".."),
  [string]$ApiBase = "https://thenaijamirror.com/api/newsroom/v1",
  [string]$TokenDir = (Join-Path $env:USERPROFILE ".naija-mirror\tokens"),
  [string]$Date = (Get-Date -Format "yyyy-MM-dd")
)
# "Continue", not "Stop": in Windows PowerShell 5.1, Stop turns any stderr line of a native program (node, claude)
# into a terminating error. Cmdlets that must not fail silently use -ErrorAction Stop explicitly.
$ErrorActionPreference = "Continue"
$Plugin = (Resolve-Path -ErrorAction Stop $Plugin).Path
$Desk = (Resolve-Path -ErrorAction Stop $Desk).Path
Set-Location $Desk
$log = Join-Path $Desk "newsroom-runs.log"
$runner = Join-Path $Plugin "bin\nm-run.mjs"
$settings = Join-Path $Plugin "runner\run-settings.json"
$runDir = Join-Path $Desk "run\$Date"

function Write-Log([string]$text) { Add-Content -Path $log -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" }

function Read-Token([string]$role) {
  $file = Join-Path $TokenDir "$role.token.dpapi"
  if (-not (Test-Path $file)) { throw "The $role token is not installed ($file). Run runner\install-tokens.ps1." }
  $secure = Get-Content -Raw -ErrorAction Stop $file | ConvertTo-SecureString -ErrorAction Stop
  $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
  try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
}

function Clear-Tokens { foreach ($n in "NM_TOKEN_RESEARCH", "NM_TOKEN_VERIFY", "NM_TOKEN_PUBLISH") { Remove-Item "env:$n" -ErrorAction SilentlyContinue } }

# Runs one step of the fixed runner program with only the tokens that step needs.
function Invoke-Runner([string]$step, [string[]]$roles) {
  try {
    foreach ($r in $roles) { Set-Item "env:NM_TOKEN_$($r.ToUpper())" (Read-Token $r) }
    $env:NM_API_BASE = $ApiBase
    $out = & node $runner $step --desk $Desk --date $Date 2>&1 | Out-String
    $code = $LASTEXITCODE
  } finally { Clear-Tokens }
  Write-Log "runner $step (exit $code)`n$out"
  return $code
}

# Runs one AI stage: no tokens in the environment, no shell, writes only into run\<date>\<writeFolder>.
function Invoke-Stage([string]$command, [string]$writeFolder) {
  Clear-Tokens
  $env:NM_DESK = $Desk
  $env:NM_PLUGIN_ROOT = $Plugin
  $env:NM_WRITE_ROOT = Join-Path $runDir $writeFolder
  New-Item -ItemType Directory -Force -Path $env:NM_WRITE_ROOT | Out-Null
  $prompt = "/naija-mirror-newsroom:$command $Date"
  $out = & claude -p $prompt --plugin-dir $Plugin --settings $settings --setting-sources project --strict-mcp-config --permission-mode dontAsk 2>&1 | Out-String
  $code = $LASTEXITCODE
  Write-Log "stage $command (exit $code)`n$out"
  if ($out -match 'Failed to authenticate|claude auth login|authentication_failed') {
    Write-Log "!!!! SIGN-IN PROBLEM: open a terminal and run 'claude auth login', then run the task again."
    throw "Claude sign-in problem"
  }
  return $code
}

Write-Log "==== newsroom v2 run for $Date started"
$exit = 0
try {
  $pre = Invoke-Runner "preflight" @("research")
  if ($pre -eq 10) { Write-Log "desk is switched off or paused: nothing to do"; exit 0 }
  if ($pre -ne 0) { throw "preflight failed" }

  Invoke-Stage "research" "work" | Out-Null
  Invoke-Runner "prepare" @("research") | Out-Null
  Invoke-Stage "revise" "work" | Out-Null          # one revision round for packages the server's check refused
  Invoke-Runner "prepare" @("research") | Out-Null
  Invoke-Runner "submit" @("research") | Out-Null
  Invoke-Stage "verify" "verify" | Out-Null         # separate Claude process: independent verification
  Invoke-Runner "publish" @("verify", "publish") | Out-Null
  Invoke-Stage "corrections" "corrections" | Out-Null
  Invoke-Runner "corrections" @("publish") | Out-Null
} catch {
  Write-Log "!!!! run failed: $($_.Exception.Message)"
  $exit = 1
} finally {
  Clear-Tokens
  Invoke-Runner "report" @() | Out-Null
  Write-Log "==== newsroom v2 run for $Date ended (exit $exit)"
}
exit $exit
