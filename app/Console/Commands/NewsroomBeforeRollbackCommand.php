<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\Newsroom\NewsroomAccount;
use Illuminate\Console\Command;

/**
 * Run on the server BEFORE rolling the code back to an image older than the automated newsroom release (for example
 * sha-dd125820138a). Those images do not know the role value "ai_desk": reading such a users row throws, which breaks
 * the staff screen, review requests and complaint notifications. This command leaves no row with that role: a
 * converted account gets its former role back, a created one becomes an inactive reader (NewsroomAccount::
 * releaseForRollback). Without --confirm it only reports. Undo (if the rollback is not done after all):
 * `php artisan newsroom:account` (or `--convert=<id> --confirm` for a converted account).
 */
class NewsroomBeforeRollbackCommand extends Command
{
    protected $signature = 'newsroom:before-rollback {--confirm : make the changes (otherwise report only)}';

    protected $description = 'Release the automated newsroom system account so an older image can run (run before a code rollback)';

    public function handle(AuditLogger $audit): int
    {
        $confirm = (bool) $this->option('confirm');
        $changes = NewsroomAccount::releaseForRollback(! $confirm);
        if ($changes === []) {
            $this->info('No account has the role ai_desk: an older image can run.');

            return self::SUCCESS;
        }
        foreach ($changes as $change) {
            $this->line('User #'.$change['id'].': role ai_desk -> '.$change['to'].($change['to'] === NewsroomAccount::RELEASED_ROLE ? ' (switched off)' : ' (its role before conversion)').'.');
        }
        if (! $confirm) {
            $this->warn('Nothing changed. Run again with --confirm before rolling the code back.');

            return self::SUCCESS;
        }
        foreach ($changes as $change) {
            $audit->record('newsroom.account_released', 'User #'.$change['id'], ['to' => $change['to'], 'by' => 'console']);
        }
        $this->info('Done. No account has the role ai_desk; the newsroom API answers 503 no_account until `php artisan newsroom:account` is run again.');

        return self::SUCCESS;
    }
}
