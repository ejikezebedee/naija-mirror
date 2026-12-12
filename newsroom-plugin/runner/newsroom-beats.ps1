# newsroom-beats.ps1 - starts several beat desks at the same time (task NB, owner's request of 2026-12-12: "readers are
# waiting for news from different countries ... news need to be coming live at the sametime").
#
# For each beat it starts one hidden, separate Windows PowerShell process running
#   newsroom.ps1 -Beat <beat> -Plugin <plugin> -MainDesk <main desk> -Date <date>
# about a minute apart, and prints each process id and log paths. The processes are not tied to this window: closing it
# does not stop them. Each beat works in its own folder (<main desk>\beats\<beat>) with its own logs; the main desk's
# own run (the scheduled task) is not touched. A beat whose desk already has a live runner is not started again (its
# lock run\<date>\runner\beat.lock names a process that is still running); newsroom.ps1 checks this itself as well.
# This script holds no key and calls no website: each newsroom.ps1 handles its keys exactly as a main run does.
#
#   powershell -NoProfile -ExecutionPolicy Bypass -File newsroom-beats.ps1
#   powershell -NoProfile -ExecutionPolicy Bypass -File newsroom-beats.ps1 -Beats nigeria,igbo
param(
  [string[]]$Beats = @("africa", "asia", "americas", "europe-mideast"),
  [string]$Plugin = (Join-Path $PSScriptRoot ".."),
  [string]$MainDesk = (Join-Path $env:USERPROFILE "NaijaMirrorNewsroom"),
  [string]$Date = (Get-Date -Format "yyyy-MM-dd"),
  [int]$StaggerSeconds = 60,
  # Passed on to newsroom.ps1 only when given (otherwise it uses its own defaults). This script never opens a key.
  [string]$TokenDir = "",
  [string]$ApiBase = ""
)
$ErrorActionPreference = "Continue"
$Plugin = (Resolve-Path -ErrorAction Stop $Plugin).Path.TrimEnd('\')
. (Join-Path $Plugin "runner\beat-lock.ps1")

# "-Beats a,b" through -File arrives as one string "a,b": split on commas and spaces, keep the order, drop repeats.
$list = @()
foreach ($item in $Beats) {
  foreach ($b in ("$item" -split '[,\s]+')) { if ($b -ne "" -and $list -cnotcontains $b) { $list += $b } }
}
$unknown = @($list | Where-Object { -not (Test-BeatName $_) })
if ($list.Count -eq 0 -or $unknown.Count -gt 0) {
  [Console]::Error.WriteLine("Unknown or missing beat. Allowed beats: $($NewsroomBeats -join ', '). Nothing was started.")
  exit 2
}
if ($Date -notmatch '^\d{4}-\d{2}-\d{2}$') { [Console]::Error.WriteLine("The date must be YYYY-MM-DD. Nothing was started."); exit 2 }
if ($StaggerSeconds -lt 0) { $StaggerSeconds = 0 }
$MainDesk = (Resolve-Path -ErrorAction Stop $MainDesk).Path.TrimEnd('\')
if (-not (Test-Path -LiteralPath (Join-Path $MainDesk "NEWSROOM.md"))) {
  [Console]::Error.WriteLine("The main desk has no NEWSROOM.md ($MainDesk). Nothing was started.")
  exit 2
}
$script = Join-Path $Plugin "runner\newsroom.ps1"
$exe = Join-Path $PSHOME "powershell.exe"
if (-not (Test-Path -LiteralPath $exe)) { $exe = "powershell.exe" }

$started = 0
for ($i = 0; $i -lt $list.Count; $i++) {
  $beat = $list[$i]
  $desk = Join-Path $MainDesk "beats\$beat"
  $holder = Get-BeatDeskRunner $desk
  if ($holder -ne 0) {
    Write-Output "beat ${beat}: already running (process $holder); not started again"
    continue
  }
  if ($started -gt 0 -and $StaggerSeconds -gt 0) { Start-Sleep -Seconds $StaggerSeconds }
  # One command line (Windows PowerShell 5.1 joins an argument array without quoting, and these paths have spaces).
  $arguments = "-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$script`" -Beat $beat -Plugin `"$Plugin`" -MainDesk `"$MainDesk`" -Date $Date"
  if ($TokenDir -ne "") { $arguments += " -TokenDir `"$($TokenDir.TrimEnd('\'))`"" }
  if ($ApiBase -ne "") { $arguments += " -ApiBase `"$ApiBase`"" }
  try {
    $p = Start-Process -FilePath $exe -ArgumentList $arguments -WindowStyle Hidden -WorkingDirectory $MainDesk -PassThru -ErrorAction Stop
  } catch {
    Write-Output "beat ${beat}: could not be started: $($_.Exception.Message)"
    continue
  }
  $started++
  # A runner that refuses (another runner holds the beat, a bad argument) stops within seconds: say so here, because
  # its message went to its own hidden window.
  Start-Sleep -Seconds 3
  if ($p.HasExited) {
    $why = switch ($p.ExitCode) { 0 { "finished at once (desk switched off or paused?)" } 2 { "refused: bad arguments" } 3 { "refused: another runner is working this beat" } default { "stopped at once" } }
    Write-Output "beat ${beat}: process $($p.Id) $why (exit $($p.ExitCode)); see $(Join-Path $desk 'newsroom-runs.log')"
  } else {
    Write-Output "beat ${beat}: started, process $($p.Id)"
    Write-Output "  run log:   $(Join-Path $desk 'newsroom-runs.log')"
    Write-Output "  owner log: $(Join-Path $desk 'NEWSROOM-LOG.md')"
  }
}
Write-Output "$started of $($list.Count) beat(s) started for $Date. To stop publishing on every desk at once, switch the desk off in Admin, Newsroom desk."
exit 0
