# Automated newsroom quality checks

Both engines call the same Laravel preflight, submission and publication gates. The final check runs inside the existing publication lock. Existing source checks, approval rules, rate limits, pauses and verification hashes stay in force. No new AI provider, credentials, background process or schema change is required.

## Reading the monitor

The Automated newsroom screen requests a fresh, permission-protected panel every 45 seconds while visible. UTC times show the last completed collection, the next scheduled collection (60 seconds after completion in both current engine loops), and the last new publication separately. An overdue engine or a failed connection is labelled. A collection may find no publishable story.

The dashboard and application log alert on new, published packages. Changes and stories held for review do not count towards these rolling windows. Each engine has a ten-minute log cooldown. Alerts do not change the daily limit or stop an engine.

| Engine | In 10 minutes | In 60 minutes |
| --- | ---: | ---: |
| Live newsroom | 12 | 30 |
| Football | 4 | 8 |

## Reading a quality report

Start at 100 and subtract the weights shown for each finding, with a floor of zero. The result is a triage aid. It cannot certify facts. Failed mandatory gates still prevent publication. The gate report stores the result for the copy checked at that point. A recheck of an older submission does not alter it or the published article.

* Impossible counts and percentages, and identical substantive copy with matching topics, can refuse an individual story without incrementing the engine-wide refusal streak. A failure at an original gate retains its original consequences.
* Other findings ask an editor to compare the cited passages, look for copied or inconsistent evidence, check a statistical relationship, explain an unnamed directive, review an off-topic standfirst or inspect an earlier story. Check attributed statements against their original context.
* Evidence checks compare supplied claims to source excerpts and matching sentences within the first 18,000 visible characters of grounded English pages. The original source, corroboration and independent verification gates still apply. The extra check uses text already fetched at submission and retains only the findings. Historical rechecks use saved excerpts. These checks cannot infer hidden ownership, translate all languages or guarantee that different reports are true.
* The supplementary overlap check compares up to 160 visible articles published over the last 72 hours. Bodies over 32,000 bytes are omitted from full-copy matching. The existing title and URL checks use their original window.
* A failed supplementary check yields an unavailable score. It never replaces a mandatory gate. Review the application log and the original gate report.

## Release notes

Base image revision 30ad372ca4b2. The standard Coolify script restarts the entire service, so this release requires a non-interrupting code rollout, staging first. Keep the existing PHP server, publishers, queues and database running. Verify the base file checksums and install supporting classes before switches to calling code. Invalidate affected PHP and Blade caches and verify the live engine clocks, admin permissions and public health. No migrations are needed. A future release must retain these changes in its source.

The one-off correction utility in tools runs in read-only mode by default. It checks revision history and notices for articles 1028, 1074 and 1075. The corrected Aliyu Baba headline also required a new football cover through the existing media service.
