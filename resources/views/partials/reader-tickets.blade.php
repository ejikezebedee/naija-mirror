{{-- What a signed-in buyer wrote to the shop. --}}
@if(\App\Services\Shop\Care\Tickets::ready())
@php($written = \App\Models\ShopTicket::query()->where('email_hash', session('reader_hash'))->orderByDesc('last_message_at')->limit(50)->get())
@if($written->isNotEmpty())
    <h2 id="messages">Your messages to the shop</h2>
    <ul class="account-list">@foreach($written as $t)<li><a href="{{ route('shop.ticket', $t->uuid) }}">{{ $t->subject }}</a><span>{{ $t->number }}, {{ $t->last_message_at->format('j F Y') }}. {{ $t->said() }}.</span></li>@endforeach</ul>
@endif
@endif
