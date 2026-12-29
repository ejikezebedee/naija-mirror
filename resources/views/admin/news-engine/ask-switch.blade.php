{{-- "Ask me before every football story": $ask from NewsEngineController::asks --}}
<section class="panel" id="ask-all" aria-labelledby="ask-all-title">
    <h2 id="ask-all-title">Ask me before every football story</h2>
    @if($engine->id === $engine::FOOTBALL)
    <p>On: the football engine asks you before every story for Transfer Mirror{{ $ask['here'] ? ', and this website takes none without your yes' : '' }}. Football that the live newsroom publishes under Sport is not included.</p>
    @else
    <p>On: the news engine asks you before every football story, in every section, also under Sport.</p>
    @endif
    <p><strong>It is {{ $ask['on'] ? 'on' : 'off' }}.</strong>@if($ask['differ']) The engine and this website do not agree about this switch, and the stricter one counts: you are asked.@endif</p>
    <div class="actions">
    @if($ask['on'])
        <form method="get" action="{{ $engine->to('ask-all.confirm') }}"><button>Switch off<span class="sr-only">: ask me before every football story</span></button></form>
    @endif
    @if(! $ask['on'] || $ask['differ'])
        <form method="post" action="{{ $engine->to('ask-all') }}">@csrf @method('PUT')<input type="hidden" name="on" value="1"><button class="primary">Switch on{{ $ask['differ'] ? ' for both' : '' }}<span class="sr-only">: ask me before every football story</span></button></form>
    @endif
    </div>
</section>
