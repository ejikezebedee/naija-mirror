{{-- The files this buyer paid for: downloaded or not, and what the office can change. --}}
@if($order->isPaid() && \App\Services\Shop\Files\FileRights::ready())
@foreach($order->items as $item)
@php($access = app(\App\Services\Shop\Files\FileRights::class)->of($order, $item))
@continue($access === null)
<section class="panel" aria-label="File: {{ $item->name }}">
    <h2>File: {{ $item->name }}</h2>
    <p>{{ $access->taken === 0 ? 'Not downloaded yet.' : 'Downloaded '.$access->taken.($access->taken === 1 ? ' time' : ' times').', last on '.$access->last?->format('j F Y, H:i').' UTC.' }} @if($access->most !== null){{ $access->left() }} of {{ $access->most }} left. @endif @if($access->until)Open until {{ $access->until->format('j F Y') }}. @endif @if($access->version)Version {{ $access->version->name() }}.@endif</p>
    @unless($access->isOpen())<p class="notice">The buyer reads: {{ $access->reason() }}</p>@endunless
    @if(Gate::check('shop.care') && $access->why !== \App\Services\Shop\Files\FileAccess::RETURNED)
    <form method="post" action="{{ route('admin.shop.order.file', [$order, $item]) }}">@csrf @method('PUT')
        @if($access->why === \App\Services\Shop\Files\FileAccess::STOPPED)<button name="do" value="open">Open it again</button>
        @else @if($access->most !== null)<button name="do" value="more">Allow one more download</button>@endif <button name="do" value="stop">Close the download</button>@endif
    </form>
    @if($access->until && $access->why !== \App\Services\Shop\Files\FileAccess::STOPPED)<form method="post" action="{{ route('admin.shop.order.file', [$order, $item]) }}">@csrf @method('PUT')<label>Open for so many days from today<input type="number" name="days" min="1" max="3650" required></label><button name="do" value="longer">Open longer</button></form>@endif
    @endif
</section>
@endforeach
@endif
