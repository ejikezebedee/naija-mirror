# Political database (module NM-POL-1)

Reference data for parties, people, legislation and elections. Schema: `database/migrations/2026_12_01_000500_politics_data.php`.

## Data policy
Nothing is seeded. Every record is entered by staff, cites an official source and is verified by a named staff member before readers can see it.

## Public pages (`routes/politics.php`)
| Route name | URL |
|---|---|
| `politics.data` | `/politics/data` |
| `politics.data.country` | `/politics/data/countries/{slug}` |
| `politics.data.party` | `/politics/data/parties/{slug}` |
| `politics.data.person` | `/politics/data/people/{slug}` |
| `politics.data.legislation` | `/politics/data/legislation?country=&stage=` |
| `politics.data.bill` | `/politics/data/legislation/{slug}` |
| `politics.data.election` | `/politics/data/elections/{slug}` |

A record is public only when `status = published` AND `verified_at` is set (`EditorialState::scopeLive`). Anything else is a 404. Election result rows are shown only when the row itself has `verified_at`, each with its status in words. Countries have no editorial state and are always listed; their page shows only public child records.

## Newsroom (`/admin/politics`, route names `admin.politics.*`)
Generic CRUD for the five types through `Admin\Politics\Entities` (one definition drives list, form, validation and audit names). No delete. Abilities: `politics.manage` creates, edits, publishes, adds sources, links articles; `politics.verify` verifies (fact-checkers have this only).

Rules enforced server-side:
- Publishing needs `verified_at` and provenance (official URL or a `data_sources` row); otherwise a validation error on `publish`.
- Any change to a record's fields clears its verification. Adding a bill timeline entry clears the bill's verification. Editing a result row clears that row's verification.
- Slugs follow the name until first publication, then never change. Country slugs are fixed at creation.
- Every write is recorded with `AuditLogger` as `politics.<type>.<action>` (`created`, `updated`, `verified`, `published`, `unpublished`, `source_added`, `article_linked`, `article_unlinked`; `politics.bill.event_added`; `politics.result.*`).

## Sitemap
`App\Support\PoliticsSitemap::urls()` yields `['loc', 'lastmod']` for the hub, legislation index, all countries and every public record (cursor based).

## Tests
`php vendor/bin/phpunit tests/Feature/Politics`
