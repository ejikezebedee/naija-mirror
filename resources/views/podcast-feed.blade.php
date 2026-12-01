{!! '<'.'?xml version="1.0" encoding="UTF-8"?>' !!}
@php($podcastTitle = \App\Support\Podcast::title())
@php($ownerEmail = \App\Support\Podcast::ownerEmail())
@php($artwork = \App\Support\Podcast::artworkUrl())
<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">
<channel>
<title>{{ $podcastTitle }}</title>
<link>{{ route('podcast') }}</link>
<atom:link href="{{ route('podcast.feed') }}" rel="self" type="application/rss+xml"/>
<description>{{ \App\Support\Podcast::description() }}</description>
<language>{{ config('site.language') }}</language>
<copyright>© {{ now()->year }} {{ \App\Support\Podcast::ownerName() }}</copyright>
<itunes:author>{{ config('app.name') }}</itunes:author>
@if($ownerEmail)
<itunes:owner><itunes:name>{{ \App\Support\Podcast::ownerName() }}</itunes:name><itunes:email>{{ $ownerEmail }}</itunes:email></itunes:owner>
@endif
<itunes:image href="{{ $artwork }}"/>
<image><url>{{ $artwork }}</url><title>{{ $podcastTitle }}</title><link>{{ route('podcast') }}</link></image>
<itunes:category text="News"/>
<itunes:explicit>false</itunes:explicit>
<itunes:type>episodic</itunes:type>
<podcast:guid>{{ \App\Support\Podcast::feedGuid() }}</podcast:guid>
<podcast:medium>podcast</podcast:medium>
@if($episodes->isNotEmpty())
<lastBuildDate>{{ $episodes->max(fn ($e) => $e->content_updated_at ?? $e->publish_at)->toRssString() }}</lastBuildDate>
@endif
@foreach($episodes as $episode)
<item>
<title>{{ $episode->title }}</title>
<itunes:title>{{ $episode->title }}</itunes:title>
<link>{{ $episode->url() }}</link>
<guid isPermaLink="true">{{ $episode->url() }}</guid>
<pubDate>{{ ($episode->first_published_at ?? $episode->publish_at)->toRssString() }}</pubDate>
<description>{{ $episode->excerpt }}</description>
<content:encoded><![CDATA[{!! str_replace(']]>', ']]]]><![CDATA[>', '<p>'.e($episode->excerpt).'</p>'.$renderer->renderArticle($episode)) !!}]]></content:encoded>
<enclosure url="{{ $episode->audio->url() }}" length="{{ $episode->audio->size }}" type="{{ $episode->audio->mime }}"/>
<itunes:duration>{{ (int) $episode->audio->duration_seconds }}</itunes:duration>
@if($episode->season_number)
<itunes:season>{{ $episode->season_number }}</itunes:season>
@endif
@if($episode->episode_number)
<itunes:episode>{{ $episode->episode_number }}</itunes:episode>
@endif
<itunes:episodeType>full</itunes:episodeType>
<itunes:explicit>{{ $episode->explicit ? 'true' : 'false' }}</itunes:explicit>
@if($episode->leadMedia?->isPublic())
<itunes:image href="{{ $episode->leadMedia->url(1600) }}"/>
@endif
</item>
@endforeach
</channel>
</rss>
