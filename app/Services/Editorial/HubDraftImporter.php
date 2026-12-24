<?php

namespace App\Services\Editorial;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Http\Controllers\Admin\Politics\Entities;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\PublicProject;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\EditorTrail;
use App\Support\Hubs;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Loads reviewed hub drafts (docs/newsroom/hub-drafts, owner instruction of 2026-12-13: fill the hubs with explainers
 * backed by primary documents, no placeholders) into the newsroom, for an editor to finish and publish by the normal
 * path. It NEVER publishes:
 *
 *  - an explainer becomes a DRAFT article through ArticleWorkflow::create (the single write path), with its sources as
 *    source records; publishing still needs the usual review and approval in the newsroom screens;
 *  - a tracker record becomes an UNPUBLISHED, unverified PublicProject; it is public only after a named verifier who
 *    did not load it verifies it (EditorTrail), exactly as for a record typed into the newsroom form.
 *
 * Only a draft whose front matter (or tracker entry) says review_status "approved", with the reviewer's name in
 * approved_by and a real review date in approved_on, is loaded. A draft is checked before anything is written; any
 * problem stops the load. It is loaded under a named, active staff member, never the automated newsroom's system
 * account: these are staff-reviewed explainers, and a system-account story would count as an automated story (marked
 * ai_generated, and open to the newsroom API's controls over its own stories).
 *
 * Each draft is loaded once. The guard is the draft's own identity, not the title (which an editor may change after
 * loading) and not where the file sits (production images do not contain docs/, so a draft is copied in to load it):
 * the draft_id in its front matter (or the tracker record's id) and a SHA-256 hash of its content, written to the audit
 * log as event hub_draft.loaded. It is checked inside the load's transaction, under a lock on the draft key so that
 * two runs at once cannot both pass it.
 *
 * Draft file format: a markdown file that starts with a JSON object between two lines of three dashes, then the body
 * (the newsroom's markdown, without tables, which the renderer does not support). See docs/newsroom/hub-drafts/README.md.
 */
class HubDraftImporter
{
    public const TRACKER_FILE = 'docs/newsroom/hub-drafts/tracker-candidates.json';

    /** Story kinds a hub explainer draft may have (no opinion, sponsored, live, podcast or fact-check verdicts). */
    public const KINDS = [ArticleKind::Explainer->value, ArticleKind::Analysis->value, ArticleKind::News->value];

    public const REVIEW_STATES = ['pending', 'approved', 'rejected'];

    /** Audit event that records a load; its subject is the draft key, its context the content hash. */
    public const LOADED_EVENT = 'hub_draft.loaded';

    /** A draft's stable identity (front matter draft_id). */
    public const DRAFT_ID = '/\A[a-z0-9][a-z0-9-]{2,99}\z/';

    /** The newsroom form's limit for a story body (Admin\ArticleController). */
    public const BODY_MAX = 100000;

    /** Reader-facing text must not describe the copy as machine-written (owner decision of 2026-12-13). */
    private const FORBIDDEN_WORDING = '/\b(written|generated|produced|drafted)\s+(by|with|using)\s+(an?\s+)?(ai|artificial intelligence|a language model|chatgpt|claude)\b|\bai[- ]generated\b/i';

    public function __construct(
        private readonly ArticleWorkflow $workflow,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Parse and check an explainer draft without writing anything.
     *
     * @return array{meta: array<string, mixed>, body: string, problems: list<string>, approved: bool}
     */
    public function readArticle(string $path): array
    {
        $problems = [];
        if (! is_file($path)) {
            return ['meta' => [], 'body' => '', 'problems' => ['File not found: '.$path], 'approved' => false];
        }
        $text = str_replace("\r\n", "\n", (string) file_get_contents($path));
        if (preg_match('/\A---\n(.*?)\n---\n(.*)\z/s', $text, $m) !== 1) {
            return ['meta' => [], 'body' => '', 'problems' => ['The file must start with a JSON front matter block between two "---" lines.'], 'approved' => false];
        }
        $meta = json_decode($m[1], true);
        if (! is_array($meta)) {
            return ['meta' => [], 'body' => '', 'problems' => ['The front matter is not a valid JSON object: '.json_last_error_msg()], 'approved' => false];
        }
        $body = trim($m[2]);

        if (! is_string($meta['draft_id'] ?? null) || preg_match(self::DRAFT_ID, $meta['draft_id']) !== 1) {
            $problems[] = 'draft_id is required: a stable id of lower-case letters, digits and hyphens (3 to 100 characters) that never changes.';
        }
        $hub = is_string($meta['hub'] ?? null) ? Hubs::get($meta['hub']) : null;
        if ($hub === null) {
            $problems[] = 'Unknown hub "'.self::text($meta['hub'] ?? '').'" (see config/hubs.php).';
        }
        $section = is_string($meta['section'] ?? null) ? Category::query()->where('slug', $meta['section'])->first() : null;
        if ($section === null) {
            $problems[] = 'Unknown section "'.self::text($meta['section'] ?? '').'".';
        }
        $topics = $meta['topics'] ?? [];
        if (! is_array($topics) || array_filter($topics, fn ($t) => ! is_string($t)) !== []) {
            $problems[] = 'topics must be a list of topic slugs.';
            $topics = [];
        }
        $known = Tag::query()->whereIn('slug', $topics === [] ? [''] : $topics)->pluck('slug')->all();
        foreach (array_diff($topics, $known) as $missing) {
            $problems[] = 'Unknown topic "'.$missing.'".';
        }
        $kind = $meta['kind'] ?? null;
        if (! in_array($kind, self::KINDS, true)) {
            $problems[] = 'kind must be one of: '.implode(', ', self::KINDS).'.';
        }
        foreach (['title' => 200, 'deck' => 500] as $field => $max) {
            $value = $meta[$field] ?? null;
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
                $problems[] = $field.' is required, at most '.$max.' characters.';
            }
        }
        if (! in_array($meta['review_status'] ?? null, self::REVIEW_STATES, true)) {
            $problems[] = 'review_status must be one of: '.implode(', ', self::REVIEW_STATES).'.';
        }
        $problems = array_merge($problems, $this->bodyProblems($body, $meta), $this->sourceProblems($meta['sources'] ?? null));

        if ($hub !== null && $section !== null && is_string($kind) && ! $this->matchesHub($hub, $section->slug, $topics, $kind)) {
            $problems[] = 'With this section, kind and topics the story would not appear on the hub "'.$meta['hub'].'" (see its rules in config/hubs.php).';
        }

        return ['meta' => $meta, 'body' => $body, 'problems' => $problems, 'approved' => self::isApproved($meta)];
    }

    /**
     * Load an approved explainer draft as a DRAFT article under a staff member's byline. Throws HubDraftException (and
     * writes nothing) on any problem.
     */
    public function importArticle(string $path, User $actor): Article
    {
        $this->assertStaff($actor, 'articles.create', 'create stories');
        $draft = $this->readArticle($path);
        $problems = $draft['problems'];
        if ($problems === [] && ! $draft['approved']) {
            $problems[] = 'Not approved: an editor must set review_status to "approved" and fill approved_by and approved_on (a date, not in the future) after checking every fact against its source.';
        }
        if ($problems !== []) {
            throw new HubDraftException($problems);
        }
        $meta = $draft['meta'];
        $key = 'article '.$meta['draft_id'];
        $hash = self::contentHash($meta, $draft['body']);

        $category = Category::query()->where('slug', $meta['section'])->firstOrFail();
        $tagIds = Tag::query()->whereIn('slug', $meta['topics'] ?: [''])->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $this->locked($key, fn () => DB::transaction(function () use ($actor, $meta, $draft, $category, $tagIds, $path, $key, $hash) {
            $this->refuseIfLoaded($key, $hash);
            $article = $this->workflow->create($actor, [
                'category_id' => $category->id,
                'title' => $meta['title'],
                'excerpt' => $meta['deck'],
                'body' => $draft['body'],
                'body_format' => 'markdown',
                'kind' => $meta['kind'],
                'status' => ArticleStatus::Draft->value,
                'tag_ids' => $tagIds,
            ]);
            if ($article->status !== ArticleStatus::Draft || $article->publish_at !== null) {
                throw new \LogicException('A hub draft must be created as an unpublished draft.');
            }

            foreach (array_values($meta['sources']) as $i => $source) {
                $record = $article->sourceRecords()->create([
                    'title' => $source['title'],
                    'url' => $source['url'],
                    'publisher' => $source['publisher'] ?? null,
                    'source_type' => $source['type'],
                    'accessed_on' => $source['accessed_on'],
                    'published_on' => $source['published_on'] ?? null,
                    'position' => $i + 1,
                ]);
                $this->audit->record('article.source_added', $article, ['source' => $record->id], $actor);
            }
            $fresh = $article->fresh() ?? $article;
            $this->workflow->snapshot($actor, $fresh, 'source_added');
            $context = [
                'draft_id' => $meta['draft_id'], 'file' => self::relative($path), 'hub' => $meta['hub'], 'approved_by' => self::text($meta['approved_by'] ?? ''),
                'approved_on' => self::text($meta['approved_on'] ?? ''),
            ] + self::operator();
            $this->audit->record('article.hub_draft_imported', $fresh, $context, $actor);
            $this->audit->record(self::LOADED_EVENT, $key, ['sha256' => $hash, 'article' => $fresh->id] + $context, $actor);

            return $fresh;
        }));
    }

    /**
     * Read and check one record of the tracker file without writing anything.
     *
     * @return array{entry: array<string, mixed>, problems: list<string>, approved: bool}
     */
    public function readTracker(string $file, string $id): array
    {
        if (! is_file($file)) {
            return ['entry' => [], 'problems' => ['File not found: '.$file], 'approved' => false];
        }
        $data = json_decode((string) file_get_contents($file), true);
        $records = is_array($data) && is_array($data['records'] ?? null) ? $data['records'] : null;
        if ($records === null) {
            return ['entry' => [], 'problems' => ['The tracker file must be a JSON object with a "records" list.'], 'approved' => false];
        }
        $entry = collect($records)->first(fn ($r) => is_array($r) && ($r['id'] ?? null) === $id);
        if ($entry === null) {
            $notReady = collect($data['not_ready'] ?? [])->first(fn ($r) => is_array($r) && ($r['id'] ?? null) === $id);

            return ['entry' => [], 'problems' => [$notReady ? 'Record "'.$id.'" is listed as not ready: '.self::text($notReady['why_not_ready'] ?? '') : 'No record with id "'.$id.'".'], 'approved' => false];
        }

        $problems = [];
        if (($entry['type'] ?? null) !== 'project') {
            $problems[] = 'Only "project" records (public project tracker) can be loaded.';
        }
        if (! in_array($entry['review_status'] ?? null, self::REVIEW_STATES, true)) {
            $problems[] = 'review_status must be one of: '.implode(', ', self::REVIEW_STATES).'.';
        }
        $fields = is_array($entry['fields'] ?? null) ? $entry['fields'] : [];
        $fillable = (new PublicProject)->getFillable();
        foreach (array_diff(array_keys($fields), $fillable) as $unknown) {
            $problems[] = 'Unknown field "'.$unknown.'".';
        }
        $validator = Validator::make($fields, Entities::rules('projects', null));
        foreach ($validator->errors()->all() as $message) {
            $problems[] = $message;
        }
        // The tracker's own rules (audit brief item 12): a promise needs where it was made; an amount needs the document
        // that states it; and every record needs an official source.
        if (blank($fields['official_url'] ?? null)) {
            $problems[] = 'official_url (the official source) is required.';
        }
        $update = $entry['update'] ?? null;
        if ($update !== null) {
            $check = Validator::make(is_array($update) ? $update : [], [
                'happened_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'title' => ['required', 'string', 'max:250'],
                'note' => ['nullable', 'string', 'max:3000'],
                'source_url' => ['required', 'url:https,http', 'max:2048'],
            ]);
            foreach ($check->errors()->all() as $message) {
                $problems[] = 'update: '.$message;
            }
        }
        $sources = $entry['sources'] ?? [];
        if (! is_array($sources) || $sources === []) {
            $problems[] = 'At least one source is required.';
            $sources = [];
        }
        foreach (array_values($sources) as $i => $source) {
            $check = Validator::make(is_array($source) ? $source : [], [
                'source_name' => ['required', 'string', 'max:200'],
                'url' => ['required', 'url:https,http', 'max:2048'],
                'document_title' => ['nullable', 'string', 'max:300'],
                'retrieved_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'note' => ['nullable', 'string', 'max:2000'],
            ]);
            foreach ($check->errors()->all() as $message) {
                $problems[] = 'source '.($i + 1).': '.$message;
            }
        }

        return ['entry' => $entry, 'problems' => $problems, 'approved' => self::isApproved($entry)];
    }

    /**
     * Load an approved tracker record as an UNPUBLISHED, unverified draft (as the newsroom form does), with its sources
     * and dated update. The loader is recorded as an editor, so they cannot also verify it.
     */
    public function importTracker(string $file, string $id, User $actor): PublicProject
    {
        $this->assertStaff($actor, 'politics.manage', 'manage the tracker');
        Gate::forUser($actor)->authorize('politics.manage');
        $read = $this->readTracker($file, $id);
        $problems = $read['problems'];
        if ($problems === [] && ! $read['approved']) {
            $problems[] = 'Not approved: an editor must set review_status to "approved" and fill approved_by and approved_on (a date, not in the future) after checking every field against the documents.';
        }
        if ($problems !== []) {
            throw new HubDraftException($problems);
        }
        $entry = $read['entry'];
        $key = 'tracker '.$id;
        $hash = hash('sha256', (string) json_encode([$entry['fields'], $entry['sources'] ?? [], $entry['update'] ?? null]));

        return $this->locked($key, fn () => DB::transaction(function () use ($entry, $actor, $id, $key, $hash, $file) {
            $this->refuseIfLoaded($key, $hash);
            $project = new PublicProject;
            $project->fill($entry['fields']);
            $project->slug = PublicProject::uniqueSlug($entry['fields']['title']);
            $project->status = 'draft';
            $project->setAttribute('created_by', $actor->id);
            $project->save();
            EditorTrail::add($project, (int) $actor->id);

            $context = [
                'from' => 'hub-draft '.$id, 'file' => self::relative($file), 'approved_by' => self::text($entry['approved_by'] ?? ''),
                'approved_on' => self::text($entry['approved_on'] ?? ''),
            ] + self::operator();
            $this->audit->record('politics.public project.created', $project, ['title' => $project->title] + $context, $actor);

            foreach ($entry['sources'] as $source) {
                $row = $project->sources()->make(array_intersect_key($source, array_flip(['source_name', 'url', 'document_title', 'retrieved_on', 'note'])));
                $row->setAttribute('created_by', $actor->id);
                $row->save();
                $this->audit->record('politics.public project.source_added', $project, ['source' => $source['source_name']] + $context, $actor);
            }
            if (is_array($entry['update'] ?? null)) {
                $project->updates()->create(array_intersect_key($entry['update'], array_flip(['happened_on', 'title', 'note', 'source_url'])) + ['created_by' => $actor->id]);
                $this->audit->record('politics.public project.update_added', $project, ['verification_cleared' => false] + $context, $actor);
            }

            $project->refresh();
            if ($project->isLive() || $project->verified_at !== null || $project->status !== 'draft') {
                throw new \LogicException('A tracker draft must be loaded unpublished and unverified.');
            }
            $this->audit->record(self::LOADED_EVENT, $key, ['sha256' => $hash, 'project' => $project->id] + $context, $actor);

            return $project;
        }));
    }

    /** True when an editor has signed the draft off: review_status "approved", a reviewer name and a review date. */
    public static function isApproved(array $meta): bool
    {
        return ($meta['review_status'] ?? null) === 'approved'
            && is_string($meta['approved_by'] ?? null) && trim($meta['approved_by']) !== ''
            && self::isPastDate($meta['approved_on'] ?? null);
    }

    /** A real calendar date written Y-m-d, today or earlier. */
    private static function isPastDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value && $value <= now()->toDateString();
    }

    /**
     * Hub drafts are loaded under a named, active staff member who holds the ability; never the automated newsroom's
     * system account, whose stories count as automated stories.
     */
    private function assertStaff(User $actor, string $ability, string $doing): void
    {
        if ($actor->is_system || $actor->role === Role::AiDesk) {
            throw new HubDraftException(['The newsroom system account cannot load hub drafts. They are reviewed by staff: load them under the reviewing staff member (--author=<user id>).']);
        }
        if (! $actor->is_active || ! $actor->role->isNewsroom() || ! $actor->canAccess($ability)) {
            throw new HubDraftException(['User #'.$actor->id.' may not '.$doing.': an active staff member with that permission must load the draft.']);
        }
    }

    /**
     * Run a load while holding a lock on its draft key, released only after the transaction has committed or rolled
     * back, so a second run of the same draft waits for the first and then sees its audit record.
     *
     * @template T
     *
     * @param  callable(): T  $load
     * @return T
     */
    private function locked(string $key, callable $load): mixed
    {
        try {
            $lock = Cache::lock('hub-draft:'.hash('sha256', $key), 120);
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new HubDraftException(['Another load of this draft is running; nothing was loaded. Try again in a minute.']);
        } catch (\Throwable $e) {
            // The lock store (Redis in production) is unreachable: refuse rather than load without the lock.
            throw new HubDraftException(['Could not take the load lock ('.class_basename($e).': '.mb_substr($e->getMessage(), 0, 200).'); nothing was loaded.']);
        }
        try {
            return $load();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // The load has already committed or rolled back; the lock expires by itself after 120 seconds.
            }
        }
    }

    /**
     * The hash of what a reader would get: title, deck, body and sources. It leaves out draft_id, the approval fields and
     * everything else in the front matter, so the same story under another draft_id is still recognised.
     */
    private static function contentHash(array $meta, string $body): string
    {
        return hash('sha256', (string) json_encode([
            trim(is_string($meta['title'] ?? null) ? $meta['title'] : ''), trim(is_string($meta['deck'] ?? null) ? $meta['deck'] : ''), trim(str_replace("\r\n", "\n", $body)),
            array_values(is_array($meta['sources'] ?? null) ? $meta['sources'] : []),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Refuse a second load of the same draft: same key (path or record id), or the same content under another key. */
    private function refuseIfLoaded(string $key, string $hash): void
    {
        $loaded = AuditLog::query()->where('event', self::LOADED_EVENT)
            ->where(fn ($q) => $q->where('subject', $key)->orWhere('context', 'like', '%"sha256":"'.$hash.'"%'))
            ->exists();
        if ($loaded) {
            throw new HubDraftException(['This draft was already loaded (see audit event '.self::LOADED_EVENT.' for "'.$key.'"); nothing was loaded. Edit the existing draft in the newsroom instead.']);
        }
    }

    /** @return array{via: string, os_user?: string} who ran the load, for the audit record */
    private static function operator(): array
    {
        $osUser = getenv('USER') ?: getenv('USERNAME');

        return ['via' => app()->runningInConsole() ? 'console' : 'application'] + (is_string($osUser) && $osUser !== '' ? ['os_user' => mb_substr($osUser, 0, 64)] : []);
    }

    /** @return list<string> */
    private function bodyProblems(string $body, array $meta): array
    {
        $problems = [];
        if (Article::countWords($body) < 150) {
            $problems[] = 'The body is too short to be a useful explainer (at least 150 words).';
        }
        if (mb_strlen($body) > self::BODY_MAX) {
            $problems[] = 'The body is longer than the newsroom allows ('.self::BODY_MAX.' characters).';
        }
        if (preg_match('/<!--|<\/?[a-z][a-z0-9-]*(\s[^<>]*)?\/?>/i', $body) === 1) {
            $problems[] = 'The body contains raw HTML; the site shows it as literal text. Use markdown only.';
        }
        if (preg_match('/\b(javascript|vbscript)\s*(:|&#0*58;?|&#x0*3a;?|&colon;)|\]\(\s*<?\s*data\s*:|^\s{0,3}\[[^\]]+\]:\s*<?\s*data\s*:|\]\([^)]*&#|^\s{0,3}\[[^\]]+\]:\s*<?[^\s>]*&#/im', $body) === 1) {
            $problems[] = 'The body contains an unsafe link (javascript:, vbscript: or data:). Links must be http or https.';
        }
        if (preg_match('/^\s*\|.*\|\s*$/m', $body) === 1) {
            $problems[] = 'The body contains a table; the site does not render markdown tables. Use a list instead.';
        }
        if (preg_match('/!\[[^\]]*\]\((?!media:)/', $body) === 1) {
            $problems[] = 'Images may only reference approved library media (media:123).';
        }
        $reader = $body.' '.($meta['title'] ?? '').' '.($meta['deck'] ?? '');
        if (preg_match(self::FORBIDDEN_WORDING, $reader) === 1) {
            $problems[] = 'Reader-facing text must not say the story was written by AI.';
        }
        if (preg_match('/\b(lorem ipsum|TODO|TBC|XXX|placeholder)\b/i', $reader) === 1) {
            $problems[] = 'The draft contains placeholder text.';
        }

        return $problems;
    }

    /** @return list<string> */
    private function sourceProblems(mixed $sources): array
    {
        if (! is_array($sources) || $sources === []) {
            return ['At least one source is required.'];
        }
        $problems = [];
        $types = array_diff(array_keys(ArticleSource::TYPES), ['movement_statement']);
        foreach (array_values($sources) as $i => $source) {
            $check = Validator::make(is_array($source) ? $source : [], [
                'title' => ['required', 'string', 'max:255'],
                'url' => ['required', 'url:https,http', 'max:2048'],
                'publisher' => ['nullable', 'string', 'max:160'],
                'type' => ['required', 'in:'.implode(',', $types)],
                'accessed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'published_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            ]);
            foreach ($check->errors()->all() as $message) {
                $problems[] = 'source '.($i + 1).': '.$message;
            }
        }

        return $problems;
    }

    /** The same rule test as App\Support\Hubs::forArticle, for a story that is not saved yet. */
    private function matchesHub(array $hub, string $section, array $topics, string $kind): bool
    {
        foreach ((array) ($hub['rules'] ?? []) as $rule) {
            if (! is_array($rule) || $rule === []) {
                continue;
            }
            if ((! isset($rule['sections']) || in_array($section, (array) $rule['sections'], true))
                && (! isset($rule['topics']) || array_intersect($topics, (array) $rule['topics']) !== [])
                && (! isset($rule['kinds']) || in_array($kind, (array) $rule['kinds'], true))) {
                return true;
            }
        }

        return false;
    }

    private static function relative(string $path): string
    {
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';
        $path = str_replace('\\', '/', (string) (realpath($path) ?: $path));

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : basename($path);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, 300) : '';
    }
}
