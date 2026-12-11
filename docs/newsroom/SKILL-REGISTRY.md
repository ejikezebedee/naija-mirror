# Newsroom skill registry (NM-NEWS-P1)

Review date 2026-12-11. Kind of research: targeted source inspection plus static pattern scanning of three cloned repositories
(depth 50, git hooks off). Nothing from them was run, installed or registered. Native Windows: no sandbox is claimed.
Review performed by a Claude subagent; checked by the coordinating session (the adopted files were re-scanned before copying).
This is not independent verification.

## Pinned sources

| Repository | Commit | Date | Licence |
|---|---|---|---|
| jamditis/claude-skills-journalism | a3571988d7be4e9d70e677006e313e72fe4e8328 | 2026-12-09 | MIT, (c) 2025 Joe Amditis |
| AgriciDaniel/claude-seo | b209a0976b2bf5b1363c537c2505a53c2680316f | 2026-12-01 | MIT (FLOW prompts CC BY 4.0; `content_humanize` CC BY-SA derived) |
| AgriciDaniel/claude-blog | cb1e6b6006a902424e72820e25b5a5b37ab25825 | 2026-12-02 | MIT (blog-flow CC BY 4.0) |

Rule: only SKILL.md text and markdown references may be taken, credited, with the MIT notice kept in
`newsroom-plugin/THIRD_PARTY_NOTICES.md`. No scripts, hooks, installers or MCP servers. Re-review before moving to a newer commit.

## Findings

| ID | Severity | Where | Finding | Decision |
|---|---|---|---|---|
| B-1 | HIGH | claude-blog `blog-notebooklm` (`auth_manager.py:203-207`, `browser_session.py:51-135`) | Drives a real Google account, stores session cookies and browser profile on disk, uses a stealth browser with fake human input to evade bot detection | REJECT |
| J-1 | MEDIUM | journalism `autocontext` hooks (`session-start.sh:57`) | Captured prompts fed to a hidden `claude -p`; results saved into git-tracked files | REJECT |
| J-2 | MEDIUM | journalism `unattended-agent-runs` → `wake.reference.py:70` | Launcher uses permission bypass and Telegram notifications | REJECT |
| J-3 | MEDIUM | journalism `content-access` (`SKILL.md:316-330, 501-512`) | Paywall-overlay bookmarklet; reading paywalled articles via Archive.today | REJECT those parts |
| S-1 | MEDIUM | claude-seo `hooks/hooks.json` | Global hooks run third-party code on every file operation in every project | Never install the plugin |
| S-2 | MEDIUM | claude-seo `validate-schema.py:298-309` | Flags ClaimReview as critical; our `SchemaBuilder.php` emits ClaimReview for fact-checks | Conflict; we keep ClaimReview |
| S-3 | MEDIUM | claude-seo `skills/seo/SKILL.md:159-170` | Tells the agent to add a paid-community promo footer to deliverables | REJECT |
| S-4 | MEDIUM | claude-seo extensions | Paid API keys stored in plain text in `~/.claude.json`; community npx MCP servers | REJECT (also paid) |
| B-3 | MEDIUM | claude-blog `blog-cluster` | 5–15 posts written without approval: content-farm pattern | REJECT |
| Others | LOW/INFO | see review transcript | Public Vercel sharing, self-update commands, Indexing API for non-job pages, AI-phrasing "humanizer", `no-ai-attribution` hook (conflicts with our attribution and disclosure rules) | REJECT |

No obfuscated payloads, pipe-to-shell, hidden Unicode or agent-targeted injection text were found outside test fixtures.

## Registry

| # | Skill | Source | Verdict | Status in our plugin |
|---|---|---|---|---|
| 1 | source-verification (+ 9 references) | journalism `journalism-core/skills/source-verification/` | ADOPT (text) | **Integrated** as `skills/source-verification`, credited, Naija Mirror notes appended; used by reporter and verifier |
| 2 | data-journalism | journalism | ADOPT (text) | Not yet integrated (not needed for daily news) |
| 3 | photo-metadata (text only, not `embed.py`) | journalism | ADOPT (text) | Not yet integrated; our `copyright-guard` covers licensing |
| 4 | web-archiving | journalism | ADOPT (text) | Not yet integrated |
| 5 | fact-check-workflow, crisis-communications | journalism | ADAPT | Covered by our own `verification-protocol`; adaptation pending |
| 6 | newsroom-style, ai-writing-detox (clarity only, never to hide AI use), editorial-workflow | journalism | ADAPT | Covered by our own `editorial-style`; adaptation pending |
| 7 | social-media-intelligence, page-monitoring, interview-prep / foia-requests (Nigerian law), interview-transcription, newsletter-publishing | journalism | ADAPT | Later; need Nigerian legal rewrite or Owner-approved providers |
| 8 | pre-publication hook recipes | journalism `hooks/*.md` | ADAPT as checklist text | Folded into `newsroom-package` gates and the verifier |
| 9 | seo-sitemap (news rules), seo-schema + publisher (NewsArticle), seo-technical, seo-images, seo-google notes, seo-content (E-E-A-T part) | claude-seo | ADAPT (content only) | Covered by our own `google-news-seo`; the site already emits NewsArticle, news sitemap and ClaimReview |
| 10 | blog-factcheck, blog-repurpose (drafts only), researcher source tiers | claude-blog | ADAPT | Source tiers folded into our `source-intelligence`; blog-factcheck's "URL actually contains the claim" check is done by our verifier and server gate G1/G4 |
| — | everything else | all three | REJECT | — |

## Our own skills (gaps none of the three repos cover)

`newsroom-package` (format and gates G1–G8), `verification-protocol`, `editorial-style` (neutrality, opinion labelling, corrections),
`copyright-guard` (originality, quote limits, Commons licences), `google-news-seo`, `source-intelligence` (Nigerian, African and
international tiers, state media, world rotation), `untrusted-content` (prompt-injection defence).

## Open items

- O1: the `seo-cockpit` plugin listed in the claude-seo marketplace was not inspected.
- O2: dependency trees (npm, pip) were not audited.
- O3: still missing: a Nigerian legal-context skill (defamation, Cybercrimes Act 2015, NDPA 2023, FOI Act 2011, Copyright Act 2022).
- O4: date-sensitive Google claims (ClaimReview display, News inclusion) to re-check before adapting SEO text.
