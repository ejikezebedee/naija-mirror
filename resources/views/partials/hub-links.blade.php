{{-- Required: $article. The coverage hubs this story belongs to (App\Support\Hubs::forArticle), linked from the story. --}}
@php($storyHubs = \App\Support\Hubs::forArticle($article))
@if($storyHubs !== [])
    <aside class="hub-callout" aria-label="Part of our coverage">
        @foreach($storyHubs as $storyHub)
            <p>Part of our coverage: <a href="{{ $storyHub['url'] }}">{{ $storyHub['title'] }}</a> <span class="muted">from the {{ $storyHub['desk'] }}</span></p>
        @endforeach
    </aside>
@endif
