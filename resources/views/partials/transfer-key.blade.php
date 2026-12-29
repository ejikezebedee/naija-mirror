{{-- What each sign means. --}}
<section class="tm-key" aria-labelledby="tm-key-title">
    <h3 id="tm-key-title">What the signs mean</h3>
    <dl>
        @foreach(\App\Support\TransferMirror::SIGNS as $status => [$word, $meaning])
            <div><dt>@include('partials.transfer-sign')</dt><dd>{{ $meaning }}</dd></div>
        @endforeach
    </dl>
</section>
