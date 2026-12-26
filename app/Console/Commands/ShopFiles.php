<?php

namespace App\Console\Commands;

use App\Services\Shop\Files\FileRights;
use Illuminate\Console\Command;

class ShopFiles extends Command
{
    protected $signature = 'shop:files';

    protected $description = 'Tell buyers who asked for it about a new version of a file they bought';

    public function handle(FileRights $rights): int
    {
        $this->info($rights->tellNews().' told.');

        return self::SUCCESS;
    }
}
