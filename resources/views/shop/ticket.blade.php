@extends('layouts.public')
@section('title', 'Your message '.$ticket->number.' | '.config('app.name'))
@section('robots', 'noindex,nofollow')
@section('content')
<section class="member-form member-single returns" aria-labelledby="ticket-title">
    <h1 id="ticket-title">{{ $ticket->subject }}</h1>
    <p>Your message {{ $ticket->number }}. <strong>{{ $ticket->said() }}.</strong> @if($ticket->order) It is about <a href="{{ route('shop.order', $ticket->order->uuid) }}">Order {{ $ticket->order->number() }}</a>.@endif</p>
    @include('shop.return-errors')
    @if($ticket->asksWhetherSolved())
    <form method="post" action="{{ route('shop.ticket.solved', $ticket->uuid) }}">@csrf
        <h2>Was this solved?</h2>
        <p class="member-actions"><button name="solved" value="yes">Yes</button> <button name="solved" value="no" class="return-quiet">No</button></p>
    </form>
    @endif
    <ol class="talk">
    @foreach($ticket->talk as $m)
        <li @class(['ours' => $m->kind === 'staff'])><p class="muted">{{ $m->kind === 'staff' ? 'We wrote' : 'You wrote' }} on {{ $m->created_at->format('j F Y, H:i') }}</p><p class="preserve">{{ $m->body }}</p>
        @if($m->photos->isNotEmpty())<p class="return-photos">@foreach($m->photos as $photo)<a href="{{ route('shop.ticket.photo', [$ticket->uuid, $photo->uuid]) }}"><img src="{{ route('shop.ticket.photo', [$ticket->uuid, $photo->uuid]) }}" width="120" alt="Photo {{ $loop->iteration }}" loading="lazy"></a>@endforeach</p>@endif</li>
    @endforeach
    </ol>
    <form method="post" action="{{ route('shop.ticket', $ticket->uuid) }}" enctype="multipart/form-data" data-once>
        @csrf<input type="hidden" name="form" value="{{ old('form', $form) }}">
        <h2>{{ $ticket->status === 'solved' ? 'Something else about this?' : 'Write more' }}</h2>
        <label for="message">Your message</label><textarea id="message" name="message" rows="6" required maxlength="5000">{{ old('message') }}</textarea>
        @include('shop.photos')
        <button>Send</button>
    </form>
</section>
@endsection
