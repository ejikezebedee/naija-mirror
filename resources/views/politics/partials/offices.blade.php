{{-- Required: $offices (PoliticalOffice collection), $show ('figure' | 'institution'), $title. --}}
@if($offices->isNotEmpty())
    <section class="pol-section" aria-labelledby="pol-offices-{{ \Illuminate\Support\Str::slug($title) }}" id="offices">
        <h2 id="pol-offices-{{ \Illuminate\Support\Str::slug($title) }}">{{ $title }}</h2>
        <ul class="pol-list">
            @foreach($offices as $office)
                <li>
                    @if($show === 'figure')<a href="{{ $office->figure->url() }}">{{ $office->figure->name }}</a>, @endif
                    <strong>{{ $office->title }}</strong>@if($office->jurisdiction) ({{ $office->jurisdiction }})@endif
                    @if($show === 'institution' && $office->institution?->isLive()) · <a href="{{ $office->institution->url() }}">{{ $office->institution->name }}</a>@endif
                    · {{ $office->period() }}
                    @if($office->verified_at)<span class="muted"> · verified {{ $office->verified_at->setTimezone(config('site.display_timezone'))->format('j M Y') }}</span>@endif
                    @if($office->official_url)· {{ \App\Services\Newsroom\StaffPageText::link($office->official_url, 'official record', 'rel="noopener" target="_blank"') }}@endif
                </li>
            @endforeach
        </ul>
    </section>
@endif
