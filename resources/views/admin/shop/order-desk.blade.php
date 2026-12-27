{{-- Notes, tags, colleague, hold and corrections of one order. Only for the office; writes go through App\Services\Shop\OrderDesk. --}}
@php([$D, $sends, $buyers, $works] = [app(\App\Services\Shop\OrderDesk::class), Gate::check('shop.send'), Gate::check('shop.customers'), Gate::any(\App\Services\Shop\OrderDesk::WORK)])
@php($people = $D::people())
<section class="panel" id="desk">
    <h2>In the office</h2>
    <p class="muted">The buyer sees nothing of this.</p>
    @if($works)<form method="post" action="{{ route('admin.shop.order.assign', $order) }}" class="inline-form">@csrf<label>Who looks after it<select name="user"><option value="">Nobody</option>@foreach($people as $person)<option value="{{ $person->id }}" @selected($order->assigned_to === $person->id)>{{ $person->name }}</option>@endforeach</select></label><button>Save</button></form>@else<p>Who looks after it: {{ $people->firstWhere('id', $order->assigned_to)?->name ?? 'nobody' }}</p>@endif
    <h3>Tags</h3>
    @if($tags = $D::tags([$order->id])->get($order->id, []))<ul class="order-tags">@foreach($tags as $tag)<li>@unless($works)<span class="pill">{{ $tag }}</span></li>@continue @endunless<form method="post" action="{{ route('admin.shop.order.untag', $order) }}">@csrf @method('DELETE')<input type="hidden" name="tag" value="{{ $tag }}"><span class="pill">{{ $tag }}</span> <button aria-label="Take the tag {{ $tag }} away">Remove</button></form></li>@endforeach</ul>@endif
    @if($works)<form method="post" action="{{ route('admin.shop.order.tag', $order) }}" class="inline-form">@csrf<label>New tag<input name="tag" maxlength="40" required></label><button>Add</button></form>@endif
    @if($buyers)
    <h3>Notes</h3>
    @foreach($D::notes($order) as $n)<article class="order-note"><p class="preserve">{{ $n->body }}</p><p class="muted">{{ $n->user?->name ?? 'A former colleague' }}, {{ $n->created_at->format('j M Y, H:i') }}</p><form method="post" action="{{ route('admin.shop.order.note.forget', [$order, $n->id]) }}">@csrf @method('DELETE')<button>Delete this note</button></form></article>@endforeach
    <form method="post" action="{{ route('admin.shop.order.note', $order) }}" data-once>@csrf<label>New note<textarea name="note" rows="3" maxlength="2000" required>{{ old('note') }}</textarea></label><button>Save the note</button></form>
    <p class="muted">Write only what is needed for this order. The buyer can ask for a copy. Notes and tags are deleted after {{ $D::NOTES_MONTHS }} months.</p>
    @endif
    @if($sends && $order->toSend() && ! $D::holds($order))
    <h3>Let it wait</h3>
    <form method="post" action="{{ route('admin.shop.order.hold', $order) }}" class="inline-form">@csrf<label>Why<select name="reason">@foreach($D::REASONS as $key => $why)<option value="{{ $key }}">{{ $why }}</option>@endforeach</select></label><button>Put on hold</button></form>
    @endif
    @if($sends && $order->toSend())
        @foreach($order->items as $item)
        @php($product = \App\Models\Product::query()->find($item->product_id))
        @if($D->whyNoOtherSize($order, $item, $product) === null && count($product->options) > 1)
        <details><summary>Change the size of {{ $item->label() }}</summary>
            <form method="post" action="{{ route('admin.shop.order.size', [$order, $item]) }}" data-once>@csrf @method('PUT')
                <label>New size<select name="size" required><option value="">Choose</option>@foreach(array_keys($product->options) as $size)@if((string) $size !== $item->option)<option @disabled($product->room((string) $size)['now'] < $item->quantity)>{{ $size }}</option>@endif @endforeach</select></label>
                <p class="muted">All {{ $item->quantity }} of this line. The price stays, and the stock of both sizes changes.@if($D::hasPaper($order)) The receipt or invoice was made already and still names the old size.@endif</p>
                <button>Change the size</button></form></details>
        @endif
        @endforeach
    @endif
    @if($sends && $buyers && $order->delivery && $D->whyFixed($order) === null)
    <details @if($errors->hasAny(['name', 'street', 'city', 'region', 'postcode', 'phone', 'address'])) open @endif><summary>Correct the {{ $order->pickup ? 'name or phone number' : 'address' }}</summary>
        <form method="post" action="{{ route('admin.shop.order.address', $order) }}" data-once>@csrf @method('PUT')
            @foreach(['name' => 'Full name', 'street' => 'Street address', 'city' => 'Town or city', 'region' => 'State or region', 'postcode' => 'Postcode', 'phone' => 'Phone number'] as $key => $name)@if(! $order->pickup || in_array($key, ['name', 'phone'], true))<label>{{ $name }}<input name="{{ $key }}" maxlength="120" value="{{ old($key, $order->delivery[$key] ?? '') }}" @required(! in_array($key, ['region', 'postcode'], true))></label>@endif @endforeach
            @unless($order->pickup)<p class="muted">The country and what the buyer paid for delivery stay as they are.</p>@endunless
            <button>Save the address</button></form></details>
    @endif
</section>
