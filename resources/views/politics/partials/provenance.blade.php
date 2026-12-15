{{-- Required: $record (with sources loaded). Every public politics page includes this. --}}
<section class="pol-provenance" aria-labelledby="pol-provenance-title">
    <h2 id="pol-provenance-title">Sources and verification</h2>
    @if($record->verified_at ?? null)
        <p>Verified by The Naija Mirror on <time datetime="{{ $record->verified_at->toDateString() }}">{{ $record->verified_at->setTimezone(config('site.display_timezone'))->format('j F Y') }}</time>.</p>
    @endif
    <ul>
        @if(filled($record->official_url ?? null))
            <li>Official source: {{ \App\Services\Newsroom\StaffPageText::link($record->official_url, $record->official_url) }}</li>
        @endif
        @foreach($record->sources as $source)
            <li>
                {{ \App\Services\Newsroom\StaffPageText::link($source->url, $source->source_name) }}
                @if($source->document_title) &ndash; {{ $source->document_title }}@endif
                &middot; retrieved <time datetime="{{ $source->retrieved_on->toDateString() }}">{{ $source->retrieved_on->format('j F Y') }}</time>
            </li>
        @endforeach
    </ul>
    <p class="muted">Facts come from the official sources above. Text labelled &ldquo;Summary by The Naija Mirror&rdquo; is the newsroom&rsquo;s own plain-language description. <a href="{{ route('corrections') }}">Report an error</a>.</p>
</section>
