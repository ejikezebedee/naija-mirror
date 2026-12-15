{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/">
<channel>
<title>{{ $channel['title'] ?? config('app.name') }}</title>
<link>{{ $channel['link'] ?? route('home') }}</link>
<description>{{ $channel['description'] ?? config('site.feed_description') }}</description>
<language>{{ config('site.language') }}</language>
<atom:link href="{{ $self ?? route('feed') }}" rel="self" type="application/rss+xml"/>
@if($articles->isNotEmpty())<lastBuildDate>{{ $articles->max(fn ($a) => $a->content_updated_at ?? $a->publish_at)->toRssString() }}</lastBuildDate>@endif
@foreach($articles as $article)
<item>
<title>{{ $article->title }}</title>
<link>{{ $article->url() }}</link>
<guid isPermaLink="true">{{ $article->url() }}</guid>
<description>{{ $article->excerpt }}</description>
<category>{{ $article->category->name }}</category>
<dc:creator>{{ $article->isSponsored() ? $article->sponsor : $article->author->name }}</dc:creator>
<pubDate>{{ ($article->first_published_at ?? $article->publish_at)->toRssString() }}</pubDate>
</item>
@endforeach
</channel>
</rss>
