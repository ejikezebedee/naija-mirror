<?php

namespace App\Console\Commands;

use App\Services\Shop\Rules\Rules;
use Illuminate\Console\Command;

class ShopRules extends Command
{
    protected $signature = 'shop:rules';

    protected $description = 'Look for what the owner’s shop rules wait for, and do their steps';

    public function handle(Rules $rules): int
    {
        $this->info($rules->run().' done.');

        return self::SUCCESS;
    }
}
