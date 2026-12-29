{{-- The masthead of Transfer Mirror. Expects $formats (those with a story) and $format (null on the front page). --}}
@include('partials.transfer-css')
<header class="tm-mast{{ $format === null ? '' : ' is-small' }}">
    <{{ $format === null ? 'h1' : 'p' }} class="tm-name" translate="no">@if($format !== null)<a href="{{ route('football') }}">TRANSFER MIRROR</a>@else TRANSFER MIRROR @endif</{{ $format === null ? 'h1' : 'p' }}>
    <p class="tm-powered" translate="no">Powered by The Naija Mirror</p>
    @if($format === null)
        <p class="tm-intro">{{ \App\Support\TransferMirror::INTRODUCTION }}</p>
    @else
        <h1>{{ $title }}</h1>
        <p class="tm-intro">{{ $description }}</p>
    @endif
    @if($formats !== [])
        <nav class="tm-nav" aria-label="Transfer Mirror">
            <ul>
                @foreach($formats as $slug)<li><a href="{{ route('football.format', $slug) }}" @if($slug === $format) aria-current="page" @endif>{{ \App\Support\TransferMirror::FORMATS[$slug][0] }}</a></li>@endforeach
                <li><a href="{{ route('football.format', 'latest') }}" @if($format === 'latest') aria-current="page" @endif>All stories</a></li>
            </ul>
        </nav>
    @endif
</header>
