<?php

namespace App\Console\Commands;

use App\Models\NewsroomToken;
use App\Services\AuditLogger;
use App\Services\NewsEngine\NewsEngine;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tokens for the automated newsroom API. Created and revoked only here, on the server, by the owner. The secret is
 * printed once at creation and stored only as a sha256 hash; `list` never shows it, and it is never logged or audited.
 *
 * Separation of duties: `--role=research|verify|publish` gives exactly that role's scopes (config
 * newsroom_api.token_roles). A token whose scopes combine two roles' duties (submitting, verifying, publishing) is
 * refused. `--plain` prints the secret alone on standard output (messages go to standard error), for piping into the
 * token file.
 */
class NewsroomTokenCommand extends Command
{
    protected $signature = 'newsroom:token
        {action : create, list or revoke}
        {name? : the token name (create, revoke)}
        {--role= : research, verify or publish: the scopes of that role (create)}
        {--scopes= : comma-separated scopes for create, instead of --role (see config newsroom_api.scopes)}
        {--days=90 : days until the token expires (0 = never)}
        {--plain : create only: print the secret alone on standard output, nothing else}';

    protected $description = 'Create, list or revoke automated newsroom API tokens';

    public function handle(AuditLogger $audit): int
    {
        return match ((string) $this->argument('action')) {
            'create' => $this->create($audit),
            'list' => $this->listTokens(),
            'revoke' => $this->revoke($audit),
            default => $this->failWith('Unknown action. Use create, list or revoke.'),
        };
    }

    private function create(AuditLogger $audit): int
    {
        $name = trim((string) $this->argument('name'));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{1,79}$/i', $name) !== 1) {
            return $this->failWith('Give a name of 2-80 letters, digits, ".", "_" or "-" (for example research-pc).');
        }
        if (NewsroomToken::query()->where('name', $name)->exists()) {
            return $this->failWith('A token with that name already exists. Revoke it or choose another name.');
        }
        $roles = (array) config('newsroom_api.token_roles');
        $role = $this->option('role');
        if ($role !== null && $this->option('scopes') !== null) {
            return $this->failWith('Give either --role or --scopes, not both.');
        }
        if ($role !== null) {
            if (! isset($roles[$role])) {
                return $this->failWith('--role must be one of: '.implode(', ', array_keys($roles)).'.');
            }
            $scopes = array_values((array) $roles[$role]);
        } else {
            $scopes = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->option('scopes'))))));
        }
        $known = (array) config('newsroom_api.scopes');
        $unknown = array_diff($scopes, $known);
        if ($scopes === [] || $unknown !== []) {
            return $this->failWith('Give --role ('.implode(', ', array_keys($roles)).') or --scopes as a comma-separated list of: '.implode(', ', $known).'.');
        }
        if (($conflict = NewsroomToken::scopeConflict($scopes)) !== null) {
            return $this->failWith('Refused: '.$conflict.'. Create one token per role with --role=research, --role=verify and --role=publish.');
        }
        // Checked as text before it becomes a number: (int) turns "ninety" into 0 (a token that never expires) and "9O"
        // into 9, silently.
        $daysOption = trim((string) $this->option('days'));
        if (preg_match('/^\d{1,4}$/', $daysOption) !== 1 || (int) $daysOption > 3650) {
            return $this->failWith('--days must be a whole number between 0 (never expires) and 3650.');
        }
        $days = (int) $daysOption;

        [$token, $secret] = NewsroomToken::issue($name, $scopes, $days > 0 ? $days : null);
        // The audit entry names the token, never its secret. It is the owner's console action, not the newsroom's: no
        // user is recorded as the actor (never the system account), and the context says it came from the console.
        $audit->record('newsroom.token_created', 'Newsroom token #'.$token->id, ['name' => $name, 'role' => $token->role(), 'scopes' => implode(',', $scopes), 'days' => $days, 'by' => 'console']);

        if ($this->option('plain')) {
            $this->warnings($name);
            $this->output->writeln($secret, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        $this->info('Token "'.$name.'" ('.$token->role().') created with scopes: '.implode(', ', $scopes).'.'.($token->expires_at ? ' It expires on '.$token->expires_at->toDateString().'.' : ' It never expires.'));
        if (NewsEngine::apart()) {
            $this->line('It works for the '.self::engine($name).match (self::engine($name)) {
                'football engine' => ' (Transfer Mirror only).',
                'live newsroom' => ' (everything but Transfer Mirror).',
                default => '.',
            });
        }
        $this->warnings($name);
        $this->line('Copy it now into the token file on the newsroom PC. It is shown only this once and cannot be recovered:');
        $this->line($secret);

        return self::SUCCESS;
    }

    private function listTokens(): int
    {
        $apart = NewsEngine::apart();
        $tokens = NewsroomToken::query()->orderBy('id')->get();
        $rows = $tokens->map(fn (NewsroomToken $t) => [
            $t->id, $t->name, $t->role(), ...($apart ? [self::engine($t->name)] : []), implode(',', $t->scopes ?? []), $t->expires_at?->toDateString() ?? 'never',
            $t->last_used_at?->toDateTimeString() ?? 'never', $t->revoked_at ? 'revoked '.$t->revoked_at->toDateString() : ($t->refusal() ?? 'active'),
        ])->all();
        $this->table(['#', 'Name', 'Role', ...($apart ? ['Engine'] : []), 'Scopes', 'Expires', 'Last used', 'State'], $rows);
        foreach ($tokens->whereNull('revoked_at') as $token) {
            $this->warnings($token->name);
        }

        return self::SUCCESS;
    }

    /** For which of the two engines a key of this name works. */
    private static function engine(string $name): string
    {
        return NewsEngine::unclear($name) ? 'neither engine' : NewsEngine::behind($name)->word('who');
    }

    /** Says what is probably a slip in the name of a key; with --plain on standard error, like every other message. */
    private function warnings(string $name): void
    {
        $says = NewsEngine::unclear($name) ? '"'.$name.'" fits both engines (NEWS_ENGINE_TOKEN_NAME and NEWS_ENGINE_FOOTBALL_TOKEN_PREFIX), so it may only read.' : NewsEngine::nearly($name);
        if ($says !== null) {
            ($this->option('plain') ? $this->output->getErrorStyle() : $this->output)->writeln('<comment>Careful: '.OutputFormatter::escape($says).'</comment>');
        }
    }

    private function revoke(AuditLogger $audit): int
    {
        $token = NewsroomToken::query()->where('name', (string) $this->argument('name'))->first();
        if ($token === null) {
            return $this->failWith('No token with that name.');
        }
        if ($token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now()])->save();
            $audit->record('newsroom.token_revoked', 'Newsroom token #'.$token->id, ['name' => $token->name, 'by' => 'console']);
        }
        $this->info('Token "'.$token->name.'" is revoked.');

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        // With --plain, standard output carries only a secret; messages go to standard error.
        if ($this->option('plain')) {
            $this->output->getErrorStyle()->error($message);
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
