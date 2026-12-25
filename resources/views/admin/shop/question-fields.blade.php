{{-- $typed = this form gets back what was typed when something was wrong. --}}
@php($about = $typed ? old('product_id', $one->product_id) : $one->product_id)
<label>About<select name="product_id"><option value="">The whole shop</option>@foreach($products as $id => $name)<option value="{{ $id }}" @selected((int) $about === $id)>{{ $name }}</option>@endforeach @if($one->product_id && ! isset($products[$one->product_id]))<option value="{{ $one->product_id }}" selected>{{ $one->product?->name }} (archived)</option>@endif</select></label>
<label>Question<input name="question" required maxlength="200" value="{{ $typed ? old('question') : $one->question }}"></label>
<label>Answer<textarea name="answer" rows="4" required maxlength="3000">{{ $typed ? old('answer') : $one->answer }}</textarea></label>
