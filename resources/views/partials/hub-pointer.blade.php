{{-- Optional: $category. A line pointing from a section page to the coverage hubs that draw on it (App\Support\Hubs). --}}
@php($sectionHubs = \App\Support\Hubs::forCategory($category ?? null))
@if($sectionHubs !== [])
    <p class="hub-pointer">In focus: @foreach($sectionHubs as $sectionHub)<a href="{{ $sectionHub['url'] }}">{{ $sectionHub['title'] }}</a>@if(! $loop->last) · @endif @endforeach</p>
@endif
