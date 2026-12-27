{{-- The files of a paid order (App\Services\Shop\Files\FileRights). --}}
@foreach($order->items as $item)
@php($access = app(\App\Services\Shop\Files\FileRights::class)->of($order, $item))
@continue($access === null)
@if($access->isOpen())
    <p class="member-actions"><a class="member-join" href="{{ route('shop.download', [$order->uuid, $item->id]) }}" download>Download <span translate="no">{{ $item->name }}</span></a><span class="muted">{{ strtoupper(pathinfo($access->file['file_name'], PATHINFO_EXTENSION)) }}, {{ max(0.1, round($access->file['file_size'] / 1048576, 1)) }} MB</span></p>
    @if($access->most !== null)<p>{{ $access->left() }} of {{ $access->most }} downloads left</p>@endif
    @if($access->until)<p>You can download it until {{ $access->until->format('j F Y') }}</p>@endif
    @if($access->version && ($access->version->label || $access->version->note))<p>Version {{ $access->version->name() }}</p>@if($access->version->note)<p class="preserve">{{ $access->version->note }}</p>@endif @endif
    @if(\App\Services\Shop\Files\FileRights::ready())
    @if(($link = session('file_link')) && $link['item'] === $item->id)
        <p role="status" class="notice"><span>This link works until {{ $link['until'] }}</span> <a href="{{ $link['url'] }}" translate="no">{{ $link['url'] }}</a> <span>It counts as one of your downloads. Whoever has the link can use it.</span></p>
    @else
        <form method="post" action="{{ route('shop.order.file.link', [$order->uuid, $item->id]) }}">@csrf<button class="save-later">Get a link for another device</button></form>
    @endif
    @if(\App\Services\Shop\Files\FileRights::isOn() && $access->right?->updates !== false)
        <form method="post" action="{{ route('shop.order.file.news', [$order->uuid, $item->id]) }}">@csrf<input type="hidden" name="tell" value="{{ $access->right?->tell ? 0 : 1 }}">@if($access->right?->tell)<p>We email you when there is a new version.</p>@endif<button class="save-later">{{ $access->right?->tell ? 'Stop these emails' : 'Email me when there is a new version' }}</button></form>
    @endif
    @endif
@else
    <p><strong translate="no">{{ $item->name }}</strong></p>
    <p class="notice">{{ $access->file === null ? 'This file is not here now. Contact us.' : $access->reason() }}</p>
    @if($access->right?->tell)<form method="post" action="{{ route('shop.order.file.news', [$order->uuid, $item->id]) }}">@csrf<input type="hidden" name="tell" value="0"><button class="save-later">Stop these emails</button></form>@endif
@endif
@if($access->right?->licence)<details class="product-terms"><summary>What you may do with it</summary><p class="preserve">{{ $access->right->licence }}</p></details>@endif
@endforeach
