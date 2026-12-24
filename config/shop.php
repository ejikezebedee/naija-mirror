<?php

return [
    // Customers' pictures are refused while less than this is free on the disk, so the newsroom always has room.
    'studio_free_bytes' => (int) env('SHOP_STUDIO_FREE_BYTES', 5 * 1024 ** 3),

    // Seconds a customer waits for a turn when others' pictures are being worked on.
    'studio_wait' => 8,
];
