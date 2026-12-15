<?php

namespace App\Services\Search;

use App\Models\Article;
use App\Services\Content\ContentRenderer;
use App\Services\Newsroom\TextChecks;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The article search index on the self-hosted Meilisearch service (plain HTTP API; no data leaves the server's
 * private network). It only ranks: callers load and filter the matching stories from the database, so the index
 * never decides what a reader may see. Stories in a public state (published or scheduled) are indexed with their
 * text, section, topics and author; anything else is removed.
 */
class SearchIndex
{
    private const SEARCHABLE = ['title', 'excerpt', 'section', 'topics', 'author', 'body'];

    public function __construct(private readonly ContentRenderer $renderer) {}

    /** Readers' searches use Meilisearch. */
    public function enabled(): bool
    {
        return config('search.driver') === 'meilisearch' && $this->configured();
    }

    /** A search service is set up: the index is kept up to date (it can be filled before readers are switched over). */
    public function configured(): bool
    {
        return filled(config('search.meilisearch.key'));
    }

    /**
     * Ranked article ids for a query, best first; null when the service cannot answer (the caller then uses
     * database search).
     *
     * @return list<int>|null
     */
    public function search(string $query): ?array
    {
        // After a failure, readers' searches skip the service for a minute instead of each waiting for a timeout.
        if (Cache::has('search:meilisearch-down')) {
            return null;
        }
        try {
            $response = $this->client()->post($this->path('/search'), [
                'q' => $query,
                'limit' => (int) config('search.meilisearch.max_hits'),
                'attributesToRetrieve' => ['id'],
            ]);
            if (! $response->successful()) {
                Log::warning('search.meilisearch_error', ['status' => $response->status()]);
                Cache::put('search:meilisearch-down', true, 60);

                return null;
            }

            return array_values(array_map(fn ($hit) => (int) ($hit['id'] ?? 0), (array) $response->json('hits', [])));
        } catch (Throwable $e) {
            Log::warning('search.meilisearch_unreachable', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            Cache::put('search:meilisearch-down', true, 60);

            return null;
        }
    }

    /** Index or remove one story according to its current state. */
    public function sync(Article $article): void
    {
        if ($article->status->isPublicState()) {
            $this->task($this->client()->post($this->path('/documents', $this->index()).'?primaryKey=id', [$this->document($article)]));
        } else {
            $this->remove($article->id);
        }
    }

    public function remove(int $id): void
    {
        $response = $this->client()->delete($this->path('/documents/'.$id));
        if ($response->status() !== 404) {
            $this->task($response);
        }
    }

    /**
     * Rebuild the whole index without a gap: fill a new index, then swap it in.
     *
     * @return int stories indexed
     */
    public function rebuild(): int
    {
        // Stories changed while the new index is filled are synced again after the swap (their syncs went to the old one).
        $started = now()->subSeconds(5);
        $live = $this->index();
        $fresh = $live.'_rebuild';
        $this->client()->delete('/indexes/'.$fresh);
        $this->wait($this->task($this->client()->post('/indexes', ['uid' => $fresh, 'primaryKey' => 'id'])));
        $this->wait($this->task($this->client()->patch('/indexes/'.$fresh.'/settings', $this->settings())));

        $count = 0;
        Article::query()->whereIn('status', ['published', 'scheduled'])->with(['category', 'tags', 'author'])
            ->chunkById(250, function ($articles) use ($fresh, &$count) {
                $documents = $articles->map(fn (Article $a) => $this->document($a))->values()->all();
                $this->wait($this->task($this->client()->post('/indexes/'.$fresh.'/documents?primaryKey=id', $documents)));
                $count += count($documents);
            });

        // The live index must exist to be swapped.
        $exists = $this->client()->get('/indexes/'.$live);
        if ($exists->status() === 404) {
            $this->wait($this->task($this->client()->post('/indexes', ['uid' => $live, 'primaryKey' => 'id'])));
        }
        $this->wait($this->task($this->client()->post('/swap-indexes', [['indexes' => [$live, $fresh]]])));
        $this->task($this->client()->delete('/indexes/'.$fresh));
        Article::query()->where('updated_at', '>=', $started)->each(fn (Article $a) => $this->sync($a));

        return $count;
    }

    /** @return array<string, mixed> */
    public function document(Article $article): array
    {
        $article->loadMissing(['category', 'tags', 'author']);

        return [
            'id' => $article->id,
            'title' => (string) $article->title,
            'excerpt' => (string) $article->excerpt,
            'section' => (string) $article->category->name,
            'topics' => $article->tags->pluck('name')->values()->all(),
            'author' => $article->isSponsored() ? (string) $article->sponsor : (string) $article->author->name,
            'body' => mb_substr($article->body_format === 'markdown' ? $this->renderer->plainText(TextChecks::withoutAiNote((string) $article->body)) : TextChecks::withoutAiNote((string) $article->body), 0, 20000),
        ];
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return [
            // Matches in the title count most, then the summary, section, topics, author and body.
            'searchableAttributes' => self::SEARCHABLE,
            // Only ids leave the index; titles and text are always read from the database.
            'displayedAttributes' => ['id'],
            'filterableAttributes' => [],
            'sortableAttributes' => [],
        ];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('search.meilisearch.host'))
            ->withToken((string) config('search.meilisearch.key'))
            ->acceptJson()->asJson()
            ->timeout((float) config('search.meilisearch.timeout'))->connectTimeout(1);
    }

    private function index(): string
    {
        return (string) config('search.meilisearch.index');
    }

    private function path(string $suffix, ?string $index = null): string
    {
        return '/indexes/'.($index ?? $this->index()).$suffix;
    }

    /** The task id Meilisearch queued; throws on a refused request. */
    private function task(\Illuminate\Http\Client\Response $response): int
    {
        if (! $response->successful()) {
            throw new RuntimeException('Meilisearch refused the request (HTTP '.$response->status().'): '.mb_substr((string) $response->body(), 0, 300));
        }

        return (int) $response->json('taskUid', 0);
    }

    /** Wait for a queued Meilisearch task to finish (used by the rebuild, never by readers). */
    private function wait(int $taskUid, int $seconds = 120): void
    {
        $deadline = microtime(true) + $seconds;
        do {
            $status = (string) $this->client()->timeout(10)->get('/tasks/'.$taskUid)->json('status');
            if ($status === 'succeeded') {
                return;
            }
            if (in_array($status, ['failed', 'canceled'], true)) {
                throw new RuntimeException('Meilisearch task '.$taskUid.' '.$status);
            }
            usleep(200_000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Meilisearch task '.$taskUid.' did not finish in time');
    }
}
