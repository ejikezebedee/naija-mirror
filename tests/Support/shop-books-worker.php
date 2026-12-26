<?php

// One of several processes that make papers or keep the books at the same moment (Tests\Feature\ShopNumbersInParallelTest).
[, $root, $what, $at] = $argv;
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (config('database.default') !== 'mariadb' || config('database.connections.mariadb.database') !== 'naija_mirror_test') {
    fwrite(STDERR, 'Only for the test database.');
    exit(9);
}
App\Models\ShopOrder::query()->count();
while (microtime(true) < (float) $at) {
    usleep(500);
}
$done = $what === 'papers' ? app(App\Services\Shop\Finance\Documents::class)->run() : app(App\Services\Shop\Finance\Books::class)->run(true);
echo json_encode($done);
