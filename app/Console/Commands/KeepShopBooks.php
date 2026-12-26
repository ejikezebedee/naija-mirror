<?php

namespace App\Console\Commands;

use App\Services\Shop\Finance\Books;
use Illuminate\Console\Command;

/** Writes what happened in the shop into its books. Safe to repeat: nothing is booked twice. */
class KeepShopBooks extends Command
{
    protected $signature = 'shop:books {--all : everything since the shop opened, not only what changed in the last days (daily)}';

    protected $description = 'Book sales, refunds, fees and costs of the shop that are not in its books yet';

    public function handle(Books $books): int
    {
        if (! Books::isOn()) {
            return self::SUCCESS;
        }
        $done = $books->run((bool) $this->option('all'));
        $this->info($done['written'].' written, '.$done['failed'].' failed.');

        return $done['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
