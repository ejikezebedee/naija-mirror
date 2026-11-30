@if($updated)
    <p class="byline">Last updated <time datetime="{{ $updated->toAtomString() }}">{{ $updated->setTimezone(config('site.display_timezone'))->format('j F Y') }}</time></p>
@endif
