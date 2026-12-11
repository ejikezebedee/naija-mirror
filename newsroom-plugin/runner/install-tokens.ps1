# install-tokens.ps1 - creates the three newsroom API tokens on the server and stores them on this PC, encrypted
# with Windows DPAPI so only this Windows user can read them. The token text is never shown on screen or logged.
# Run it yourself (the owner), once, after the newsroom API is released:  powershell -File install-tokens.ps1
# Re-running creates fresh tokens; revoke the old ones afterwards with: php artisan newsroom:token revoke <name>
param(
  [string]$Server = "kvm4",
  [string]$Container = "app-hrqivekvguedt1qcbt9ykqey",
  [string]$TokenDir = (Join-Path $env:USERPROFILE ".naija-mirror\tokens")
)
$ErrorActionPreference = "Stop"
New-Item -ItemType Directory -Force -Path $TokenDir | Out-Null
# Only this Windows user may open the folder.
icacls $TokenDir /inheritance:r /grant:r "$($env:USERNAME):(OI)(CI)F" | Out-Null

$stamp = Get-Date -Format "yyyyMMdd"
foreach ($role in "research", "verify", "publish") {
  $name = "pc-$role-$stamp"
  $plain = (ssh $Server "docker exec $Container php artisan newsroom:token create --role=$role --name=$name --plain" | Out-String).Trim()
  if ($plain -notmatch '^[A-Za-z0-9_\-.|]{20,200}$') { throw "The server did not return a $role token. Nothing was saved for it." }
  $file = Join-Path $TokenDir "$role.token.dpapi"
  ConvertTo-SecureString $plain -AsPlainText -Force | ConvertFrom-SecureString | Set-Content -Path $file -NoNewline
  $plain = $null
  Write-Host "Saved the $role token (encrypted) as $file"
}
Write-Host "Done. The newsroom can now use the API."
