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
#  * Verification runs as ONE Claude process per package: it can read only that package's frozen copy (and photo
#    facts) and the plugin, and write only run\<date>\verify\<id>\ (review R2-71). Each proposed correction is
#    checked the same way by its own process before the runner files it (review R2-22).
#  * A story refused by the verifier gets one post-verify revision round per run; its new package is verified by a
#    new process that can write only run\<date>\verify-r2\<id>\.
#  * The movements desk (separatist and autonomist movements' own news and statements) is its own stage, run only when
#    the owner's Movements desk switch is on (GET /status: sections.movements_desk).
#  * Beat desks (task NB, owner's request of 2026-12-12: news from different countries "coming live at the same time"):
#    with -Beat <beat>, this run works one region in its own desk folder (default <MainDesk>\beats\<beat>), with its
#    own NEWSROOM-LOG.md, newsroom-runs.log and run\<date>\ folders, so no two runner processes write the same file.
#    NEWSROOM.md is copied from the main desk at the start of every run. Research gets "<date> beat=<beat>". The
#    movements and corrections stages are skipped: the main desk owns them, so they never run twice. Everything else,
#    including how keys, stages and the guard are kept apart, is the same as in a main run. One runner per beat desk
#    at a time (run\<date>\runner\beat.lock, see beat-lock.ps1); runner\newsroom-beats.ps1 starts several beats at once.
#    Every nm-run.mjs step gets --beat <beat>, so the runner holds the beat to its share of the day (nm-run beatShare()).
#    A beat run has a time limit (-MaxHours, default 23, as the main run's scheduled task): a watchdog process (see
#    Start-BeatWatchdog in beat-lock.ps1) stops a run that is still going then, and starts this script again with
#    -Finish, which only takes back that run's unpublished packages and writes the owner's log.
param(
  [string]$Desk = "",
  [string]$Plugin = (Join-Path $PSScriptRoot ".."),
  [string]$ApiBase = "https://thenaijamirror.com/api/newsroom/v1",
  [string]$TokenDir = (Join-Path $env:USERPROFILE ".naija-mirror\tokens"),
  [string]$Date = (Get-Date -Format "yyyy-MM-dd"),
  [string]$Beat = "",
  [string]$MainDesk = (Join-Path $env:USERPROFILE "NaijaMirrorNewsroom"),
  [double]$MaxHours = 23,
  [switch]$Finish
)
# "Continue", not "Stop": in Windows PowerShell 5.1, Stop turns any stderr line of a native program (node, claude)
# into a terminating error. Cmdlets that must not fail silently use -ErrorAction Stop explicitly.
$ErrorActionPreference = "Continue"
$Plugin = (Resolve-Path -ErrorAction Stop $Plugin).Path
. (Join-Path $Plugin "runner\stage-output.ps1")
. (Join-Path $Plugin "runner\beat-lock.ps1")
$beatLock = $null
$beatLockFile = $null
if ($Beat -ne "") {
  # Checked before anything is created or written: an unknown beat starts nothing and touches no desk folder.
  if (-not (Test-BeatName $Beat)) {
    [Console]::Error.WriteLine("Unknown beat. Allowed beats: $($NewsroomBeats -join ', '). Nothing was started.")
    exit 2
  }
  if ($Date -notmatch '^\d{4}-\d{2}-\d{2}$') { [Console]::Error.WriteLine("The date must be YYYY-MM-DD. Nothing was started."); exit 2 }
  if (-not ($MaxHours -gt 0 -and $MaxHours -le 23)) { [Console]::Error.WriteLine("-MaxHours must be more than 0 and at most 23. Nothing was started."); exit 2 }
  $MainDesk = (Resolve-Path -ErrorAction Stop $MainDesk).Path.TrimEnd('\')
  if ($Desk -eq "") { $Desk = Join-Path $MainDesk "beats\$Beat" }
  New-Item -ItemType Directory -Force -Path $Desk -ErrorAction Stop | Out-Null
  $Desk = (Resolve-Path -ErrorAction Stop $Desk).Path.TrimEnd('\')
  if ($Desk -eq $MainDesk) { [Console]::Error.WriteLine("A beat desk cannot be the main desk folder. Nothing was started."); exit 2 }
  $other = Get-BeatDeskRunner $Desk
  if ($other -ne 0) { [Console]::Error.WriteLine("Beat $Beat already has a runner working (process $other). Nothing was started."); exit 3 }
  $beatLockFile = Join-Path $Desk "run\$Date\runner\beat.lock"
  $beatLock = Enter-BeatLock $beatLockFile
  if (-not $beatLock) { [Console]::Error.WriteLine("Beat $Beat already has a runner working. Nothing was started."); exit 3 }
} elseif ($Finish) {
  [Console]::Error.WriteLine("-Finish is only for a beat run (-Beat). Nothing was started.")
  exit 2
} elseif ($Desk -eq "") {
  $Desk = $MainDesk
}
$Desk = (Resolve-Path -ErrorAction Stop $Desk).Path
Set-Location $Desk
$log = Join-Path $Desk "newsroom-runs.log"
$runner = Join-Path $Plugin "bin\nm-run.mjs"
$settings = Join-Path $Plugin "runner\run-settings.json"
$runDir = Join-Path $Desk "run\$Date"
# A beat run tells every runner step its beat (nm-run.mjs then holds the beat to its share of the day).
$beatArgs = @()
if ($Beat) { $beatArgs = @("--beat", $Beat) }

function Write-Log([string]$text) { Add-Content -Path $log -Value "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $text" }

function Read-Token([string]$role) {
  $file = Join-Path $TokenDir "$role.token.dpapi"
  if (-not (Test-Path $file)) { throw "The $role token is not installed ($file). Run runner\install-tokens.ps1." }
  $secure = Get-Content -Raw -ErrorAction Stop $file | ConvertTo-SecureString -ErrorAction Stop
  $bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
  try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
}

function Clear-Tokens { foreach ($n in "NM_TOKEN_RESEARCH", "NM_TOKEN_VERIFY", "NM_TOKEN_PUBLISH") { Remove-Item "env:$n" -ErrorAction SilentlyContinue } }

# Runs one step of the fixed runner program with only the tokens that step needs. A step that fails is logged loudly
# (review R2-51); the run goes on, because later steps (withdraw, report) must still happen.
function Invoke-Runner([string]$step, [string[]]$roles) {
  $code = 1
  try {
    foreach ($r in $roles) { Set-Item "env:NM_TOKEN_$($r.ToUpper())" (Read-Token $r) }
    $env:NM_API_BASE = $ApiBase
    $out = & node $runner $step --desk $Desk --date $Date @beatArgs 2>&1 | Out-String
    $code = $LASTEXITCODE
  } catch {
    $out = "could not start: $($_.Exception.Message)"
  } finally { Clear-Tokens }
  Write-Log "runner $step (exit $code)`n$out"
  if ($code -ne 0 -and $code -ne 10) { Write-Log "!!!! RUNNER STEP FAILED: $step (exit $code). See the lines above; the rest of the run continues." }
  return $code
}

# Lists from the runner (no tokens): ids to verify, or "<story id> <check folder>" pairs. Only well-formed lines count.
function Get-RunnerList([string]$step) {
  Clear-Tokens
  $lines = & node $runner $step --desk $Desk --date $Date @beatArgs 2>&1
  $code = $LASTEXITCODE
  Write-Log "runner $step (exit $code)`n$($lines | Out-String)"
  if ($code -ne 0) { Write-Log "!!!! RUNNER STEP FAILED: $step (exit $code)"; return @() }
  return @($lines | ForEach-Object { "$_".Trim() } | Where-Object { $_ -match '^([a-z0-9][a-z0-9-]{0,39}|[0-9]+ [0-9]+-[0-9a-f]{12})$' })
}

# Runs one AI stage: no tokens in the environment, no shell, writes only into run\<date>\<writeFolder>. With
# $readRoots, the stage may read only those files, the plugin and its own write folder (not the whole desk).
function Invoke-Stage([string]$command, [string]$writeFolder, [string]$arguments = $Date, [string[]]$readRoots = @()) {
  Clear-Tokens
  $env:NM_DESK = $Desk
  $env:NM_PLUGIN_ROOT = $Plugin
  $env:NM_WRITE_ROOT = Join-Path $runDir $writeFolder
  if ($readRoots.Count -gt 0) { $env:NM_READ_ROOTS = ($readRoots -join ';') } else { Remove-Item env:NM_READ_ROOTS -ErrorAction SilentlyContinue }
  New-Item -ItemType Directory -Force -Path $env:NM_WRITE_ROOT | Out-Null
  $prompt = "/naija-mirror-newsroom:$command $arguments"
  $out = & claude -p $prompt --output-format json --plugin-dir $Plugin --settings $settings --setting-sources project --strict-mcp-config --permission-mode dontAsk 2>&1 | Out-String
  $code = $LASTEXITCODE
  Remove-Item env:NM_READ_ROOTS -ErrorAction SilentlyContinue
  Write-Log "stage $command $arguments (exit $code)`n$(Get-StageText $out)"
  # Only the CLI's own output is examined, never the model's text (review R2-24).
  if (Test-SignInProblem -Output $out -ExitCode $code) {
    Write-Log "!!!! SIGN-IN PROBLEM: open a terminal and run 'claude auth login', then run the task again."
    throw "Claude sign-in problem"
  }
  return $code
}

$label = if ($Finish) { "beat $Beat finish-only " } elseif ($Beat) { "beat $Beat " } else { "" }
Write-Log "==== newsroom v2 ${label}run for $Date started"
$runStart = Get-Date
# The post-verify round starts only while this much of the run's time is left (the task stops after 23 hours, and
# withdraw and the owner's log must still run). A beat run's limit is -MaxHours (its watchdog), 5 hours more.
$RoundLatestHour = 18
if ($Beat) { $RoundLatestHour = [Math]::Max(0, $MaxHours - 5) }
if ($Beat -and -not $Finish) {
  # The watchdog gets only paths and this beat's name, never a key; the -Finish run it may start reads its keys itself.
  $finishArgs = "-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$PSCommandPath`" -Beat $Beat -Finish -Date $Date" +
    " -Plugin `"$($Plugin.TrimEnd('\'))`" -MainDesk `"$MainDesk`" -Desk `"$($Desk.TrimEnd('\'))`" -TokenDir `"$($TokenDir.TrimEnd('\'))`" -ApiBase `"$ApiBase`""
  try {
    $watchdog = Start-BeatWatchdog -RunnerPid $PID -Seconds ($MaxHours * 3600) -Log $log -FinishArgs $finishArgs
    Write-Log ("time limit: this beat run is stopped after {0} hours (watchdog process {1})" -f $MaxHours, $watchdog.Id)
  } catch {
    Write-Log "!!!! TIME LIMIT NOT SET: the watchdog could not be started ($($_.Exception.Message)). Stop this run by hand if it is still going tomorrow."
  }
}
$exit = 0
try {
  if ($Finish) {
    # Only the end of a run that its watchdog stopped: the finally block below takes back its unpublished packages
    # (withdraw) and writes the owner's log (report). Nothing is researched, checked, submitted or published.
    Write-Log "finish only: taking back the unpublished packages of beat $Beat's run of $Date and writing the owner's log"
    exit 0
  }
  if ($Beat) {
    # The owner's standing instructions come from the main desk, fresh for every run.
    Copy-Item -LiteralPath (Join-Path $MainDesk "NEWSROOM.md") -Destination (Join-Path $Desk "NEWSROOM.md") -Force -ErrorAction Stop
    Write-Log "beat desk $Beat (folder $Desk): NEWSROOM.md copied from the main desk"
  }
  $pre = Invoke-Runner "preflight" @("research")
  if ($pre -eq 10) { Write-Log "desk is switched off or paused: nothing to do"; exit 0 }
  if ($pre -ne 0) { throw "preflight failed" }

  if ($Beat) { Invoke-Stage "research" "work" "$Date beat=$Beat" | Out-Null } else { Invoke-Stage "research" "work" | Out-Null }
  # Movements desk (owner decisions of 2026-12-12): a separate stage, only when the saved status says the owner's
  # Movements desk switch is on. It writes its own candidates and packages (pkg-m*.json) into work\ like research.
  # A beat desk never runs it: the main desk owns the movements desk.
  if ($Beat) {
    Write-Log "beat desk: movements stage skipped (the main desk runs it)"
  } elseif (@(Get-RunnerList "movements-desk").Count -gt 0) {
    Invoke-Stage "movements" "work" | Out-Null
  } else {
    Write-Log "movements desk is off: movements stage skipped"
  }
  # Search editor (owner, 2026-12-17): before the server's first check, the runner lists what would trouble Google
  # Search or Google News in each new package (copied wording, "X reports" headlines, thin stories ...); the search-edit
  # stage rewrites only those parts, once; the runner then undoes any rewrite that breaks a rule (bin/nm-search.mjs).
  if (@(Get-RunnerList "search-flags").Count -gt 0) {
    Invoke-Stage "search-edit" "work" | Out-Null
    Invoke-Runner "search-review" @() | Out-Null
  } else {
    Write-Log "search editor: nothing to rewrite"
  }
  Invoke-Runner "prepare" @("research") | Out-Null
  Invoke-Stage "revise" "work" | Out-Null          # one revision round for packages the server's check refused
  Invoke-Runner "prepare" @("research") | Out-Null
  Invoke-Runner "submit" @("research") | Out-Null
  # Independent verification: a separate Claude process for each package, one at a time.
  $submitted = Join-Path $runDir "submitted"
  foreach ($id in (Get-RunnerList "to-verify")) {
    Invoke-Stage "verify" "verify\$id" "$Date $id" @((Join-Path $submitted "pkg-$id.json"), (Join-Path $submitted "img-$id.json")) | Out-Null
  }
  Invoke-Runner "publish" @("verify", "publish") | Out-Null
  # Post-verify revision round, at most once per story per run: a story whose package the verifier refused is revised
  # once (the verdict's problems become its check reasons), checked, submitted as a NEW package and verified by a NEW
  # process that writes verify-r2\<id> (a fresh folder the runner empties first, so the first verdict is never reused).
  # When no story needs it, post-verify-prepare makes no API call and the list is empty: the round is skipped.
  $elapsed = ((Get-Date) - $runStart).TotalHours
  if ($elapsed -ge $RoundLatestHour) {
    Write-Log ("post-verify revision round skipped: the run has already taken {0:N1} hours" -f $elapsed)
  } else {
    Invoke-Runner "post-verify-prepare" @("research") | Out-Null
  }
  if ($elapsed -lt $RoundLatestHour -and @(Get-RunnerList "post-verify-pending").Count -gt 0) {
    Invoke-Stage "revise" "work" "$Date post-verify" | Out-Null
    Invoke-Runner "prepare-revised" @("research") | Out-Null
    Invoke-Runner "submit-revised" @("research") | Out-Null
    foreach ($id in (Get-RunnerList "to-verify-revised")) {
      Invoke-Stage "verify" "verify-r2\$id" "$Date $id verify-r2" @((Join-Path $submitted "pkg-$id.json"), (Join-Path $submitted "img-$id.json")) | Out-Null
    }
    Invoke-Runner "publish" @("verify", "publish") | Out-Null
  }
  # Corrections cover all the desk's stories of the last 7 days: the main desk's work, so a beat desk skips them.
  if ($Beat) {
    Write-Log "beat desk: corrections stages skipped (the main desk runs them)"
  } else {
    Invoke-Stage "corrections" "corrections" | Out-Null
    # Independent check of each proposed correction (its own Claude process) before the runner files it.
    foreach ($pair in (Get-RunnerList "corrections-to-check")) {
      $storyId, $folder = $pair -split ' '
      if (-not $folder) { continue }
      Invoke-Stage "check-correction" "corrections-check\$folder" "$Date $storyId $folder" @(
        (Join-Path $runDir "runner\corrections\corr-$storyId.json"), (Join-Path $runDir "runner\recent-ai-stories.json")) | Out-Null
    }
    Invoke-Runner "corrections" @("publish") | Out-Null
  }
} catch {
  Write-Log "!!!! run failed: $($_.Exception.Message)"
  $exit = 1
} finally {
  Clear-Tokens
  # Take back every package of this run that was not published, so it does not block tomorrow's research as an open
  # duplicate (contract change 5). Then write the owner's log.
  if (Test-Path (Join-Path $runDir "runner\state.json")) { Invoke-Runner "withdraw" @("research") | Out-Null }
  Invoke-Runner "report" @() | Out-Null
  Write-Log "==== newsroom v2 ${label}run for $Date ended (exit $exit)"
  if ($beatLockFile) { Exit-BeatLock $beatLock $beatLockFile }
}
exit $exit
