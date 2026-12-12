# covers.ps1 - covers for live AI stories that went out without a photo (owner, 2026-12-12: "a lot of already
# published news has no cover image"). Standalone: it can run on its own (Task Scheduler or by hand), before or after
# newsroom.ps1, on the same date folder. See docs/newsroom/OPERATIONS.md, "Covers for live stories".
#
# Same guard pattern as newsroom.ps1:
#  * A cover needs three tokens, each for its own duty, as a package does (the site refuses anything else): research
#    proposes the photo (POST /stories/{id}/cover-proposals), verify sends the independent check (POST
#    /cover-proposals/{id}/verification), publish lists the stories (GET /status, GET /stories/uncovered) and attaches
#    the checked cover (POST /stories/{id}/cover). Each token lives on this PC only as a DPAPI-encrypted file
#    (%USERPROFILE%\.naija-mirror\tokens\<role>.token.dpapi), is decrypted here and passed ONLY to the fixed runner
#    program (nm-run.mjs), one step at a time, through an environment variable that exists just while that step runs.
#    The publish token needs the scope stories:cover (a publish token made after this release).
#  * The AI stages (claude -p) run without tokens, without any shell, with the allowlist guard (hooks/guard.mjs). The
#    covers stage can read only run\<date>\runner\covers\ and the plugin and write only run\<date>\covers\; each
#    proposed photo is checked by its own Claude process that can read only that choice and its story and write only
#    run\<date>\covers-check\<folder>\.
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
. (Join-Path $Plugin "runner\stage-output.ps1")
Set-Location $Desk
$log = Join-Path $Desk "newsroom-runs.log"
$runner = Join-Path $Plugin "bin\nm-run.mjs"
$settings = Join-Path $Plugin "runner\run-settings.json"
$runDir = Join-Path $Desk "run\$Date"
$coverFiles = Join-Path $runDir "runner\covers"

function Write-Log([string]$text) { Add-Content -Path $log -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" }

function Read-Token([string]$role) {
  $file = Join-Path $TokenDir "$role.token.dpapi"
  if (-not (Test-Path $file)) { throw "The $role token is not installed ($file). Run runner\install-tokens.ps1." }
  $secure = Get-Content -Raw -ErrorAction Stop $file | ConvertTo-SecureString -ErrorAction Stop
  $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
  try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
}

function Clear-Tokens { foreach ($n in "NM_TOKEN_RESEARCH", "NM_TOKEN_VERIFY", "NM_TOKEN_PUBLISH") { Remove-Item "env:$n" -ErrorAction SilentlyContinue } }

# One step of the fixed runner program, with only the tokens that step needs.
function Invoke-Runner([string]$step, [string[]]$roles) {
  $code = 1
  try {
    foreach ($r in $roles) { Set-Item "env:NM_TOKEN_$($r.ToUpper())" (Read-Token $r) }
    $env:NM_API_BASE = $ApiBase
    $out = & node $runner $step --desk $Desk --date $Date 2>&1 | Out-String
    $code = $LASTEXITCODE
  } catch {
    $out = "could not start: $($_.Exception.Message)"
  } finally { Clear-Tokens }
  Write-Log "runner $step (exit $code)`n$out"
  if ($code -ne 0 -and $code -ne 10) { Write-Log "!!!! RUNNER STEP FAILED: $step (exit $code). See the lines above; the rest of the run continues." }
  return $code
}

# Lists from the runner (no tokens): story ids, or "<story id> <check folder>" pairs. Only well-formed lines count.
function Get-RunnerList([string]$step) {
  Clear-Tokens
  $lines = & node $runner $step --desk $Desk --date $Date 2>&1
  $code = $LASTEXITCODE
  Write-Log "runner $step (exit $code)`n$($lines | Out-String)"
  if ($code -ne 0) { Write-Log "!!!! RUNNER STEP FAILED: $step (exit $code)"; return @() }
  return @($lines | ForEach-Object { "$_".Trim() } | Where-Object { $_ -match '^([0-9]{1,12}|[0-9]{1,12} [0-9]{1,12}-[0-9a-f]{12})$' })
}

# One AI stage: no tokens in the environment, no shell, writes only into run\<date>\<writeFolder>, reads only
# $readRoots, the plugin and its own write folder.
function Invoke-Stage([string]$command, [string]$writeFolder, [string]$arguments, [string[]]$readRoots) {
  Clear-Tokens
  $env:NM_DESK = $Desk
  $env:NM_PLUGIN_ROOT = $Plugin
  $env:NM_WRITE_ROOT = Join-Path $runDir $writeFolder
  $env:NM_READ_ROOTS = ($readRoots -join ';')
  New-Item -ItemType Directory -Force -Path $env:NM_WRITE_ROOT | Out-Null
  $prompt = "/naija-mirror-newsroom:$command $arguments"
  $out = & claude -p $prompt --output-format json --plugin-dir $Plugin --settings $settings --setting-sources project --strict-mcp-config --permission-mode dontAsk 2>&1 | Out-String
  $code = $LASTEXITCODE
  Remove-Item env:NM_READ_ROOTS -ErrorAction SilentlyContinue
  Write-Log "stage $command $arguments (exit $code)`n$(Get-StageText $out)"
  # Only the CLI's own output is examined, never the model's text.
  if (Test-SignInProblem -Output $out -ExitCode $code) {
    Write-Log "!!!! SIGN-IN PROBLEM: open a terminal and run 'claude auth login', then run the task again."
    throw "Claude sign-in problem"
  }
  return $code
}

Write-Log "==== newsroom covers run for $Date started"
$exit = 0
$listed = $false
try {
  $pre = Invoke-Runner "covers-list" @("publish")
  if ($pre -eq 10) { Write-Log "desk is switched off or paused: no covers"; exit 0 }
  if ($pre -ne 0) { throw "covers-list failed" }
  $listed = $true

  if (@(Get-RunnerList "covers-pending").Count -gt 0) {
    Invoke-Stage "covers" "covers" $Date @($coverFiles) | Out-Null
  } else {
    Write-Log "no live story is waiting for a photo choice: covers stage skipped"
  }
  # Independent check of each proposed photo (its own Claude process) before the runner sends it.
  foreach ($pair in (Get-RunnerList "covers-to-check")) {
    $storyId, $folder = $pair -split ' '
    if (-not $folder) { continue }
    Invoke-Stage "check-cover" "covers-check\$folder" "$Date $storyId $folder" @(
      (Join-Path $coverFiles "cover-$storyId.json"), (Join-Path $coverFiles "story-$storyId.json")) | Out-Null
  }
  # Three tokens, three duties: propose (research), check (verify), attach (publish).
  Invoke-Runner "covers-propose" @("research") | Out-Null
  Invoke-Runner "covers-verify" @("verify") | Out-Null
  Invoke-Runner "covers-submit" @("publish") | Out-Null
} catch {
  Write-Log "!!!! covers run failed: $($_.Exception.Message)"
  $exit = 1
} finally {
  Clear-Tokens
  if ($listed) { Invoke-Runner "covers-report" @() | Out-Null }
  Write-Log "==== newsroom covers run for $Date ended (exit $exit)"
}
exit $exit
