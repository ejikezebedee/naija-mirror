{{-- Masthead (PageController::masthead): only real records and settings; anything not entered is left out. --}}
<section class="masthead-section" id="masthead" aria-labelledby="masthead-title">
    <h2 id="masthead-title">Masthead</h2>
    <dl class="masthead-list">
        @if($masthead['publisher'])
            <dt>Publisher and owner</dt>
            <dd>{{ $masthead['publisher'] }}@if($masthead['address'])<br>{{ $masthead['address'] }}@endif @if($masthead['founded'])<br>Founded {{ $masthead['founded'] }}@endif</dd>
        @endif
        @if($masthead['editor'])
            <dt>Editor-in-chief</dt>
            <dd>{{ $masthead['editor'] }}</dd>
        @endif
        @if($masthead['people'] !== [])
            <dt>Journalists</dt>
            <dd><ul class="plain-list">@foreach($masthead['people'] as $person)<li><a href="{{ $person->publicUrl() }}">{{ $person->name }}</a>@if($person->job_title), {{ $person->job_title }}@endif</li>@endforeach</ul></dd>
        @endif
        @foreach($masthead['desks'] as $desk)
            <dt>Newsroom desk</dt>
            <dd><a href="{{ $desk->publicUrl() }}">{{ $desk->name }}</a>: the shared byline of our automated newsroom desk. Its stories are written with the help of AI from the sources listed on each story, and say so on the page. Our <a href="{{ route('policy') }}">editorial policy</a> explains how we use AI.</dd>
        @endforeach
        <dt>Corrections</dt>
        <dd>See our <a href="{{ route('corrections') }}">corrections and clarifications</a>, or <a href="{{ route('contact', ['category' => 'corrections']) }}">report an error</a>.@if(isset($masthead['contacts']['Corrections'])) Email <a href="mailto:{{ $masthead['contacts']['Corrections'] }}">{{ $masthead['contacts']['Corrections'] }}</a>.@endif</dd>
        <dt>Contact</dt>
        <dd><a href="{{ route('contact') }}">Contact page</a>@foreach($masthead['contacts'] as $label => $email)@continue($label === 'Corrections') · {{ $label }}: <a href="mailto:{{ $email }}">{{ $email }}</a>@endforeach</dd>
    </dl>
</section>
