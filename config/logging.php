<?php

use App\Logging\WithoutAddresses;
use Monolog\Handler\StreamHandler;

return [
    'default' => env('LOG_CHANNEL', 'stack'),

    'deprecations' => ['channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'), 'trace' => false],

    // Security events (failed sign-ins, lockouts, role changes) for alerting.
    'security_channel' => env('LOG_SECURITY_CHANNEL', 'security'),

    'channels' => [
        'stack' => ['driver' => 'stack', 'channels' => explode(',', (string) env('LOG_STACK', 'daily')), 'ignore_exceptions' => false],
        'single' => ['driver' => 'single', 'tap' => [WithoutAddresses::class], 'path' => storage_path('logs/laravel.log'), 'level' => env('LOG_LEVEL', 'warning'), 'replace_placeholders' => true],
        'daily' => ['driver' => 'daily', 'tap' => [WithoutAddresses::class], 'path' => storage_path('logs/laravel.log'), 'level' => env('LOG_LEVEL', 'warning'), 'days' => (int) env('LOG_DAILY_DAYS', 14), 'replace_placeholders' => true],
        'security' => ['driver' => 'daily', 'tap' => [WithoutAddresses::class], 'path' => storage_path('logs/security.log'), 'level' => 'info', 'days' => (int) env('LOG_SECURITY_DAYS', 90), 'replace_placeholders' => true],
        'stderr' => ['driver' => 'monolog', 'tap' => [WithoutAddresses::class], 'level' => env('LOG_LEVEL', 'warning'), 'handler' => StreamHandler::class, 'with' => ['stream' => 'php://stderr'], 'processors' => [\Monolog\Processor\PsrLogMessageProcessor::class]],
        'null' => ['driver' => 'monolog', 'handler' => \Monolog\Handler\NullHandler::class],
    ],
];
