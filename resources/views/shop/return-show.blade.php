@extends('layouts.public')
@php([$withdrawal, $at] = [$return->kind === \App\Models\ShopReturn::WITHDRAWAL, [$order->uuid, $return->uuid]])
@section('title', $return->title().' | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="return-title">
    <h1 id="return-title">{{ $return->title() }}</h1>
    @include('shop.return-errors')
    <p><strong>{{ $return->said() }}</strong></p>
    @if($return->isByShop())<p>We cancelled this order on {{ $return->withdrew_at?->format('j F Y') }}. Nothing of it will be sent.</p>
    @elseif($withdrawal)<p>You withdrew from this order on {{ $return->withdrew_at?->format('j F Y') }} at {{ $return->withdrew_at?->format('H:i') }} UTC.</p>@endif
    @if($return->money() && ! $return->refundFailed() && $return->refund?->state !== \App\Models\ShopRefund::ASKED)<p>{{ $return->refund?->state === \App\Models\ShopRefund::DONE ? 'We gave you '.$return->money().' back.' : 'You get '.$return->money().' back.' }}</p>@endif
    @if($all = $return->moneyInAll())<p>You got {{ $all[0] }} back before, so it is {{ $all[1] }} in all.</p>@endif
    @if($return->newOrder)<p><a href="{{ route('shop.order', $return->newOrder->uuid) }}">See the order with your new pieces</a></p>@endif
    @if($return->answer)<h2>What we wrote</h2><p class="preserve">{{ $return->answer }}</p>@endif
    @if($return->status === \App\Models\ShopReturn::APPROVED && $return->send_back)
        @php($some = $return->items->contains(fn ($i) => $i->comesBack() < $i->quantity))
        @if($some)<h2>Send this back</h2><ul>@foreach($return->items as $item)@if($item->comesBack())<li translate="no">{{ $item->label($item->comesBack()) }}</li>@endif @endforeach</ul><p>We do not send the rest any more, and you do not have to send files back.</p>@endif
        @if($rules['address'])<h2>Send it to</h2><p class="preserve">{{ $rules['address'] }}</p>
        <p>Write <strong>{{ $return->number }}</strong> on the parcel. {{ ['buyer' => 'You pay for sending it back.', 'shop' => 'We pay for sending it back.'][$return->pays] ?? '' }}</p>
        <p class="member-actions"><a class="member-join" href="{{ route('shop.return.label', $at) }}">Print the label</a></p>@endif
        <form method="post" action="{{ route('shop.return.track', $at) }}">@csrf
            <h2>{{ $return->sent_at ? 'You sent it on '.$return->sent_at->format('j F Y') : 'Did you send it?' }}</h2>
            <label for="carrier">Who carries it? (optional)</label><input id="carrier" name="carrier_name" maxlength="80" value="{{ old('carrier_name', $return->carrier_name) }}">
            <label for="tracking">Parcel number (optional)</label><input id="tracking" name="tracking" maxlength="200" value="{{ old('tracking', $return->tracking) }}">
            <button>{{ $return->sent_at ? 'Save' : 'I sent it' }}</button>
        </form>
    @endif
    @if($return->canObject())
        <form method="post" action="{{ route('shop.return.object', $at) }}" data-once>@csrf
            <h2>Ask us to look again</h2>
            <p>You can do this once. Tell us why you see it differently.</p>
            <label for="objection">Your reason</label><textarea id="objection" name="words" rows="5" maxlength="2000" required>{{ old('words') }}</textarea>
            <button>Send</button>
        </form>
    @endif
    <h2>What it is about</h2>
    <ul>@foreach($return->items as $item)<li><span translate="no">{{ $item->label() }}</span>@if($item->wish_option) (you would like {{ $item->wish_option }})@endif</li>@endforeach</ul>
    @unless($withdrawal)<p>{{ $return->reasonLabel() }}. You would like: {{ mb_strtolower(\App\Models\ShopReturn::WISHES[$return->wish] ?? $return->wish) }}.</p>@endunless
    @if($return->words)<h2>What you wrote</h2><p class="preserve">{{ $return->words }}</p>@endif
    @if($return->objection)<h2>What you wrote when you asked again</h2><p class="preserve">{{ $return->objection }}</p>@endif
    @if($return->photos->isNotEmpty())<p class="return-photos">@foreach($return->photos as $photo)<a href="{{ route('shop.return.photo', [...$at, $photo->uuid]) }}"><img src="{{ route('shop.return.photo', [...$at, $photo->uuid]) }}" width="120" alt="Your photo {{ $loop->iteration }}" loading="lazy"></a>@endforeach</p>@endif
    @if($return->canBeTakenBack())<form method="post" action="{{ route('shop.return.cancel', $at) }}">@csrf<button class="return-quiet">I want to keep it. Take this back</button></form>@endif
    <p class="muted"><a href="{{ route('shop.order', $order->uuid) }}">Back to order {{ $order->number() }}</a>. @if(\App\Services\Shop\Care\Tickets::isOpen())<a href="{{ route('shop.order.question', [$order->uuid, 'return' => $return->number]) }}">Contact us</a>@else<a href="{{ route('contact') }}">Contact us</a>@endif if something is not clear.</p>
</section>
@endsection
