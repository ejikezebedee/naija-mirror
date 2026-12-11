<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Article;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\NewsroomAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The automated newsroom's system account (byline "The Naija Mirror Newsroom").
 *
 * Without options: create it if missing (idempotent).
 *
 * --convert=<user id>: migration path for the editor account the old unattended runs used (production user 2, named
 * "The Naija Mirror Newsroom"): it becomes the system account (role ai_desk, cannot sign in: random password, sessions
 * ended) and every story it wrote is marked ai_generated through ArticleWorkflow (revision, snapshot, audit). Guarded:
 * the user's name must be the newsroom byline (or --name-ok), no other system account may exist, and nothing changes
 * without --confirm (without it the command only reports what it would do). Running it again changes nothing more.
 * Never run automatically.
 */
class NewsroomAccountCommand extends Command
{
    protected $signature = 'newsroom:account {--convert= : id of an existing user to turn into the system account} {--confirm : make the changes (otherwise report only)} {--name-ok : allow a user whose name is not the newsroom byline}';

    protected $description = 'Create (or convert an existing user into) the automated newsroom system account';

    public function handle(NewsroomAccount $account, ArticleWorkflow $workflow, AuditLogger $audit): int
    {
        if ($this->option('convert') === null) {
            $existed = $account->find() !== null;
            $user = $account->ensure();
            if (! $existed) {
                // The owner's console action: no actor (never the account itself), the context says where it came from.
                $audit->record('newsroom.account_created', $user, ['by' => 'console']);
            }
            $this->info(($existed ? 'The system account exists' : 'System account created').': user #'.$user->id.' "'.$user->name.'" (role ai_desk, cannot sign in).');

            return self::SUCCESS;
        }

        $user = User::query()->find((int) $this->option('convert'));
        if ($user === null) {
            $this->error('No user with that id.');

            return self::FAILURE;
        }
        $byline = (string) config('newsroom_api.account.name');
        if ($user->name !== $byline && ! $this->option('name-ok')) {
            $this->error('User #'.$user->id.' is named "'.$user->name.'", not "'.$byline.'". Check the id, or pass --name-ok.');

            return self::FAILURE;
        }
        $other = $account->find();
        if ($other !== null && (int) $other->id !== (int) $user->id) {
            $this->error('Another system account already exists (user #'.$other->id.'). Only one may exist.');

            return self::FAILURE;
        }
        if (! in_array($user->role, [Role::Editor, Role::AiDesk], true)) {
            $this->error('User #'.$user->id.' has the role '.$user->role->value.'; only an editor account can be converted.');

            return self::FAILURE;
        }

        $stories = Article::query()->where('user_id', $user->id)->where('ai_generated', false)->orderBy('id')->get();
        $this->line('User #'.$user->id.' "'.$user->name.'": role '.$user->role->value.($user->is_system ? ', already a system account' : '').'.');
        $this->line($stories->count().' story(ies) by this user are not yet marked as written by AI.');
        if (! $this->option('confirm')) {
            $this->warn('Nothing changed. Run again with --confirm to convert the account and mark the stories.');

            return self::SUCCESS;
        }

        if ($user->role !== Role::AiDesk || ! $user->is_system) {
            DB::transaction(function () use ($user, $audit) {
                $from = $user->role->value;
                $user->forceFill([
                    'role' => Role::AiDesk->value,
                    'is_system' => true,
                    'password' => Str::random(64),
                    'remember_token' => null,
                    'session_epoch' => $user->session_epoch + 1,
                ])->save();
                $audit->record('newsroom.account_converted', $user, ['from' => $from, 'by' => 'console']);
            });
        }
        $user->refresh();
        $marked = 0;
        foreach ($stories as $story) {
            $workflow->markAiGenerated($user, $story);
            $marked++;
        }
        $this->info('User #'.$user->id.' is now the system account; '.$marked.' story(ies) marked as written by AI.');

        return self::SUCCESS;
    }
}
