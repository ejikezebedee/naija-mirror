<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Services\Seo\SchemaBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ArtworkQueueCommand extends Command
{
    protected $signature = 'seo:artwork-queue {--news-only : Only review the current news sitemap window}';
    protected $description = 'List indexable stories missing eligible article artwork as JSON lines, without writing to the database';

    public function handle(SchemaBuilder $schema): int
    {
        $published = DB::raw('COALESCE(first_published_at, publish_at)');
        $cutoff = now()->subDays((int) config('site.news_sitemap_days'));
        $priority = Article::query()->indexable()
            ->whereIn('kind', ['news', 'analysis', 'fact-check', 'live', 'explainer'])
            ->where('publish_at', '>=', $cutoff)->where($published, '>=', $cutoff)
            ->orderByDesc($published)->orderByDesc('id')
            ->limit(min(1000, (int) config('site.news_sitemap_limit')))->pluck('id')->flip();

        $stories = Article::query()->indexable()->with('leadMedia')
            ->when($this->option('news-only'), fn ($q) => $q->whereIn('id', $priority->keys()))
            ->orderByDesc($published)->orderByDesc('id');
        foreach ($stories->lazy(100) as $story) {
            if ($schema->images($story) !== []) {
                continue;
            }
            $this->output->writeln(json_encode([
                'id' => $story->id, 'revision' => $story->revision, 'url' => $story->url(),
                'title' => $story->title, 'news_window' => $priority->has($story->id),
                'reason' => match (true) {
                    $story->lead_media_id === null => 'needs_story_image',
                    ! $story->leadMedia?->isPublic() => 'media_unavailable',
                    default => 'check_jpeg_dimensions',
                },
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
