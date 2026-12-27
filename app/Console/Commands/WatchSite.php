<?php

namespace App\Console\Commands;

use App\Services\Health\SiteHealth;
use Illuminate\Console\Command;

final class WatchSite extends Command
{
    protected $signature = 'site:watch';

    protected $description = 'Email the office when jobs fail or wait, many sign-ins fail, or the same fault comes again and again';

    public function handle(SiteHealth $health): int
    {
        $this->info($health->tell().' email(s) sent.');

        return self::SUCCESS;
    }
}
