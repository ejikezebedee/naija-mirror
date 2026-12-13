<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Editorial\HubDraftException;
use App\Services\Editorial\HubDraftImporter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Load one reviewed hub draft (docs/newsroom/hub-drafts) into the newsroom. It never publishes: an explainer becomes a
 * DRAFT story (through ArticleWorkflow), a tracker record an UNPUBLISHED, unverified project. Only drafts an editor has
 * marked approved are loaded, under a named, active staff member (--author, never the newsroom system account);
 * --dry-run checks a draft and writes nothing. Run by a person, never automatically.
 *
 *   php artisan hub-drafts:import article docs/newsroom/hub-drafts/nigeria-elections-explained/how-voting-works-at-your-polling-unit.md --author=12
 *   php artisan hub-drafts:import tracker imo-2026-owerri-okpala-owerrinta-road --author=12
 */
class HubDraftsImportCommand extends Command
{
    protected $signature = 'hub-drafts:import
        {kind : "article" (an explainer draft file) or "tracker" (a record of the tracker file)}
        {target : the draft file path (article) or the record id (tracker)}
        {--author= : required: user id of the active staff member loading the draft (articles: someone who may create stories, shown as the byline; tracker records: someone who may manage the tracker). Never the newsroom system account}
        {--file= : the tracker file (default docs/newsroom/hub-drafts/tracker-candidates.json)}
        {--dry-run : check the draft and report; write nothing}';

    protected $description = 'Load an approved hub draft as an unpublished draft story or tracker record (never publishes)';

    public function handle(HubDraftImporter $importer): int
    {
        $kind = (string) $this->argument('kind');
        $target = (string) $this->argument('target');
        if (! in_array($kind, ['article', 'tracker'], true)) {
            $this->error('The first argument must be "article" or "tracker".');

            return self::FAILURE;
        }

        if ($kind === 'article') {
            $path = $this->path($target);
            if ($this->option('dry-run')) {
                $read = $importer->readArticle($path);

                return $this->report($read['problems'], $read['approved'], 'Draft "'.($read['meta']['title'] ?? $target).'"');
            }
            $author = $this->author();
            if ($author === null) {
                return self::FAILURE;
            }

            return $this->attempt(function () use ($importer, $path, $author) {
                $article = $importer->importArticle($path, $author);
                $this->info('Loaded as DRAFT story #'.$article->id.' "'.$article->title.'" under the byline of '.$author->name.'. Not published. Open it in the newsroom to review, then publish by the usual path.');
            });
        }

        $file = $this->path((string) ($this->option('file') ?: HubDraftImporter::TRACKER_FILE));
        if ($this->option('dry-run')) {
            $read = $importer->readTracker($file, $target);

            return $this->report($read['problems'], $read['approved'], 'Tracker record "'.$target.'"');
        }
        $author = $this->author();
        if ($author === null) {
            return self::FAILURE;
        }

        return $this->attempt(function () use ($importer, $file, $target, $author) {
            $project = $importer->importTracker($file, $target, $author);
            $this->info('Loaded as UNPUBLISHED tracker record #'.$project->id.' "'.$project->title.'". A different staff member must verify it before it can be published.');
        });
    }

    /** The staff member named by --author, or null after reporting why there is none. */
    private function author(): ?User
    {
        $id = $this->option('author');
        if ($id === null || $id === '') {
            $this->error('Pass --author=<user id> of the staff member loading the draft. Hub drafts are never loaded under the newsroom system account. Nothing was loaded.');

            return null;
        }
        $user = User::query()->find((int) $id);
        if ($user === null) {
            $this->error('No user with that id. Nothing was loaded.');
        }

        return $user;
    }

    /** @param  list<string>  $problems */
    private function report(array $problems, bool $approved, string $label): int
    {
        foreach ($problems as $problem) {
            $this->line('  - '.$problem);
        }
        if ($problems !== []) {
            $this->error($label.': '.count($problems).' problem(s). Nothing was written (dry run).');

            return self::FAILURE;
        }
        $this->info($label.' passes the checks'.($approved ? ' and is approved.' : ', but is not approved yet.').' Nothing was written (dry run).');

        return self::SUCCESS;
    }

    private function attempt(callable $load): int
    {
        try {
            $load();
        } catch (HubDraftException $e) {
            foreach ($e->problems as $problem) {
                $this->line('  - '.$problem);
            }
            $this->error('Nothing was loaded.');

            return self::FAILURE;
        } catch (AuthorizationException) {
            $this->error('That user may not do this. Nothing was loaded.');

            return self::FAILURE;
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $problem) {
                $this->line('  - '.$problem);
            }
            $this->error('The newsroom refused the draft. Nothing was loaded.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function path(string $path): string
    {
        return preg_match('#^([A-Za-z]:[\\\\/]|/)#', $path) === 1 ? $path : base_path($path);
    }
}
