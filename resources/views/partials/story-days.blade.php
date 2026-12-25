{{-- Latest news: the stories under the day they were published, in the site's time zone. Expects $articles, newest first. --}}
@php($zone = config('site.display_timezone'))
@php($today = now($zone)->toDateString())
@php($yesterday = now($zone)->subDay()->toDateString())
@foreach(collect($articles->items())->groupBy(fn ($a) => $a->publish_at->setTimezone($zone)->toDateString()) as $day => $items)
    <section class="story-day" aria-labelledby="day-{{ $day }}">
        <h2 id="day-{{ $day }}">{{ $day === $today ? 'Today' : ($day === $yesterday ? 'Yesterday' : \Illuminate\Support\Carbon::parse($day)->format('l, j F Y')) }}</h2>
        <div class="story-rows">@foreach($items as $item)@include('partials.story-row', ['when' => 'time'])@endforeach</div>
    </section>
@endforeach
