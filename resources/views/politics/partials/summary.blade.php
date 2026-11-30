{{-- Required: $text. Optional: $label. Newsroom-written text is always labelled as such. --}}
@if(filled($text))
    <section class="pol-section" aria-labelledby="pol-summary-title">
        <h2 id="pol-summary-title">{{ $label ?? 'Summary by The Naija Mirror' }}</h2>
        <p class="preserve">{{ $text }}</p>
    </section>
@endif
