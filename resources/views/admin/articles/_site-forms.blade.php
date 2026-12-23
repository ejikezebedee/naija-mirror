{{-- The forms behind the buttons of _site-buttons.blade.php. Expects $article; stands outside every other form. --}}
@if(auth()->user()->canAccessFor('articles.edit-any', (int) $article->category_id))
    @if($article->status->isPublicState())
        <form id="remove-{{ $article->id }}" method="post" action="{{ route('admin.articles.remove', $article) }}" hidden>@csrf</form>
    @elseif($article->status === \App\Enums\ArticleStatus::Archived && $article->first_published_at)
        <form id="bring-back-{{ $article->id }}" method="post" action="{{ route('admin.articles.bring-back', $article) }}" hidden>@csrf</form>
    @endif
@endif
