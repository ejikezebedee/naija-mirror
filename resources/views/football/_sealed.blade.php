{{-- Confirmed transfers as a board: headline, then who left whom for whom, and the fee, as far as they were told.
     Expects $items and $level (of the headlines). --}}
<div class="tm-board">
    @foreach($items as $item)
        @php($deal = \App\Support\Members::locks($item) ? [] : array_intersect_key($item->shownDeal(), ['from' => 1, 'to' => 1, 'fee' => 1]))
        <article>
            <h{{ $level }}><a href="{{ $item->url() }}">{{ $item->title }}</a></h{{ $level }}>
            @if($deal !== [])
                <dl>@foreach($deal as $fact => $value)<div class="tm-board-{{ $fact }}"><dt>{{ \App\Support\TransferMirror::DEAL[$fact][0] }}</dt><dd @if($fact !== 'fee') translate="no" @endif>{{ $value }}</dd></div>@endforeach</dl>
            @elseif($item->excerpt)<p>{{ $item->excerpt }}</p>@endif
            <p class="tm-board-when"><time datetime="{{ $item->publish_at->toAtomString() }}">{{ \App\Support\RelativeTime::format($item->publish_at) }}</time>@if(\App\Support\Members::locks($item)) <span class="members-tag">For members</span>@endif</p>
        </article>
    @endforeach
</div>
