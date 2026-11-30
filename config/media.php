<?php

return [
    'max_upload_kb' => (int) env('MEDIA_MAX_UPLOAD_KB', 15360),

    // Decompression-bomb guard: refuse images above this many pixels before decoding.
    'max_pixels' => (int) env('MEDIA_MAX_PIXELS', 40000000),
    'min_width' => 320,

    'accepted_mimes' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],

    // Derivative widths (never upscaled). Formats are produced when the GD build supports them.
    'widths' => [480, 800, 1200, 1600],
    'formats' => ['avif', 'webp', 'jpeg'],
    'quality' => ['avif' => 52, 'webp' => 78, 'jpeg' => 82],

    // Malware scanning via ClamAV (clamd). When no scanner is configured, uploads are marked
    // "unavailable" and cannot be approved unless MEDIA_ALLOW_UNSCANNED is true.
    'clamav' => [
        'enabled' => (bool) env('CLAMAV_ENABLED', false),
        'host' => env('CLAMAV_HOST', '127.0.0.1'),
        'port' => (int) env('CLAMAV_PORT', 3310),
        'timeout' => (int) env('CLAMAV_TIMEOUT', 30),
    ],
    'allow_unscanned' => (bool) env('MEDIA_ALLOW_UNSCANNED', in_array(env('APP_ENV'), ['local', 'testing'], true)),
];
