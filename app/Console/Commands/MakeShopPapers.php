<?php

namespace App\Console\Commands;

use App\Services\Shop\Finance\Documents;
use Illuminate\Console\Command;

/** Makes the papers that are missing, each once, and removes the content of those whose time is over. */
class MakeShopPapers extends Command
{
    protected $signature = 'shop:papers';

    protected $description = 'Make the receipts and invoices of the shop that are missing';

    public function handle(Documents $documents): int
    {
        $done = $documents->run();
        $documents->prune();
        $this->info($done['made'].' made, '.$done['failed'].' failed.');

        return $done['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
