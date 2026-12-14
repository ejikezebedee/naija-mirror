# Google integration: what is built, and what the owner does

SEO programme, phase 12. Everything here is built and tested against simulated Google responses. **None of it is switched on.** Each part starts working only after the owner does the step listed for it. No paid service is needed; the free quotas are far above what the site uses.

## What exists

| Part | What it reads | Where it shows | State |
|---|---|---|---|
| Search Console, pages | Clicks, impressions, CTR, average position by date and page (final data only) | Admin → Analytics, section 3; CSV export | Built earlier. Waits for the Google connection. |
| Search Console, queries | The same figures by search words, device and country. Google leaves out rare searches, so totals are lower than by page. | Analytics, section 3b; CSV export | New. Waits for the Google connection. |
| Search Console, sitemaps | Each submitted sitemap: when Google last read it, the number of addresses, warnings and errors | Analytics, section 3b | New. Waits for the Google connection. |
| GA4 | Views, sessions and engaged sessions by page path | Analytics, section 4 | Built earlier. Waits for the Google connection and a GA4 property. |
| PageSpeed Insights | Field data: real Chrome users over 28 days, 75th percentile, for the page or the whole site. Lab data: one simulated load. Stored separately. | Analytics, "Page speed (Core Web Vitals)" | New. Waits for an API key. |

All the Search Console and GA4 imports use one read-only Google connection (scopes `webmasters.readonly` and `analytics.readonly`). They run daily at 06:15 with `analytics:sync`, or on demand from Admin → Integrations. PageSpeed runs on Mondays at 05:40 with `seo:pagespeed`, and only once a key is saved.

## Owner actions

### 1. Connect Search Console (and, if wanted, GA4)

The site's own Search Console property `sc-domain:thenaijamirror.com` is already verified (DNS record, which must never be deleted), and the sitemaps are submitted. What is missing is the app's own read-only connection.

1. In Google Cloud Console (console.cloud.google.com), with the Google account that owns the Search Console property, create a project, for example "Naija Mirror reporting". The free tier is enough. Do not add billing.
2. In APIs & Services, enable the **Google Search Console API**. For GA4, also enable the **Google Analytics Data API**.
3. Under OAuth consent screen (Google Auth Platform), choose the audience:
   - If the account is a Google Workspace account, choose **Internal**. Nothing else is needed.
   - Otherwise choose **External**, add yourself as a test user, and then set the publishing status to **In production** (Audience → Publish app). Do not leave it in **Testing**: a Testing app that asks for these scopes gets sign-ins that expire after 7 days, so the daily sync would stop every week and need a new Connect. You do not need Google's verification for an app only you use. Google shows an "unverified app" warning on the consent screen; as the owner, choose Advanced → continue.
   (Google's own rule on 7-day refresh tokens for apps in Testing: developers.google.com/identity/protocols/oauth2#expiration.)
4. Under Credentials, create an **OAuth client ID** of type **Web application**. As the authorised redirect URI, add exactly what Admin → Integrations shows, normally `https://thenaijamirror.com/admin/integrations/google/callback`.
5. Put these into the server's environment in Coolify. They are secrets, so never send them in chat or by email.
   - `GOOGLE_CLIENT_ID`
   - `GOOGLE_CLIENT_SECRET`
   - `GOOGLE_SEARCH_CONSOLE_PROPERTY=sc-domain:thenaijamirror.com`
   - for GA4 only: `GOOGLE_GA4_PROPERTY_ID` (the numeric property id)
   Then redeploy, so the settings take effect.
6. Sign in to the newsroom as owner and open **Admin → Integrations**. Press **Connect Google** and accept Google's read-only consent screen.
7. Press **Sync Search Console**, **Sync search queries** and **Sync sitemap status** once. After that, the daily run keeps them current. The first import goes back `GOOGLE_BACKFILL_DAYS` days (default 90; Search Console keeps 16 months). Imported Search Console rows older than `GOOGLE_DATA_RETENTION_MONTHS` (default 16, the same as Search Console; 0 keeps them for ever) are deleted by `analytics:prune`.

To stop: **Disconnect and revoke** on the same page. This revokes Google's token. Imported figures are kept.

Before connecting GA4, check that the privacy notice describes it and that GA4 loads only after consent, as it does today. Search Console sends no visitor data anywhere: it only reads Google's own figures about the site.

### 2. Save a PageSpeed Insights API key

1. In the same Google Cloud project, enable the **PageSpeed Insights API**.
2. Under Credentials, choose **Create credentials → API key**. Then **Edit API key → API restrictions → Restrict key**, and tick only PageSpeed Insights API.
3. In **Admin → Integrations → Google PageSpeed Insights**, paste the key and press **Save key**.
   - It is stored encrypted with the app key and never shown again.
   - It is not written to the audit log.
   - It is sent to Google in a request header, not in an address.
4. Optional: on the server, run `php artisan seo:pagespeed` for a first reading now, instead of waiting for Monday.
5. The same panel shows the time of the last reading and, if Google refused one (wrong key, API not enabled, quota used up), the reason. Only the HTTP status and Google's one-word error code are kept, never the key.

Only this site's own `https://thenaijamirror.com` pages can be measured; any other address is refused before anything is sent. By default the weekly reading measures three pages: the home page, the newest story and the busiest section. It is rate-limited to 6 requests a minute.

To stop: **Remove key**. Earlier readings are kept.

## What the figures mean (and do not)

- Search Console figures are Google's own and arrive about three days late. They show visibility, not a forecast. Nothing here promises a ranking.
- Field data from PageSpeed exists only for pages, or for the site, once enough Chrome users have visited. Otherwise the table says "no field data". The lab numbers change from run to run. The lab test in `tests/perf` (14 December 2026: LCP 0.8 to 1.6 s on a slow simulated phone, CLS 0) is also lab data. Neither is a measurement of real readers.
- GA4 counts only visitors who accepted analytics cookies, so it is lower than the site's own reader counts.

## Not built

- **Google Indexing API:** Google allows it only for job postings and livestream videos, not news.
- **Writing to Search Console** (submitting sitemaps, removals): the connection is read-only on purpose. Sitemaps are already submitted, and `robots.txt` lists them.
- **CrUX History API:** the weekly PageSpeed readings build their own history.
