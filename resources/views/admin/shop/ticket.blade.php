@extends('layouts.admin')
@section('title', 'Message '.$ticket->number)
@section('content')
<div class="admin-heading"><div><div class="kicker"><a href="{{ route('admin.shop.tickets') }}">Messages of buyers</a></div><h1>{{ $ticket->subject }}</h1>
    <p>{{ $ticket->number }}. {{ \App\Models\ShopTicket::STATUSES[$ticket->status] ?? $ticket->status }}. {{ $ticket->name }} {{ $ticket->email }}</p>
    <p>@if($ticket->order)<a href="{{ route('admin.shop.order', $ticket->order) }}">Order {{ $ticket->order->number() }}</a>@else No order: the number was missing, or it did not fit the email address.@endif @if($ticket->return) <a href="{{ route('admin.shop.returns.show', $ticket->return) }}">Return {{ $ticket->return->number }}</a>@endif</p></div></div>
@if($ticket->source === 'form')<p class="muted">This came through the contact form. Anybody can type any email address there, so do not tell them personal things before you are sure who it is.</p>@endif
@if($ticket->escalated_at && in_array($ticket->status, ['new', 'open'], true))<div class="notice">Waited too long: longer than the hours on your page “Times and ready answers”.</div>@endif
@if($ticket->was_solved === false)<div class="notice">The buyer said that it was not solved.</div>@elseif($ticket->was_solved)<p>The buyer said that it was solved.</p>@endif
@foreach($ticket->messages as $m)
<div @class(['panel', 'office-note' => $m->kind === 'note'])>
    <h2>{{ ['customer' => 'The buyer', 'staff' => 'Our answer', 'note' => 'Note for colleagues'][$m->kind] ?? '' }}</h2><p class="muted">{{ $m->created_at->format('j F Y, H:i') }}{{ $m->user ? ', '.$m->user->name : '' }}{{ $m->kind === 'note' ? '. The buyer never sees this.' : '' }}</p>
    <p class="preserve">{{ $m->body }}</p>
    @if($m->photos->isNotEmpty())<div class="order-designs">@foreach($m->photos as $photo)<a href="{{ route('admin.shop.tickets.photo', [$ticket, $photo->uuid]) }}"><img src="{{ route('admin.shop.tickets.photo', [$ticket, $photo->uuid]) }}" alt="Photo {{ $loop->iteration }}" loading="lazy"></a>@endforeach</div>@endif
</div>
@endforeach
@if($ready->isNotEmpty())
<form class="inline-form" method="get" action="{{ route('admin.shop.tickets.show', $ticket) }}"><label>Start from a ready answer<select name="ready">@foreach($ready as $one)<option value="{{ $one->id }}" @selected($chosen?->id === $one->id)>{{ $one->title }}</option>@endforeach</select></label><button>Put it below</button></form>
@endif
<form class="panel" method="post" action="{{ route('admin.shop.tickets.write', $ticket) }}" enctype="multipart/form-data" data-once>@csrf
    <input type="hidden" name="form" value="{{ old('form', $form) }}">
    <h2>Write</h2>
    <label>Your words<textarea name="message" rows="7" maxlength="5000" required>{{ old('message', $chosen?->body) }}</textarea></label>
    <label>Photos (optional)<input name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp"></label>
    <button class="primary" name="kind" value="staff">Send to the buyer</button> <button name="kind" value="note">Keep as a note for colleagues</button>
</form>
<form class="panel" method="post" action="{{ route('admin.shop.tickets.update', $ticket) }}">@csrf @method('PUT')
    <h2>How it stands</h2>
    <label>State<select name="status">@foreach(\App\Models\ShopTicket::STATUSES as $key => $label)<option value="{{ $key }}" @selected($ticket->status === $key)>{{ $label }}</option>@endforeach</select></label>
    <label>Priority<select name="priority">@foreach(\App\Models\ShopTicket::PRIORITIES as $key => $label)<option value="{{ $key }}" @selected($ticket->priority === $key)>{{ $label }}</option>@endforeach</select></label>
    <label>Who looks after it<select name="user_id"><option value="">Nobody yet</option>@foreach($people as $person)<option value="{{ $person->id }}" @selected($ticket->user_id === $person->id)>{{ $person->name }}</option>@endforeach</select></label>
    <p class="muted">“Solved” asks the buyer one question by email: Was this solved?</p>
    <button>Save</button>
</form>
@endsection
