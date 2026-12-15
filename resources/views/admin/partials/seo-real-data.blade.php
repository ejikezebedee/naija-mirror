{{-- Register item ENG-08: the SEO page from real data only. Search Console figures are the rows Google sent (none until the
     owner connects Google); editorial sections and automatic links are counted from the site's own stories. --}}
<div class="panel" id="search-performance">
    <h2>Search performance</h2>
    @if($searchPerformance === null)
        <p>No Search Console data has been received yet. Figures appear here once Google is connected (Integrations) and the first daily import has run; nothing is estimated in the meantime.</p>
    @else
        <p class="muted">Google Search, {{ $searchPerformance['from']->format('j M Y') }} to {{ $searchPerformance['to']->format('j M Y') }} (the days with data in the last {{ $searchPerformance['days'] }}), from Search Console. @if($searchPerformance['fetched'])Received {{ $searchPerformance['fetched']->format('j M Y, H:i') }} UTC. @endif Google reports with a delay of about two days.</p>
        <ul class="plain-list">
            <li><strong>{{ number_format($searchPerformance['clicks']) }}</strong> clicks</li>
            <li><strong>{{ number_format($searchPerformance['impressions']) }}</strong> impressions</li>
            <li><strong>{{ number_format($searchPerformance['ctr'] * 100, 1) }}%</strong> click rate</li>
            <li><strong>{{ number_format($searchPerformance['position'], 1) }}</strong> average position</li>
        </ul>
        <p><a href="{{ route('admin.analytics') }}">Queries, pages, devices and countries in Audience analytics</a></p>
    @endif
</div>
<div class="panel table-scroll" id="editorial-sections">
    <h2>Editorial sections</h2>
    <p class="muted">A section opens, and may be indexed, once it has {{ \App\Support\EditorialSections::OPEN_AT }} published stories. Until then it is not in the menu, on the front page or in the sitemap.</p>
    <table>
        <thead><tr><th scope="col">Section</th><th scope="col">Published stories</th><th scope="col">State</th></tr></thead>
        <tbody>
        @foreach($editorialSections as $editorialSection)
            <tr>
                <td><a href="{{ $editorialSection['url'] }}">{{ $editorialSection['title'] }}</a></td>
                <td>{{ number_format($editorialSection['stories']) }}</td>
                <td>{{ $editorialSection['open'] ? 'Open' : 'Not open yet' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
<div class="panel" id="internal-links">
    <h2>Automatic internal links</h2>
    <p class="muted">Each story links to up to {{ \App\Services\Seo\RelatedStories::IN_BODY }} related stories in its text ("Also read", where the text has room) and up to {{ \App\Services\Seo\RelatedStories::GRID }} more under it, chosen by shared topics and section. The link text is always the other story's headline. Stories with no topics in common with others get few links: adding topics helps.</p>
    @if($internalLinks['stories'] === 0)
        <p>No published stories yet.</p>
    @else
        <ul class="plain-list">
            <li><strong>{{ number_format($internalLinks['with_related']) }}</strong> of the newest {{ number_format($internalLinks['stories']) }} stories show related stories</li>
            <li><strong>{{ number_format($internalLinks['with_text_links']) }}</strong> with a link in their text</li>
            <li><strong>{{ number_format($internalLinks['without']) }}</strong> without any related story</li>
        </ul>
    @endif
</div>
