{{-- Google Discover readiness of recent stories (App\Services\Seo\DiscoverReadiness): counted from the stories, nothing estimated. --}}
@inject('discoverReadiness', \App\Services\Seo\DiscoverReadiness::class)
@php($discover = $discoverReadiness->summary())
<div class="panel" id="discover-readiness">
    <h2>Google Discover readiness</h2>
    <p class="muted">Stories open to Google and first published in the last {{ $discover['days'] }} days. Discover asks for a large photo (at least {{ number_format($discover['min_width']) }} px wide), accurate dates and honest headlines; meeting these makes a story eligible, it does not get it shown.</p>
    @if($discover['stories'] === 0)
        <p>No stories open to Google were published in the last {{ $discover['days'] }} days.</p>
    @else
        <ul class="plain-list">
            <li><strong>{{ number_format($discover['stories']) }}</strong> {{ $discover['stories'] === 1 ? 'story' : 'stories' }}{{ $discover['truncated'] ? ' (the newest '.number_format($discover['stories']).' read)' : '' }}</li>
            <li><strong>{{ number_format($discover['with_photo']) }}</strong> with an approved lead photo</li>
            <li><strong>{{ number_format($discover['large_photo']) }}</strong> with a lead photo at least {{ number_format($discover['min_width']) }} px wide</li>
            <li><strong>{{ number_format($discover['photo_with_alt']) }}</strong> with alt text on the lead photo</li>
        </ul>
        @if($discover['needs_work_total'] > 0)
            <h3>Stories to fix ({{ number_format($discover['needs_work_total']) }}{{ $discover['needs_work_total'] > count($discover['needs_work']) ? ', newest '.count($discover['needs_work']).' shown' : '' }})</h3>
            <ul class="checks">
                @foreach($discover['needs_work'] as $row)
                    <li class="check-warn"><a href="{{ route('admin.edit', $row['article']) }}">{{ $row['article']->title }}</a> · {{ implode(' ', $row['problems']) }}</li>
                @endforeach
            </ul>
        @else
            <p>Every one of these stories has a large lead photo with alt text.</p>
        @endif
    @endif
</div>
