@extends('layouts.admin')
@section('title', 'Revisions')
@section('content')
<div class="admin-heading">
    <div><div class="kicker">Editorial / Revisions</div><h1>Revision history</h1><p>{{ $article->title }} · current revision {{ $article->revision }} · <a href="{{ route('admin.edit', $article) }}">Back to editor</a></p></div>
</div>
<p class="muted">Restoring copies the headline, standfirst, body, sources, type, section, SEO fields and lead image from a snapshot into a <strong>new</strong> revision. Status and the original publication time are never changed by a restore.</p>
@foreach($revisions as $r)
    <details class="panel">
        <summary>
            Revision {{ $r->revision ?? '—' }} · {{ $r->created_at->format('Y-m-d H:i') }} UTC · {{ $r->user?->name ?? 'System' }} · {{ str_replace('_', ' ', $r->event ?? 'saved') }}
            @if(!empty($changes[$r->id]))<span class="muted"> · changed: {{ implode(', ', $changes[$r->id]) }}</span>@endif
        </summary>
        <dl class="snapshot">
            @foreach(['title', 'excerpt', 'status', 'kind', 'category_id', 'publish_at', 'seo_title', 'seo_description', 'lead_media_id'] as $field)
                <dt>{{ $field }}</dt><dd>{{ $r->snapshot[$field] ?? '—' }}</dd>
            @endforeach
            <dt>body</dt><dd><pre class="revision">{{ $r->snapshot['body'] ?? '' }}</pre></dd>
        </dl>
        @if($r->revision && $r->revision !== $article->revision)
            @can('update', $article)
                <form method="post" action="{{ route('admin.revisions.restore', [$article, $r]) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $article->revision }}">
                    <button>Restore this content as a new revision</button>
                </form>
            @endcan
        @endif
    </details>
@endforeach
{{ $revisions->links() }}
@endsection
