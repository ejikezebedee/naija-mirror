{{-- Required: $article. The coverage hubs (App\Support\Hubs::forArticle) and the open editorial sections
     (App\Support\EditorialSections::forArticle) this story belongs to, linked from the story. --}}
@php($storyHubs = \App\Support\Hubs::forArticle($article))
@php($storySections = \App\Support\EditorialSections::forArticle($article))
@if($storyHubs !== [] || $storySections !== [])
    <aside class="hub-callout" aria-label="Part of our coverage">
        @foreach($storyHubs as $storyHub)
            <p>Part of our coverage: <a href="{{ $storyHub['url'] }}">{{ $storyHub['title'] }}</a> <span class="muted">from the {{ $storyHub['desk'] }}</span></p>
        @endforeach
        @if($storySections !== [])
            <p>In our editorial sections: @foreach($storySections as $storySection)<a href="{{ $storySection['url'] }}">{{ $storySection['title'] }}</a>@if(! $loop->last) · @endif @endforeach</p>
        @endif
    </aside>
@endif
