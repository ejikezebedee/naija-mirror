<?php

return [
    /*
     * Google APIs (Search Console + GA4 Data API), read-only scopes. Nothing connects until the
     * owner creates an OAuth client, sets these values and completes the consent flow in the
     * newsroom (Integrations page). No visitor or account data is sent to Google by this app.
     */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/admin/integrations/google/callback'),
        'search_console_property' => env('GOOGLE_SEARCH_CONSOLE_PROPERTY'),
        'ga4_property_id' => env('GOOGLE_GA4_PROPERTY_ID'),
        'backfill_days' => (int) env('GOOGLE_BACKFILL_DAYS', 90),
        // Imported Search Console rows older than this are deleted by analytics:prune (Search Console itself keeps 16
        // months). 0 keeps them for ever.
        'retention_months' => (int) env('GOOGLE_DATA_RETENTION_MONTHS', 16),
    ],

    /*
     * Client-side GA4 measurement tag. Off by default; loads only after the visitor
     * accepts analytics cookies, and only when the owner has approved and set an ID.
     */
    'ga4_measurement_id' => env('GA4_MEASUREMENT_ID'),
];
