# Standing release authorization for The Naija Mirror

> **DRAFT – NOT APPROVED – the agent must not act on this until the owner approves the exact text in chat.**
>
> Until then, every production release still needs the owner's yes (see `docs/HANDOVER.md`, section 6).
> The agent must never write the approval line below itself, and must never change this text after approval
> without a new approval from the owner.

## Why this exists

On 2026-12-12 the owner said in chat: "the release should be authomatic you dont need my YES". That remark
was about the releases of that day. To make it a lasting rule, the owner needs to approve a written text, so
everyone knows exactly what is allowed and what is not. This is that proposed text.

## Proposed text (for the owner to approve, change or reject)

1. **What is allowed.** The agent may release changes to The Naija Mirror's live site (thenaijamirror.com)
   without asking the owner each time, using the normal release script
   (`ssh kvm4 /root/bin/naija-mirror-deploy`).

2. **Conditions. All of them must be true, every time:**
   - Every automatic check on GitHub ("Laravel checks" and "Production image") is green for the exact
     commit being released.
   - Before merging, the change was reviewed by a separate AI reviewer (not the agent that wrote it), and
     the problems it found were fixed or written down.
   - The same image went to staging first and passed the smoke test 5 out of 5.
   - A fresh database backup was taken just before the production release (the release script does this and
     stops if the backup fails).
   - The image to roll back to is written down before the release, in `docs/HANDOVER.md` and the release
     log.
   - After the release, the production smoke test passes 5 out of 5. If it does not, the agent rolls back at
     once and tells the owner.
   - If a release fails or is rolled back, no further automatic release happens until the owner says to
     carry on.

3. **What still needs the owner's yes, every time:**
   - Legal or privacy text (privacy notice, terms, cookie text, comment rules, anything a lawyer should read).
   - Anything to do with payments or money.
   - Turning on a new outside service or account (a new provider, API, tracker or paid product).
   - Changes to how Google and other search engines see the site (indexing on or off, robots, sitemaps
     policy, SEO rules).
   - Anything that deletes or overwrites data in a way that cannot be undone.
   - Server settings: Docker/Coolify setup, the proxy, DNS, email server, firewall, backups.
   - Switching on features that are released but kept off on purpose (for example the movements desk).

4. **How the owner can stop it.** The owner can end this at any time by saying so in chat (for example
   "stop automatic releases"). From that moment every release needs his yes again. The agent records the
   date in `docs/HANDOVER.md`.

## Approval

Owner authorization: _(left empty on purpose; only the owner can approve, by approving this exact text in chat)_
