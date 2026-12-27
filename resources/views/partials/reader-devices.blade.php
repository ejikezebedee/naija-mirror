{{-- Where this reader is signed in. App\Services\Shop\Devices. --}}
@php($devices = \App\Services\Shop\Devices::all(session()->driver(), session('reader_hash')))
<h2 id="devices">Where you are signed in</h2>
@if($devices->isNotEmpty())
<ul class="account-list">@foreach($devices as $d)
    <li><span translate="no">{{ $d->name }}</span><span class="muted">@if($d->here)This device @else <span>Last used on</span> <span>{{ \Illuminate\Support\Carbon::parse($d->seen_on)->format('j F Y') }}</span>@endif</span>
    @unless($d->here)<form method="post" action="{{ route('reader.device.end', $d->id) }}">@csrf @method('DELETE')<button class="plain">Sign out there<span class="sr-only" translate="no">: {{ $d->name }}</span></button></form>@endunless</li>@endforeach</ul>
@endif
<form method="post" action="{{ route('reader.everywhere') }}">@csrf<button class="plain">Sign out on all my other devices</button></form>
