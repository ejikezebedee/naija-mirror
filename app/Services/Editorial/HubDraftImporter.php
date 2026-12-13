<?php

namespace App\Services\Editorial;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Http\Controllers\Admin\Politics\Entities;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Models\Category;
use App\Models\PublicProject;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\EditorTrail;
use App\Support\Hubs;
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
 * approved_by, is loaded. A draft is checked before anything is written; any problem stops the load.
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

    /** Load an approved explainer draft as a DRAFT article. Throws HubDraftException (and writes nothing) on any problem. */
    public function importArticle(string $path, User $actor): Article
    {
        $draft = $this->readArticle($path);
        $problems = $draft['problems'];
        if ($problems === [] && ! $draft['approved']) {
            $problems[] = 'Not approved: an editor must set review_status to "approved" and fill approved_by and approved_on after checking every fact against its source.';
        }
        $meta = $draft['meta'];
        if ($problems === [] && Article::query()->where('title', $meta['title'])->exists()) {
            $problems[] = 'A story with this title already exists; nothing was loaded (run once per draft).';
        }
        if ($problems !== []) {
            throw new HubDraftException($problems);
        }

        $category = Category::query()->where('slug', $meta['section'])->firstOrFail();
        $tagIds = Tag::query()->whereIn('slug', $meta['topics'] ?: [''])->pluck('id')->map(fn ($id) => (int) $id)->all();

        return DB::transaction(function () use ($actor, $meta, $draft, $category, $tagIds, $path) {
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
            $this->audit->record('article.hub_draft_imported', $fresh, [
                'file' => self::relative($path), 'hub' => $meta['hub'], 'approved_by' => self::text($meta['approved_by'] ?? ''),
            ], $actor);

            return $fresh;
        });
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
        Gate::forUser($actor)->authorize('politics.manage');
        $read = $this->readTracker($file, $id);
        $problems = $read['problems'];
        if ($problems === [] && ! $read['approved']) {
            $problems[] = 'Not approved: an editor must set review_status to "approved" and fill approved_by and approved_on after checking every field against the documents.';
        }
        $entry = $read['entry'];
        if ($problems === [] && PublicProject::query()->where('title', $entry['fields']['title'])->exists()) {
            $problems[] = 'A tracker record with this title already exists; nothing was loaded (run once per record).';
        }
        if ($problems !== []) {
            throw new HubDraftException($problems);
        }

        $project = DB::transaction(function () use ($entry, $actor) {
            $project = new PublicProject;
            $project->fill($entry['fields']);
            $project->slug = PublicProject::uniqueSlug($entry['fields']['title']);
            $project->status = 'draft';
            $project->setAttribute('created_by', $actor->id);
            $project->save();
            EditorTrail::add($project, (int) $actor->id);

            foreach ($entry['sources'] as $source) {
                $row = $project->sources()->make(array_intersect_key($source, array_flip(['source_name', 'url', 'document_title', 'retrieved_on', 'note'])));
                $row->setAttribute('created_by', $actor->id);
                $row->save();
            }
            if (is_array($entry['update'] ?? null)) {
                $project->updates()->create(array_intersect_key($entry['update'], array_flip(['happened_on', 'title', 'note', 'source_url'])) + ['created_by' => $actor->id]);
            }

            return $project;
        });
        if ($project->isLive() || $project->verified_at !== null) {
            throw new \LogicException('A tracker draft must be loaded unpublished and unverified.');
        }
        $this->audit->record('politics.public project.created', $project, [
            'title' => $project->title, 'from' => 'hub-draft '.$id, 'approved_by' => self::text($entry['approved_by'] ?? ''),
        ], $actor);

        return $project;
    }

    /** True when an editor has signed the draft off: review_status "approved", a reviewer name and a review date. */
    public static function isApproved(array $meta): bool
    {
        return ($meta['review_status'] ?? null) === 'approved'
            && is_string($meta['approved_by'] ?? null) && trim($meta['approved_by']) !== ''
            && is_string($meta['approved_on'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $meta['approved_on']) === 1;
    }

    /** @return list<string> */
    private function bodyProblems(string $body, array $meta): array
    {
        $problems = [];
        if (Article::countWords($body) < 150) {
            $problems[] = 'The body is too short to be a useful explainer (at least 150 words).';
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
