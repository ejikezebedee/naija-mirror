<?php

return [
    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [
        // Private: upload staging and originals. Never web-served.
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],

        // Public: approved, re-encoded media derivatives only. Exposed via `php artisan storage:link`.
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim((string) env('MEDIA_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/storage'), '/'),
            'visibility' => 'public',
            'throw' => true,
            'report' => false,
        ],

        // Offsite audit export target. Configure an S3-compatible bucket before enabling exports in production.
        'audit_exports' => [
            'driver' => env('AUDIT_EXPORT_DRIVER', 'local'),
            'root' => storage_path('app/private/audit-exports'),
            'key' => env('AUDIT_EXPORT_KEY'),
            'secret' => env('AUDIT_EXPORT_SECRET'),
            'region' => env('AUDIT_EXPORT_REGION'),
            'bucket' => env('AUDIT_EXPORT_BUCKET'),
            'endpoint' => env('AUDIT_EXPORT_ENDPOINT'),
            'throw' => true,
        ],
    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
