{{-- The owner's own questions and answers. $questions = ProductQuestion::about(). --}}
@if($questions->isNotEmpty())
<section class="shop-questions" id="questions" aria-labelledby="questions-title">
    <h2 id="questions-title">Questions and answers</h2>
    @foreach($questions as $one)<details><summary>{{ $one->question }}</summary><p>{!! nl2br(e($one->answer)) !!}</p></details>@endforeach
</section>
@endif
