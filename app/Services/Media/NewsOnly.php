<?php

namespace App\Services\Media;

use App\Enums\ArticleKind;
use App\Models\AdCreative;
use App\Models\AdPlacement;
use App\Models\Article;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopContent;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Content\ContentRenderer;
use App\Services\Newsroom\DrawnCovers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The mark "news only" of a photo. It spreads to every copy of the same file and to every graphic made with it, so a page
 * for readers only looks at the picture it has loaded and asks nothing more (Media::forSaleOnly). From then on adverts, the
 * shop and paid posts leave the picture out; what staff chose there stays as it is, and the media page names the places.
 * Only ever towards the stricter side: nothing here takes a mark away.
 */
class NewsOnly
{
    public function __construct(private readonly AuditLogger $audit, private readonly ContentCache $cache) {}

    public function mark(Media $photo, ?User $by): void
    {
        if (! Media::ready()) {
            return;
        }
        $changed = DB::transaction(function () use ($photo, $by): bool {
            $new = Media::query()->whereKey($this->family($photo))->where(fn (Builder $q) => $q->whereNull('news_only')->orWhere('news_only', false))->lockForUpdate()->pluck('id')->all();
            if ($new === []) {
                return false;
            }
            Media::query()->whereKey($new)->toBase()->update(['news_only' => true]);
            $this->audit->record('media.news_only', $photo, ['pictures' => implode(', ', $new), 'used_in' => implode('; ', $this->uses($photo)) ?: 'nowhere'], $by);

            return true;
        });
        $photo->setAttribute('news_only', true)->syncOriginalAttribute('news_only');
        if ($changed) {
            $this->cache->bump();
        }
    }

    /** @return list<int> this picture, every copy of its file, and the graphics made with one of them and their copies */
    private function family(Media $photo): array
    {
        $copies = fn (array $ids) => Media::query()->whereIn('sha256', Media::query()->whereKey($ids)->select('sha256'))->pluck('id')->merge($ids)->unique()->values()->all();
        $ids = $copies([$photo->id]);
        $graphics = Media::query()->whereIn('made_from_id', $ids)
            // A graphic from before it knew its photo has the photo's address as its source.
            ->when(filled($photo->source_url), fn (Builder $q) => $q->orWhere(fn (Builder $old) => $old->where('license', 'like', DrawnCovers::GRAPHIC.'%')->where('source_url', $photo->source_url)))
            ->pluck('id')->all();

        return $copies([...$ids, ...$graphics]);
    }

    /**
     * Where something is sold with this picture, a copy of it or a graphic made with it. For staff and the log, never on a
     * page for readers.
     *
     * @return list<string>
     */
    public function uses(Media $photo): array
    {
        $ids = $this->family($photo);
        $holds = fn (string $body) => array_intersect(ContentRenderer::referencedMediaIds($body), $ids) !== [];

        return [
            ...AdCreative::query()->with('campaign')->whereIn('media_id', $ids)->where('status', '!=', 'rejected')->get()
                ->map(fn (AdCreative $c) => 'the advert “'.$c->name.'” of the campaign “'.$c->campaign->name.'”'),
            ...AdPlacement::query()->whereIn('media_id', $ids)->where('enabled', true)->get()
                ->map(fn (AdPlacement $p) => 'the advertising place “'.(AdPlacement::KEYS[$p->getAttribute('key')] ?? $p->getAttribute('key')).'”'),
            ...Product::query()->whereIn('media_id', $ids)->orWhereNotNull('pictures')->get(['id', 'name', 'media_id', 'pictures'])
                ->filter(fn (Product $p) => array_intersect([$p->media_id, ...array_values($p->pictures ?? [])], $ids) !== [])
                ->map(fn (Product $p) => 'the product “'.$p->name.'”')->values(),
            ...ShopContent::query()->whereNull('ended_at')->get()
                ->filter(fn (ShopContent $c) => array_intersect(array_column($c->content['blocks'] ?? [], 'media'), $ids) !== [])
                ->map(fn (ShopContent $c) => 'the shop page “'.$c->spot.'”'.($c->published_at === null ? ' (draft)' : ''))->values(),
            ...(in_array((int) Setting::get('membership.photo_media_id'), $ids, true) ? ['the membership page'] : []),
            ...Article::query()->where('kind', ArticleKind::Sponsored->value)
                ->where(fn (Builder $q) => $q->whereIn('lead_media_id', $ids)->orWhere('body', 'like', '%media:%'))->get(['id', 'title', 'lead_media_id', 'body'])
                ->filter(fn (Article $a) => in_array((int) $a->lead_media_id, $ids, true) || $holds((string) $a->body))
                ->map(fn (Article $a) => 'the paid post “'.$a->title.'”')->values(),
        ];
    }
}
