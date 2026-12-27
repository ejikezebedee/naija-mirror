{{-- Which pieces of the order. $all: everything is chosen at first. --}}
<fieldset class="return-lines" @error('pieces') aria-describedby="pieces-error" @enderror><legend>What is it about?</legend>
@foreach($lines as ['line' => $line, 'left' => $left, 'sort' => $sort])
    <div class="return-line">
        <label for="piece-{{ $line->id }}" translate="no">{{ $line->name }}{{ $line->option === null ? '' : ', '.$line->option }}</label>
        <select id="piece-{{ $line->id }}" name="pieces[{{ $line->id }}]">@for($n = 0; $n <= min($left, 100); $n++)<option value="{{ $n }}" @selected((int) old('pieces.'.$line->id, $all || $lines->count() === 1 ? $left : 0) === $n)>{{ $n === 0 ? 'Keep it' : $n.' of '.$left }}</option>@endfor</select>
        @if($sort === 'own' && $rules['own'])<p class="muted preserve">{{ $rules['own'] }}</p>@elseif($sort === 'file' && $rules['files'])<p class="muted preserve">{{ $rules['files'] }}</p>@endif
        @if(! $all && $line->product?->options)
        <label for="size-{{ $line->id }}" class="return-size">If you want another size, which one?</label>
        <select id="size-{{ $line->id }}" name="sizes[{{ $line->id }}]"><option value="">No other size</option>@foreach(array_keys($line->product->options) as $size)<option @selected(old('sizes.'.$line->id) === (string) $size)>{{ $size }}</option>@endforeach</select>
        @endif
    </div>
@endforeach
</fieldset>
@error('pieces')<p class="error" id="pieces-error">{{ $message }}</p>@enderror
