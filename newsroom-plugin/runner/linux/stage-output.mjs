// stage-output.mjs - the server runner's reading of what one `claude -p --output-format json` stage printed. A port of
// runner/stage-output.ps1 (review R2-24) for the Linux runner (newsroom-run.mjs), plus the messages an API-key or a
// subscription token gives when its money or usage runs out.
//
// R2-24 still holds: the checks never look at text the model wrote, because the model quotes and summarises web pages,
// and a page (or an ordinary news story about a failed ID check) can contain "authentication_failed" or "credit balance
// too low". With --output-format json the model's final message is inside the JSON "result" field. So:
//  * a stage that ended normally (JSON result with is_error false and exit code 0) is never a problem, whatever its
//    text says;
//  * otherwise only the CLI's own text is examined: the lines outside the JSON result, plus the result text when the
//    CLI itself marked the run as an error.

// The same words as stage-output.ps1 (sign-in refused or expired).
export const SIGN_IN = /Failed to authenticate|claude auth login|authentication_failed|Invalid API key|Please run \/login|OAuth token has expired/i;
// The Claude credential works but cannot pay for more: an API key's prepaid credit or spend limit is used up, or a
// subscription token reached the plan's usage limit. Kept narrow on purpose: only phrases the CLI and the API print.
export const CREDIT = /Credit balance is too low|Credit balance too low|usage limit reached|hit your (?:usage )?limit|exceeded your (?:current )?(?:quota|spend limit)|spend limit reached|billing_error/i;

export function splitStageOutput(output) {
  const text = String(output ?? '');
  const start = text.indexOf('{');
  const end = text.lastIndexOf('}');
  if (start >= 0 && end > start) {
    try {
      const obj = JSON.parse(text.slice(start, end + 1));
      if (obj && typeof obj === 'object' && obj.type === 'result') {
        return { result: obj, outside: text.slice(0, start) + '\n' + text.slice(end + 1) };
      }
    } catch { /* not one JSON object: everything is the CLI's text */ }
  }
  return { result: null, outside: text };
}

// The text the CLI itself printed, or '' when the stage ended normally (then nothing is examined at all).
function cliText(output, exitCode) {
  const { result, outside } = splitStageOutput(output);
  if (result && !result.is_error && exitCode === 0) return '';
  let t = String(outside);
  if (result && result.is_error) t += '\n' + String(result.result ?? '');
  return t;
}

export function testSignInProblem(output, exitCode) {
  return SIGN_IN.test(cliText(output, exitCode));
}

export function testCreditProblem(output, exitCode) {
  return CREDIT.test(cliText(output, exitCode));
}

// The stage's final message for the run log (the model's text when there is one, else everything printed).
export function stageText(output) {
  const { result, outside } = splitStageOutput(output);
  if (result) return (`[${String(result.subtype ?? '')}] ${String(result.result ?? '')}\n${outside}`).trim();
  return String(output ?? '');
}
