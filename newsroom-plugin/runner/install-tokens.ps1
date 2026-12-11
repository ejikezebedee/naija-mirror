# install-tokens.ps1 - creates the three newsroom API tokens on the server and stores them on this PC, encrypted
# with Windows DPAPI so only this Windows user can read them. The token text is never shown on screen or logged.
# Run it yourself (the owner) after the newsroom API is released:  powershell -File install-tokens.ps1
# Tokens expire after -Days days (90 by default): run this again before then, then revoke the old ones with
#   php artisan newsroom:token revoke <name>      (the names are listed by: php artisan newsroom:token list)
# Each run makes new names (pc-<role>-<date>-<time>), so it also works twice on the same day (review R2-58).
param(
  [string]$Server = "kvm4",
  [string]$Container = "app-hrqivekvguedt1qcbt9ykqey",
  [string]$TokenDir = (Join-Path $env:USERPROFILE ".naija-mirror\tokens"),
  [ValidateRange(1, 3650)][int]$Days = 90
)
$ErrorActionPreference = "Stop"
New-Item -ItemType Directory -Force -Path $TokenDir | Out-Null
# Only this Windows user may open the folder.
icacls $TokenDir /inheritance:r /grant:r "$($env:USERNAME):(OI)(CI)F" | Out-Null

$stamp = Get-Date -Format "yyyyMMdd-HHmmss"
$created = @()
foreach ($role in "research", "verify", "publish") {
  $name = "pc-$role-$stamp"
  # The token name is a positional argument of newsroom:token (the command has no option for the name; review R2-25).
  $plain = (ssh $Server "docker exec $Container php artisan newsroom:token create $name --role=$role --days=$Days --plain" | Out-String).Trim()
  if ($plain -notmatch '^[A-Za-z0-9_\-.|]{20,200}$') { throw "The server did not return a $role token. Nothing was saved for it." }
  $file = Join-Path $TokenDir "$role.token.dpapi"
  ConvertTo-SecureString $plain -AsPlainText -Force | ConvertFrom-SecureString | Set-Content -Path $file -NoNewline
  $plain = $null
  $created += $name
  Write-Host "Saved the $role token (encrypted) as $file"
}
$renew = (Get-Date).AddDays($Days - 7).ToString("yyyy-MM-dd")
Write-Host "Done. The newsroom can now use the API. New token names: $($created -join ', ')."
Write-Host "They expire in $Days days. Run this script again by $renew, then revoke the old names."
