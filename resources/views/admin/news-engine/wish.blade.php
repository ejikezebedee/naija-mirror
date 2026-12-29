{{-- Buttons for one story: $engine, $event, $name, $wish (an order the engine has not carried out yet), $may (yes, no, again, send),
     $asked (a finished story that waits for the owner: send publishes it, no drops it), $text (the engine's mark of the text that waits),
     $seen (our own mark of the words this page shows), $picture (the same of the picture that is part of the yes) --}}
@php($asked ??= false)
@if($wish)
    <span class="muted">{{ ['yes' => 'Will be written next', 'no' => 'Will be left out', 'again' => 'Will be written again', 'send' => 'Will be published'][$wish] ?? 'Order sent' }}</span>
@else
    <div class="actions">
    @foreach($may as $what)
        <form method="post" action="{{ $engine->to('wish', $event) }}">@csrf<input type="hidden" name="what" value="{{ $what }}">@if($what === 'send' && ($text ?? null))<input type="hidden" name="text" value="{{ $text }}"><input type="hidden" name="seen" value="{{ $seen ?? '' }}">@if($picture ?? null)<input type="hidden" name="picture" value="{{ $picture }}">@endif @endif<button @if($what === 'send') class="primary" @endif>{{ ['yes' => 'Write this', 'no' => $asked ? 'Do not publish' : 'Leave out', 'again' => 'Write again', 'send' => 'Publish'][$what] }}<span class="sr-only">: {{ $name }}</span></button></form>
    @endforeach
    </div>
@endif
