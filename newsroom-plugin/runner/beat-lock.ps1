# beat-lock.ps1 - beat desks (task NB, owner's request of 2026-12-12). Dot-sourced by newsroom.ps1 and newsroom-beats.ps1.
#
# A beat desk is its own folder (%USERPROFILE%\NaijaMirrorNewsroom\beats\<beat>) with its own logs, so several runs can
# work at the same time without writing the same file. Only one runner may work a beat desk at a time: the runner holds
# run\<date>\runner\beat.lock for its whole run. The file holds "<PID> <process start time in UTC ticks>" and is kept
# open without delete sharing, so Windows itself refuses to delete it while that runner lives. A lock left behind by a
# runner that died is stale: its process is gone (Get-Process), or the PID now belongs to another program.

$NewsroomBeats = @("africa", "asia", "americas", "europe-mideast", "nigeria", "igbo")

function Test-BeatName([string]$Name) { return ($NewsroomBeats -ccontains $Name) }

# The PID of the live runner that holds this lock file, or 0 when the file is missing, unreadable or stale.
function Get-BeatLockHolder([string]$LockFile) {
  if (-not (Test-Path -LiteralPath $LockFile)) { return 0 }
  $text = ""
  try {
    # The holder keeps the file open with read sharing, so it can still be read here.
    $fs = [IO.File]::Open($LockFile, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::ReadWrite -bor [IO.FileShare]::Delete)
    try { $text = (New-Object IO.StreamReader($fs)).ReadToEnd() } finally { $fs.Close() }
  } catch { return 0 }
  if ("$text".Trim() -notmatch '^(\d{1,10})(?: (\d{1,20}))?$') { return 0 }
  $lockPid = [int]$Matches[1]
  $ticks = $Matches[2]
  $p = Get-Process -Id $lockPid -ErrorAction SilentlyContinue
  if (-not $p -or $p.ProcessName -notmatch '^(powershell|pwsh)$') { return 0 }
  if ($ticks) {
    try { if ($p.StartTime.ToUniversalTime().Ticks -ne [long]$ticks) { return 0 } } catch { return 0 }
  }
  return $lockPid
}

# The live runner (PID) holding any day's lock of this beat desk, or 0. A run that went on past midnight still holds
# the lock of the day it started, so every day's lock is looked at, not only today's.
function Get-BeatDeskRunner([string]$BeatDesk) {
  $runRoot = Join-Path $BeatDesk "run"
  if (-not (Test-Path -LiteralPath $runRoot)) { return 0 }
  foreach ($day in @(Get-ChildItem -LiteralPath $runRoot -Directory -ErrorAction SilentlyContinue)) {
    $holder = Get-BeatLockHolder (Join-Path $day.FullName "runner\beat.lock")
    if ($holder -ne 0) { return $holder }
  }
  return 0
}

# Takes the lock for this run. Returns the open file (keep it open until the run ends, then Exit-BeatLock), or $null
# when another live runner holds it. A stale lock is removed once and taken.
function Enter-BeatLock([string]$LockFile) {
  New-Item -ItemType Directory -Force -Path (Split-Path -Parent $LockFile) -ErrorAction Stop | Out-Null
  $me = Get-Process -Id $PID
  $content = [Text.Encoding]::ASCII.GetBytes("$PID $($me.StartTime.ToUniversalTime().Ticks)")
  for ($attempt = 0; $attempt -lt 2; $attempt++) {
    try {
      $fs = [IO.File]::Open($LockFile, [IO.FileMode]::CreateNew, [IO.FileAccess]::ReadWrite, [IO.FileShare]::Read)
      $fs.Write($content, 0, $content.Length)
      $fs.Flush()
      return $fs
    } catch {
      if ((Get-BeatLockHolder $LockFile) -ne 0) { return $null }
      # Stale. If a live runner still has it open, Windows refuses the delete and the lock is not taken.
      try { Remove-Item -LiteralPath $LockFile -Force -ErrorAction Stop } catch { return $null }
    }
  }
  return $null
}

function Exit-BeatLock($Stream, [string]$LockFile) {
  if ($Stream) { try { $Stream.Close() } catch { } }
  Remove-Item -LiteralPath $LockFile -Force -ErrorAction SilentlyContinue
}
