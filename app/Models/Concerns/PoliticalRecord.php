<?php

namespace App\Models\Concerns;

use App\Models\Article;
use App\Models\DataSource;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

/**
 * Behaviour shared by every political entity (country, party, person, bill, election):
 * provenance records, linked coverage and unique slug generation.
 */
trait PoliticalRecord
{
    public function sources(): MorphMany
    {
        return $this->morphMany(DataSource::class, 'sourceable')->orderByDesc('retrieved_on')->orderBy('id');
    }

    /** @return MorphToMany<Article, $this> */
    public function articles(): MorphToMany
    {
        return $this->morphToMany(Article::class, 'politicable', 'article_politics');
    }

    /** Published articles linked to this record (the Article::visible() scope hides drafts and embargoes). */
    public function coverage(int $limit = 10): Collection
    {
        return $this->articles()->visible()->orderByDesc('articles.publish_at')->limit($limit)->get();
    }

    /** A slug derived from $base that no other row of the same model uses. */
    public static function uniqueSlug(string $base, ?int $ignoreId = null): string
    {
        // 100 characters leaves room for a numeric suffix inside the narrowest slug column (140).
        $root = Str::slug(Str::limit($base, 100, '')) ?: 'record';
        $slug = $root;

        for ($suffix = 2; static::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists(); $suffix++) {
            $slug = $root.'-'.$suffix;
        }

        return $slug;
    }
}
