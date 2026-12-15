# Your Claude token for the server runner (owner steps)

**NOT INSTALLED – needs owner approval before any deployment.** Nothing on this page has been done. The server runner
is not on the server. Do these steps only after you have approved putting it there (docs/newsroom/SERVER-RUNNER.md,
"What you approve").

## What this is

Your decision of 2026-12-12: "make use of my already Anthropic subscription ... don't put extra bill on me while am
using Anthropic Max subscription".

So the server runner signs in to Claude with **your own Claude Max subscription, and nothing else**:

* **No extra bill, as long as your plan's "extra usage" stays off.** It uses your subscription. There is no API key,
  no pay-per-use, no Console workspace, no new paid service. But Claude plans can have a setting called "extra usage"
  that lets your account keep working past the plan's limits and charges you for it. The runner cannot see or change
  that setting. If it is on, the newsroom's runs could keep going past your limits and be charged to you, with no
  warning email. So check it is off before you start (step 0 below).
* **It refuses pay-per-use.** If an Anthropic API key is ever found on the server, the runner does not start at all and
  you get an email. It looks in the box's settings (the variables ANTHROPIC_API_KEY, ANTHROPIC_AUTH_TOKEN and the cloud
  switches) and in the key folder: a file whose name looks like an API key file (for example `anthropic_api_key`), and
  any file that holds an Anthropic API key (it starts with `sk-ant-api`), whatever its name. Copies of your own token
  file (for example `claude_oauth_token.bak`) are not mistaken for API keys. It never switches to paid use by itself.
* **You make the token yourself, on your PC, and you put it on the server yourself.** The agent never sees it, never
  types it and never stores it. Never paste it into chat, email, a document, git or a file on your PC.

## Good to know before you start

* **It lasts about a year.** Then it stops working and you make a new one (see "Renewing the token" below). Put a
  reminder in your calendar 11 months from the day you make it. If it stops early, you get an email that says
  "Claude sign-in refused".
* **It shares your plan's usage limits.** The newsroom's runs count against the same limits as your own Claude use. On
  a day you use Claude a lot, the morning run can stop with "usage limit reached"; you get an email and the next run
  tries again. Switching beat desks on uses more of your allowance.
* **Your plan's terms are yours to judge.** This is an automated daily job running under your personal subscription.
  Check that it fits your Claude plan's terms; the decision to use the subscription is yours (2026-12-12).

## Step 0: check that "extra usage" is off

On claude.ai, signed in with the account that has your Max subscription, open Settings, then Usage (the names on the
page may differ slightly). If there is a switch for **extra usage** (keep using Claude after your plan's limit, paid
separately), make sure it is **off**, or that its spending limit is 0. Leave it off while the server runner is on. If
you ever switch it on for your own work, remember that the newsroom's runs would then use it too.

## Step 1: make the token on your PC

Open PowerShell on your PC and type:

```powershell
claude setup-token
```

1. A browser page opens. Sign in with the Claude account that has your **Max** subscription and approve.
2. Back in PowerShell, Claude prints a long token that starts with `sk-ant-oat`. Select it and copy it (it is one long
   line).
3. Do not save it anywhere. Go straight on to step 2. If you close the window by mistake, just run
   `claude setup-token` again.

## Step 2: put the token on the server

Open a second PowerShell window and type:

```powershell
ssh kvm4
```

Now you are on the server. Type these lines one by one:

```bash
install -d -m 700 /root/newsroom-runner/secrets
umask 077; read -rs T; printf %s "$T" > /root/newsroom-runner/secrets/claude_oauth_token; unset T
```

After the second line **nothing is shown and the cursor waits**: paste the token (right-click, or Ctrl+Shift+V) and
press Enter. Nothing appears on the screen; that is on purpose.

Then lock the file so only the server's administrator can read it, and check it without showing it:

```bash
chmod 400 /root/newsroom-runner/secrets/claude_oauth_token
wc -c < /root/newsroom-runner/secrets/claude_oauth_token
head -c 10 /root/newsroom-runner/secrets/claude_oauth_token; echo
```

* The first number is the token's length. It should be well over 50.
* The last line must show exactly `sk-ant-oat` (the fixed start of every subscription token, not secret). If it shows
  `sk-ant-api`, you pasted an API key by mistake: the runner would refuse it. Run step 1 again.

Now close the PowerShell window where the token was printed, and clear the token from your PC's clipboard:

```powershell
Set-Clipboard -Value ' '
```

If Windows clipboard history is on (pressing Win + V shows a list of things you copied), press Win + V, find the token
in the list, click the three dots next to it and choose Delete (or "Clear all"). If clipboard sync across your devices
is on (Settings, System, Clipboard), clear the data there too.

## Step 3: check (only once the runner is installed)

```bash
docker exec newsroom-runner newsroom-run --check
```

The line `ok   Claude subscription token present (...)` must appear, and
`ok   no API key or other pay-per-use Claude access ...`. The check shows only the token's length, never the token.

**If the runner was installed before 2026-12-14:** the check also looks for the folders of the three beat desks added
that day (oceania, science, accountability). A server installed earlier does not have them, because Docker copies the
image's folders only into a new data volume. Then the check reports those folders as missing and ends with a failure,
even though the token lines above are fine and the other desks are not affected. Make the folders once (a change on
the server, so only with your approval; docs/newsroom/SERVER-RUNNER.md explains it), then run the check again:

The runner container may not change file owners, so make the folders from the server itself (the data volume's folder):

```bash
B=$(docker volume inspect -f '{{.Mountpoint}}' naija-mirror-newsroom-runner_newsroom-data)/desks/beats
for d in oceania science accountability; do install -d -o root -g root -m 755 $B/$d && install -d -o 10001 -g 10000 -m 755 $B/$d/run && { [ -e $B/$d/NEWSROOM-LOG.md ] || install -o 10001 -g 10000 -m 644 /dev/null $B/$d/NEWSROOM-LOG.md; }; done
```

(Done on the live server on 2026-12-15; the earlier `docker exec` form of this command failed with "Operation not permitted".)

## Renewing the token

About once a year, or when an email says "Claude sign-in refused":

1. Do step 1 again on your PC.
2. On the server, remove the old file and do step 2 again:

```bash
ssh kvm4
rm -f /root/newsroom-runner/secrets/claude_oauth_token
umask 077; read -rs T; printf %s "$T" > /root/newsroom-runner/secrets/claude_oauth_token; unset T
chmod 400 /root/newsroom-runner/secrets/claude_oauth_token
wc -c < /root/newsroom-runner/secrets/claude_oauth_token
```

The next run uses the new token by itself; nothing needs restarting. Clear the clipboard afterwards, as at the end of
step 2 (`Set-Clipboard -Value ' '`, and Win + V history if it is on).

Not checked here: whether an old token can be cancelled early from your Claude account. If you think someone saw your
token, make a new one at once (as above) and ask Anthropic how to cancel the old one.

## Stopping Claude on the server

Remove the file. The next run stops at its start and tells you the token is missing; nothing else changes.

```bash
ssh kvm4 rm -f /root/newsroom-runner/secrets/claude_oauth_token
```

## Never do this

* Never put the token, or any Anthropic API key, into `docker-compose.yml`, an environment variable, a git file, chat or
  email. The runner reads the token only from the locked file above, and hands it only to the AI steps, never to the
  program that talks to the website and never to a log.
* Never create an API key in the Anthropic Console for this. It would bill per use, and the runner refuses to start
  when one is present.
