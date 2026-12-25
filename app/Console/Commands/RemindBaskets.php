<?php

namespace App\Console\Commands;

use App\Services\Shop\Reminders;
use Illuminate\Console\Command;

class RemindBaskets extends Command
{
    protected $signature = 'shop:remind';

    protected $description = 'Email customers who asked for it about a cart they left a day ago (nothing while the owner keeps it closed)';

    public function handle(Reminders $reminders): int
    {
        $this->info($reminders->send().' sent.');

        return self::SUCCESS;
    }
}
