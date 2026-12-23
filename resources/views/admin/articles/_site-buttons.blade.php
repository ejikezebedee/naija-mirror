{{--
    "Remove from site" (asks first) for a story on the site, "Bring back" for one that was removed. The buttons belong to
    the forms of admin/articles/_site-forms.blade.php through their form attribute, because the list stands inside the
    form for bulk actions. Expects $article.
--}}
@if(auth()->user()->canAccessFor('articles.edit-any', (int) $article->category_id))
    @if($article->status->isPublicState())
        <details class="remove-story"><summary>Remove from site</summary>
            <span>Readers will no longer see this story. You can bring it back later.</span>
            <button form="remove-{{ $article->id }}" class="danger" aria-label="Yes, remove it: {{ $article->title }}">Yes, remove it</button>
        </details>
    @elseif($article->status === \App\Enums\ArticleStatus::Archived && $article->first_published_at)
        <button form="bring-back-{{ $article->id }}" aria-label="Bring back: {{ $article->title }}">Bring back</button>
    @endif
@endif
