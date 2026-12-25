@if(\App\Support\StoryRoom::formOpen())
<section class="tale-call" aria-labelledby="tale-call-title">
    <div><h2 id="tale-call-title">Do you have a story?</h2><p>A memory, a tale your grandmother told, the history of your village, something you lived through. Write it down and we will read it.</p></div>
    <a class="member-join" href="{{ route('storytellers.tell') }}">Tell us your story</a>
</section>
@endif
