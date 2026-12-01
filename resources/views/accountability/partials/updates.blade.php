{{-- Required: $updates (collection of AccountabilityUpdate). --}}
@if($updates->isNotEmpty())
<section class="pol-section" aria-labelledby="acc-timeline">
    <h2 id="acc-timeline">Timeline</h2>
    <ol class="acc-timeline">
        @foreach($updates as $update)
            <li><time datetime="{{ $update->happened_on->toDateString() }}">{{ $update->happened_on->format('j F Y') }}</time>
                <strong>{{ $update->title }}</strong>
                @if($update->note)<p class="preserve">{{ $update->note }}</p>@endif
                @if($update->source_url)<a href="{{ $update->source_url }}" rel="noopener noreferrer external">Source</a>@endif</li>
        @endforeach
    </ol>
</section>
@endif
