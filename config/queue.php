<?php

return [
    // 'sync' for local development; use 'database' or 'redis' with a supervised worker in production.
    'default' => env('QUEUE_CONNECTION', 'sync'),

    'connections' => [
        'sync' => ['driver' => 'sync'],
        'database' => ['driver' => 'database', 'connection' => env('DB_QUEUE_CONNECTION'), 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 300, 'after_commit' => true],
        'redis' => ['driver' => 'redis', 'connection' => 'default', 'queue' => env('REDIS_QUEUE', 'default'), 'retry_after' => 300, 'block_for' => 5, 'after_commit' => true],
        // Video conversion only (worker: queue:work redis-video --queue=video --timeout=3700 --tries=1). The job's own
        // timeout is media.video_transcode_timeout + 300 (3600 s); retry_after must stay above it.
        'redis-video' => ['driver' => 'redis', 'connection' => 'default', 'queue' => 'video', 'retry_after' => 4000, 'block_for' => 5, 'after_commit' => true],
    ],

    'batching' => ['database' => env('DB_CONNECTION', 'sqlite'), 'table' => 'job_batches'],

    'failed' => ['driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'), 'database' => env('DB_CONNECTION', 'sqlite'), 'table' => 'failed_jobs'],
];
