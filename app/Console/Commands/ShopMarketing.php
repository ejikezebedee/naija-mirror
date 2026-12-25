<?php

namespace App\Console\Commands;

use App\Services\Shop\Loyalty;
use App\Services\Shop\Rewards;
use Illuminate\Console\Command;

/** The daily work behind points and commissions. */
class ShopMarketing extends Command
{
    protected $signature = 'shop:marketing';

    protected $description = 'Write points and commissions that are missing, and end points nobody used in time';

    public function handle(): int
    {
        Rewards::catchUp();
        if (Loyalty::ready()) {
            Loyalty::expire();
        }

        return self::SUCCESS;
    }
}
