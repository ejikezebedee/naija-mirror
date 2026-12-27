<?php

namespace App\Console\Commands;

use App\Services\Shop\BackInStock;
use Illuminate\Console\Command;

class TellBackInStock extends Command
{
    protected $signature = 'shop:back-in-stock';

    protected $description = 'Email visitors who asked for it that a size can be bought again, and delete wishes whose time is over';

    public function handle(BackInStock $back): int
    {
        // The promise of the privacy page comes first.
        $gone = $back->prune();
        $this->info($back->tell().' told, '.$gone.' deleted.');

        return self::SUCCESS;
    }
}
