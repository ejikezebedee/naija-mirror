# Release acceptance checklist (all pending until verified)

- [ ] Composer resolution/lock, framework boot, migrations, seed and staff setup on SQLite and intended MySQL/MariaDB version.
- [ ] PHP unit/feature and browser tests, including unauthorized access, CSRF, rate limiting, session rotation, draft/schedule/archive visibility, noindex and sitemap filters, concurrent article edits, escaped content, malformed requests, database failure, RSS and XML parsing.
- [ ] Author/editor role separation, MFA and recovery, explicit publication approval, upload sanitization and secure storage, audit export/retention.
- [ ] Public and dashboard responsive behavior, keyboard and screen-reader flows, WCAG audit, mobile layout, real content with licensed images.
- [ ] Google structured-data tests, no duplicate canonical paths, large sitemap handling, crawlability, real field performance, approved policy pages; indexing off until sign-off.
- [ ] Search Console and analytics integration with source timestamps and privacy consent, bot-filtered reporting with clear definitions. No dummy metrics in production.
- [ ] Staging access restrictions, production TLS, trusted hosts, separate secrets, database backup/restore drill, deployment/rollback runbook, monitoring, dependency review and threat model.
