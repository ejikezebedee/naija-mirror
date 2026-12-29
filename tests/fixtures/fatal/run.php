<?php

// A page that PHP stops by its time limit while the footer is being made. Run by FatalErrorPageTest in a program of its own, because such an end cannot be caught.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

chdir(dirname(__DIR__, 3));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->instance('request', Request::create('/x'));
$app->make(Kernel::class)->bootstrap();

function runsForEver(): void
{
    set_time_limit(1);
    while (true) {
        md5('x');
    }
}

view()->addLocation(__DIR__);
echo view('page')->render();
