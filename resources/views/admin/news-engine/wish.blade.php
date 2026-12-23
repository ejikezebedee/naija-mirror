{{-- Buttons for one story: $event, $name, $wish (an order the engine has not carried out yet), $may (yes, no, again) --}}
@if($wish)
    <span class="muted">{{ ['yes' => 'Will be written next', 'no' => 'Will be left out', 'again' => 'Will be written again'][$wish] ?? 'Order sent' }}</span>
@else
    <div class="actions">
    @foreach($may as $what)
        <form method="post" action="{{ route('admin.news-engine.wish', $event) }}">@csrf<input type="hidden" name="what" value="{{ $what }}"><button>{{ ['yes' => 'Write this', 'no' => 'Leave out', 'again' => 'Write again'][$what] }}<span class="sr-only">: {{ $name }}</span></button></form>
    @endforeach
    </div>
@endif
