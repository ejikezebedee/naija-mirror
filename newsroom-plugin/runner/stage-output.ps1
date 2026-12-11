# stage-output.ps1 - reads what one `claude -p --output-format json` stage printed. Dot-sourced by newsroom.ps1 and by
# the tests (tests/stage-output.test.mjs).
#
# Review R2-24: the sign-in check must never look at text the model wrote, because the model quotes and summarises web
# pages, and a page (or an ordinary news story about a failed ID check) can contain "authentication_failed". With
# --output-format json, the model's final message is inside the JSON "result" field. So:
#  * a stage that ended normally (JSON result with is_error false and exit code 0) is never a sign-in problem,
#    whatever its text says;
#  * otherwise only the CLI's own text is examined: the lines outside the JSON result, plus the result text when the
#    CLI itself marked the run as an error.

function Split-StageOutput([string]$Output) {
  $text = [string]$Output
  $result = $null
  $outside = $text
  $start = $text.IndexOf('{')
  $end = $text.LastIndexOf('}')
  if ($start -ge 0 -and $end -gt $start) {
    try {
      $obj = $text.Substring($start, $end - $start + 1) | ConvertFrom-Json -ErrorAction Stop
      if ($null -ne $obj -and $obj.type -eq 'result') {
        $result = $obj
        $outside = $text.Substring(0, $start) + "`n" + $text.Substring($end + 1)
      }
    } catch { $result = $null }
  }
  return [pscustomobject]@{ Result = $result; Outside = $outside }
}

function Test-SignInProblem([string]$Output, [int]$ExitCode) {
  $parts = Split-StageOutput $Output
  $r = $parts.Result
  if ($null -ne $r -and -not $r.is_error -and $ExitCode -eq 0) { return $false }
  $cliText = [string]$parts.Outside
  if ($null -ne $r -and $r.is_error) { $cliText += "`n" + [string]$r.result }
  return [bool]($cliText -match 'Failed to authenticate|claude auth login|authentication_failed|Invalid API key|Please run /login|OAuth token has expired')
}

# The stage's final message for the run log (the model's text when there is one, else everything printed).
function Get-StageText([string]$Output) {
  $parts = Split-StageOutput $Output
  if ($null -ne $parts.Result) { return ("[" + [string]$parts.Result.subtype + "] " + [string]$parts.Result.result + "`n" + [string]$parts.Outside).Trim() }
  return [string]$Output
}
