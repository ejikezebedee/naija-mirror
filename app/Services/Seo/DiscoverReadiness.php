<?php

namespace App\Services\Seo;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Google Discover readiness of recent stories, from the stories themselves (no outside data, no scores): of the stories
 * open to Google that were first published in the last DAYS days, how many carry an approved lead photo, how many of
 * those photos are at least MIN_WIDTH pixels wide (Discover's large-image requirement; the page already allows large
 * previews with max-image-preview:large), and how many have alt text. Stories missing one of these are listed, newest
 * first, so an editor can fix them. Discover has no guaranteed entry: these are its documented prerequisites only.
 * https://developers.google.com/search/docs/appearance/google-discover
 */
class DiscoverReadiness
{
    public const DAYS = 30;

    public const MIN_WIDTH = 1200;

    /** Stories read at most (a month of a busy newsroom); the list shows at most LIST of the ones needing work. */
    public const LIMIT = 3000;

    public const LIST = 25;

    /**
     * @return array{days: int, min_width: int, stories: int, with_photo: int, large_photo: int, photo_with_alt: int, truncated: bool,
     *               needs_work: list<array{article: Article, problems: list<string>}>, needs_work_total: int}
     */
    public function summary(): array
    {
        $published = DB::raw('COALESCE(first_published_at, publish_at)');
        // Only the columns the panel needs (never the story text).
        $stories = Article::query()->indexable()->select(['id', 'title', 'slug', 'lead_media_id', 'publish_at', 'first_published_at'])->with('leadMedia')
            ->where($published, '>=', now()->subDays(self::DAYS))
            ->orderByDesc($published)->orderByDesc('id')
            ->limit(self::LIMIT + 1)->get();
        $truncated = $stories->count() > self::LIMIT;
        $stories = $stories->take(self::LIMIT);

        $withPhoto = $largePhoto = $photoWithAlt = 0;
        $needsWork = [];
        foreach ($stories as $article) {
            $problems = [];
            $lead = $article->leadMedia;
            if (! $lead || ! $lead->isPublic()) {
                $problems[] = 'No approved lead photo.';
            } else {
                $withPhoto++;
                if ($lead->width >= self::MIN_WIDTH) {
                    $largePhoto++;
                } else {
                    $problems[] = 'Lead photo is '.$lead->width.' px wide (Discover asks for at least '.self::MIN_WIDTH.' px).';
                }
                if (filled($lead->alt)) {
                    $photoWithAlt++;
                } else {
                    $problems[] = 'Lead photo has no alt text.';
                }
            }
            if ($problems !== []) {
                $needsWork[] = ['article' => $article, 'problems' => $problems];
            }
        }

        return [
            'days' => self::DAYS,
            'min_width' => self::MIN_WIDTH,
            'stories' => $stories->count(),
            'with_photo' => $withPhoto,
            'large_photo' => $largePhoto,
            'photo_with_alt' => $photoWithAlt,
            'truncated' => $truncated,
            'needs_work' => array_slice($needsWork, 0, self::LIST),
            'needs_work_total' => count($needsWork),
        ];
    }
}
