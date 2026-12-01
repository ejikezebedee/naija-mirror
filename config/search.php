<?php

return [
    // "meilisearch" uses the self-hosted Meilisearch service for ranking (typo-tolerant, relevance-ordered);
    // "database" uses MariaDB full-text search. Either way every result is checked against the database
    // (published, past its publication time and any embargo) before it is shown, and if Meilisearch cannot be
    // reached the database search answers instead.
    'driver' => env('SEARCH_DRIVER', 'database'),

    'meilisearch' => [
        'host' => rtrim((string) env('MEILISEARCH_HOST', 'http://meilisearch:7700'), '/'),
        'key' => env('MEILISEARCH_KEY'),
        'index' => env('MEILISEARCH_INDEX', 'articles'),
        // Search must stay fast: a slow or unavailable search service falls back to the database (and is skipped
        // for a minute after a failure).
        'timeout' => (float) env('MEILISEARCH_TIMEOUT', 1),
        // How many ranked results are taken from Meilisearch (then filtered and paginated from the database): the
        // best 500 matches, which is 25 pages; very broad words do not list older matches beyond that.
        'max_hits' => 500,
    ],
];
