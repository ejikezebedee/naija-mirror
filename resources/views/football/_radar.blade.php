{{-- Reported moves: the sign first, then the headline. Expects $items and $level (of the headlines). --}}
<div class="tm-radar">
    @foreach($items as $item)
        <article>
            <p class="tm-radar-sign">@include('partials.transfer-sign', ['status' => $item->transferSign()])</p>
            <div>
                <h{{ $level }}><a href="{{ $item->url() }}">{{ $item->title }}</a></h{{ $level }}>
                @if($item->excerpt)<p>{{ $item->excerpt }}</p>@endif
                <p class="meta"><time datetime="{{ $item->publish_at->toAtomString() }}">{{ \App\Support\RelativeTime::format($item->publish_at) }}</time>@if(\App\Support\Members::locks($item)) <span class="members-tag">For members</span>@endif</p>
            </div>
        </article>
    @endforeach
</div>
