@extends('layouts.admin')
@section('title', 'SEO audit')
@section('content')
<div class="admin-heading"><div><div class="kicker">Search / Audit</div><h1>SEO audit</h1><p>Checked {{ number_format($scanned) }} most recent public articles against Google Search Essentials and Article structured-data guidance. These are quality signals; they do not guarantee rankings. {{ \App\Services\Seo\ArticleSeoInspector::HOUSE_GUIDELINES_NOTE }}</p></div></div>
<div class="panel">
    <h2>Site configuration</h2>
    <ul class="checks">
        @foreach($site as $check)<li class="check-{{ $check['level'] }}"><strong>{{ \App\Services\Seo\ArticleSeoInspector::label($check['level']) }}</strong> · {{ $check['message'] }}</li>@endforeach
    </ul>
</div>
<div class="panel">
    <h2>Sitemaps</h2>
    @if($shards)
        <ul class="plain-list">@foreach($shards as $shard)<li><a href="{{ route('sitemap.shard', $shard['name']) }}">{{ $shard['name'] }}.xml</a> @if($shard['lastmod'])<span class="muted">last modified {{ $shard['lastmod'] }}</span>@endif</li>@endforeach</ul>
    @else
        <p class="muted">No sitemap entries are published while indexing is disabled.</p>
    @endif
    <p><a href="{{ route('sitemap') }}">sitemap.xml (index)</a> · <a href="{{ route('sitemap.news') }}">news-sitemap.xml</a> · <a href="{{ route('robots') }}">robots.txt</a></p>
</div>
<div class="panel table-scroll">
    <h2>Article findings ({{ $articles->count() }})</h2>
    <table>
        <thead><tr><th scope="col">Article</th><th scope="col">Findings</th></tr></thead>
        <tbody>
        @forelse($articles as $row)
            <tr>
                <td><a href="{{ route('admin.edit', $row['article']) }}">{{ $row['article']->title }}</a><br><small>{{ $row['article']->publish_at?->format('Y-m-d') }}</small></td>
                <td><ul class="checks">@foreach($row['issues'] as [$level, $message])<li class="check-{{ $level }}"><strong>{{ \App\Services\Seo\ArticleSeoInspector::label($level) }}</strong> · {{ $message }}</li>@endforeach</ul></td>
            </tr>
        @empty
            <tr><td colspan="2">No findings.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
