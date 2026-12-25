{{-- Inside a form that removes something for good: what else is here from the same sender. Nothing is ticked beforehand. --}}
@if($others->isNotEmpty())
<fieldset class="tale-also">
    <legend>Also here, from the same sender or with the same text</legend>
    <p>Tick what must go too. What you do not tick stays, with the name, the text and the email address.</p>
    @foreach($others as $other)<label class="check"><input type="checkbox" name="also[]" value="{{ $other->id }}"> {{ $other->title }}, told by {{ $other->teller() }}, {{ $other->created_at->format('j M Y') }} ({{ $other->placeLabel() }})</label>@endforeach
    <p class="muted">A person who has no story left after this is deleted too, with the portrait.</p>
</fieldset>
@endif
