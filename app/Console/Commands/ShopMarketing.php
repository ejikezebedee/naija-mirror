<?php

namespace App\Console\Commands;

use App\Services\Shop\Devices;
use App\Services\Shop\Loyalty;
use App\Services\Shop\Rewards;
use App\Services\Shop\SearchWords;
use Illuminate\Console\Command;

/** The daily work behind points and commissions. */
class ShopMarketing extends Command
{
    protected $signature = 'shop:marketing';

    protected $description = 'Write points and commissions that are missing, end points nobody used in time, and delete old counts of searches';

    public function handle(): int
    {
        SearchWords::prune();
        Devices::forget();
        Rewards::catchUp();
        if (Loyalty::ready()) {
            Loyalty::expire();
        }

        return self::SUCCESS;
    }
}
