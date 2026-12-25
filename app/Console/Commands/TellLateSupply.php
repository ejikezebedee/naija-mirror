<?php

namespace App\Console\Commands;

use App\Services\Shop\Suppliers\LateWork;
use Illuminate\Console\Command;

class TellLateSupply extends Command
{
    protected $signature = 'shop:supply-late';

    protected $description = 'Tell the office once about supplier orders and production jobs that are late';

    public function handle(LateWork $late): int
    {
        $this->info($late->tell().' told.');

        return self::SUCCESS;
    }
}
