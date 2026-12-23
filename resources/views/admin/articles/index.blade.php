@extends('layouts.admin')
@section('title', 'Articles')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Editorial / Library</div><h1>Articles</h1></div>
    @can('articles.create')<a class="primary" href="{{ route('admin.create') }}">+ New article</a> <a class="primary" href="{{ route('admin.create', ['kind' => 'podcast']) }}">+ New podcast episode</a>@endcan
</div>
<form class="filter panel" method="get" action="{{ route('admin.articles') }}">
    <label>Search titles<input type="search" name="q" maxlength="120" value="{{ $filters['q'] ?? '' }}"></label>
    <label>Status<select name="status"><option value="">All statuses</option>@foreach(\App\Enums\ArticleStatus::cases() as $s)<option value="{{ $s->value }}" @selected(($filters['status'] ?? '') === $s->value)>{{ $s->label() }}</option>@endforeach</select></label>
    <label>Type<select name="kind"><option value="">All types</option>@foreach(\App\Enums\ArticleKind::cases() as $k)<option value="{{ $k->value }}" @selected(($filters['kind'] ?? '') === $k->value)>{{ $k->label() }}</option>@endforeach</select></label>
    <label>Section<select name="category"><option value="">All sections</option>@foreach($categories as $c)<option value="{{ $c->id }}" @selected((string) ($filters['category'] ?? '') === (string) $c->id)>{{ $c->name }}</option>@endforeach</select></label>
    @can('articles.library')<label class="check"><input type="checkbox" name="mine" value="1" @checked($filters['mine'] ?? false)> Only mine</label>@endcan
    <button>Filter</button>
    <a href="{{ route('admin.articles', ['status' => 'archived']) }}">Removed stories</a>
</form>
<form method="post" action="{{ route('admin.articles.bulk') }}" id="bulk-form">
    @csrf
    <div class="panel table-scroll">
        <table>
            <caption class="sr">Articles</caption>
            <thead><tr>
                @if($canBulk)<th scope="col"><span class="sr">Select</span></th>@endif
                <th scope="col">Article</th><th scope="col">Type</th><th scope="col">Section</th><th scope="col">Author</th><th scope="col">Status</th><th scope="col">Publication (UTC)</th><th scope="col">Actions</th>
            </tr></thead>
            <tbody>
            @forelse($articles as $a)
                <tr>
                    @if($canBulk)<td><input type="checkbox" name="ids[]" value="{{ $a->id }}" aria-label="Select {{ $a->title }}"></td>@endif
                    <td>{{ $a->title }}</td>
                    <td>{{ $a->kind->label() }}</td>
                    <td>{{ $a->category->name }}</td>
                    <td>{{ $a->author->name }}</td>
                    <td>@include('admin.partials.status', ['article' => $a])</td>
                    <td>{{ $a->publish_at?->format('Y-m-d H:i') ?? '—' }}</td>
                    <td><a href="{{ route('admin.edit', $a) }}">Open</a> · <a href="{{ route('admin.preview', $a) }}">Preview</a>@if($a->isVisible()) · <a href="{{ $a->url() }}">Live ↗</a>@endif @include('admin.articles._site-buttons', ['article' => $a])</td>
                </tr>
            @empty
                <tr><td colspan="8">No matching articles.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($canBulk && $articles->count())
        <fieldset class="panel bulk">
            <legend>Bulk action on selected articles</legend>
            <label>Action<select name="action" required>
                <option value="review">Submit for review</option>
                <option value="draft">Return to draft</option>
                <option value="archive">Archive (removes from the public site)</option>
                <option value="category">Move to section…</option>
            </select></label>
            <label>Section (for “Move”)<select name="category_id"><option value="">—</option>@foreach($categories as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select></label>
            <button>Apply</button>
            <p class="muted">Each article goes through the normal workflow checks; any that fail are listed and left unchanged.</p>
        </fieldset>
    @endif
</form>
@foreach($articles as $a)@include('admin.articles._site-forms', ['article' => $a])@endforeach
{{ $articles->links() }}
@endsection
